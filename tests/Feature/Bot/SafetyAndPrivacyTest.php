<?php

namespace Tests\Feature\Bot;

use App\Enums\ModerationStatus;
use App\Enums\NotificationType;
use App\Enums\ReportCategory;
use App\Enums\UserStatus;
use App\Models\AdminUser;
use App\Models\Appeal;
use App\Models\BannedIdentity;
use App\Models\Block;
use App\Models\DatingMatch;
use App\Models\Like;
use App\Models\Notification;
use App\Models\Profile;
use App\Models\ProfilePhoto;
use App\Models\Report;
use App\Models\User;
use App\Services\AccountDeletionService;
use App\Services\BlockService;
use App\Services\DataExportService;
use App\Services\DiscoveryService;
use App\Services\LikeService;
use App\Services\MatchService;
use App\Services\ModerationService;
use App\Services\NotificationService;
use App\Services\ReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SafetyAndPrivacyTest extends TestCase
{
    use RefreshDatabase;

    private User $ara;

    private User $anna;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeTelegram();
        $this->ara = User::factory()->member(['gender' => 'man', 'display_name' => 'Ara'])->create();
        $this->anna = User::factory()->member(['display_name' => 'Anna'])->create();
    }

    private function admin(): AdminUser
    {
        return AdminUser::factory()->role('moderator')->create();
    }

    /** Ids of everyone the viewer can reach by skipping through discovery. */
    private function reachableFor(User $viewer): array
    {
        $ids = [];
        $discovery = app(DiscoveryService::class);
        while (($next = $discovery->next($viewer->fresh(['profile', 'preferences']))) !== null && count($ids) < 30) {
            $ids[] = $next['profile']->user_id;
            $discovery->skip($viewer, $next['profile']->user);
        }

        return $ids;
    }

    // --- Reporting -------------------------------------------------------------------------

    public function test_report_from_discovery_with_category_and_description(): void
    {
        $this->sendText($this->ara, '/search');
        $this->tap($this->ara, 'd:report:'.$this->anna->public_id);

        $categories = collect(collect($this->telegramCalls('sendMessage'))->last()[1]['reply_markup']['inline_keyboard'])->flatten(1)->pluck('callback_data');
        foreach (['underage', 'fake', 'harassment', 'scam', 'spam', 'inappropriate', 'impersonation', 'threat', 'other'] as $category) {
            $this->assertContains('r:c:'.$category, $categories);
        }

        $this->tap($this->ara, 'r:c:scam');
        $this->sendText($this->ara, 'Asked me for money.');

        $report = Report::query()->firstOrFail();
        $this->assertSame($this->ara->id, $report->reporter_id);
        $this->assertSame($this->anna->id, $report->reported_user_id);
        $this->assertSame('scam', $report->category->value);
        $this->assertSame('Asked me for money.', $report->description);
        $this->assertSame('discovery', $report->context);
        $this->assertSame('pending', $report->status->value);
        // The reported person is not told, and is not offered to the reporter again.
        $this->assertSame([], $this->sentTexts($this->anna));
        $this->assertNull(app(DiscoveryService::class)->next($this->ara->fresh(['profile', 'preferences'])));
    }

    public function test_description_is_optional_and_block_can_be_added(): void
    {
        $this->tap($this->ara, 'd:report:'.$this->anna->public_id);
        $this->tap($this->ara, 'r:c:harassment');
        $this->tap($this->ara, 'r:block');

        $this->assertNull(Report::query()->first()->description);
        $this->assertDatabaseHas('blocks', ['blocker_id' => $this->ara->id, 'blocked_id' => $this->anna->id]);
    }

    public function test_underage_and_threat_reports_are_prioritised(): void
    {
        $others = User::factory()->count(3)->member()->create();
        $service = app(ReportService::class);
        $service->create($this->ara, $others[0], ReportCategory::Spam, null);
        $service->create($this->ara, $others[1], ReportCategory::Underage, null);
        $service->create($this->ara, $others[2], ReportCategory::Threat, null);

        $this->assertSame(['underage', 'threat', 'spam'], Report::query()->orderByDesc('priority')->get()->map(fn ($r) => $r->category->value)->all());
    }

    public function test_repeated_reports_about_one_person_do_not_flood_the_queue(): void
    {
        $service = app(ReportService::class);
        $service->create($this->ara, $this->anna, ReportCategory::Spam, null);
        $service->create($this->ara, $this->anna, ReportCategory::Underage, 'looks 15');

        $this->assertSame(1, Report::query()->count());
        $this->assertSame(100, Report::query()->first()->priority);
        $this->assertSame('looks 15', Report::query()->first()->description);
    }

    public function test_report_rate_limit(): void
    {
        config(['lovmi.rate_limits.reports' => ['max' => 2, 'per_seconds' => 3600]]);
        $service = app(ReportService::class);
        $targets = User::factory()->count(3)->member()->create();

        $this->assertNotNull($service->create($this->ara, $targets[0], ReportCategory::Spam, null));
        $this->assertNotNull($service->create($this->ara, $targets[1], ReportCategory::Spam, null));
        $this->assertNull($service->create($this->ara, $targets[2], ReportCategory::Spam, null));
    }

    public function test_many_independent_reports_hold_the_profile_for_review(): void
    {
        config(['lovmi.moderation.auto_hide_reports' => 3]);
        foreach (User::factory()->count(3)->member(['gender' => 'man'])->create() as $reporter) {
            app(ReportService::class)->create($reporter, $this->anna, ReportCategory::Fake, null);
        }

        $this->assertSame(ModerationStatus::Held, $this->anna->profile->fresh()->moderation_status);
        $this->assertNotContains($this->anna->id, $this->reachableFor($this->ara));
        $this->assertDatabaseHas('moderation_actions', ['user_id' => $this->anna->id, 'action' => 'auto_hide']);
    }

    public function test_general_safety_report_via_command(): void
    {
        $this->sendText($this->ara, '/report');
        $this->tap($this->ara, 'r:c:other');
        $this->sendText($this->ara, 'Something odd happened.');

        $this->assertDatabaseHas('reports', ['reporter_id' => $this->ara->id, 'reported_user_id' => null, 'context' => 'general', 'description' => 'Something odd happened.']);
    }

    // --- Blocking --------------------------------------------------------------------------

    public function test_block_is_immediate_and_enforced_everywhere(): void
    {
        app(LikeService::class)->like($this->anna, $this->ara);
        $this->sendText($this->ara, '/likes');
        $this->tap($this->ara, 'l:block:'.$this->anna->public_id);

        $discovery = app(DiscoveryService::class);
        $this->assertNull($discovery->next($this->ara->fresh(['profile', 'preferences'])));
        $this->assertNull($discovery->next($this->anna->fresh(['profile', 'preferences'])));
        $this->assertSame(0, $discovery->receivedLikes($this->ara)->count());
        $this->assertSame('unavailable', app(LikeService::class)->like($this->ara, $this->anna)->status);
        $this->assertSame(0, DatingMatch::query()->count());
    }

    public function test_no_interaction_notifications_across_a_block(): void
    {
        Block::query()->create(['blocker_id' => $this->anna->id, 'blocked_id' => $this->ara->id, 'created_at' => now()]);
        app(NotificationService::class)->notify($this->anna, NotificationType::LikeReceived, 'manual-test', ['from' => $this->ara->id]);

        $this->assertSame('skipped', Notification::query()->first()->status);
        $this->assertSame('blocked', Notification::query()->first()->error);
        $this->assertSame([], $this->sentTexts($this->anna));
    }

    public function test_blocked_accounts_can_be_listed_and_unblocked(): void
    {
        app(BlockService::class)->block($this->ara, $this->anna);
        $this->tap($this->ara, 's:blocked');
        $this->assertSame('s:ub:'.$this->anna->public_id, collect($this->telegramCalls('sendMessage'))->last()[1]['reply_markup']['inline_keyboard'][0][0]['callback_data']);

        $this->tap($this->ara, 's:ub:'.$this->anna->public_id);
        $this->assertSame(0, Block::query()->count());
    }

    // --- Moderation and appeals ------------------------------------------------------------

    public function test_ban_is_announced_blocks_usage_and_survives_account_deletion(): void
    {
        app(ModerationService::class)->ban($this->ara, $this->admin(), 'Scam attempts');

        $this->assertSent('Your account has been banned', $this->ara);
        $this->assertSent('Scam attempts', $this->ara);
        $this->assertTrue(BannedIdentity::query()->where('identity_hash', $this->ara->identity_hash)->exists());

        $this->sendText($this->ara, '/search');
        $this->tap($this->ara, 'd:like:'.$this->anna->public_id);
        $this->assertSame(0, Like::query()->count());
        $this->assertCount(0, $this->telegramCalls('sendPhoto'));

        // Deleting the account and starting again does not lift the ban.
        $telegramId = $this->ara->telegram_id;
        $this->tap($this->ara, 'acc:delete_yes');
        $this->sendText($telegramId, '/start');
        $this->assertSame(UserStatus::Banned, User::query()->where('telegram_id', $telegramId)->first()->status);
    }

    public function test_suspension_expires_on_its_own_and_restores_access(): void
    {
        app(ModerationService::class)->suspend($this->ara, $this->admin(), now()->addDays(3), 'Spam');
        $this->assertSent('suspended until', $this->ara);

        $this->sendText($this->ara, '/search');
        $this->assertCount(0, $this->telegramCalls('sendPhoto'));
        $this->assertNull(app(DiscoveryService::class)->next($this->anna->fresh(['profile', 'preferences'])));

        $this->travel(4)->days();
        $this->sendText($this->ara, '/search');
        $this->assertSame(UserStatus::Active, $this->ara->fresh()->status);
        $this->assertCount(1, $this->telegramCalls('sendPhoto'));
    }

    public function test_restricted_member_can_appeal_and_accepting_restores_the_account(): void
    {
        $admin = $this->admin();
        app(ModerationService::class)->ban($this->ara, $admin, 'Mistaken identity');

        $this->tap($this->ara, 'ap:start');
        $this->sendText($this->ara, 'I think this was a mistake, I never did that.');

        $appeal = Appeal::query()->firstOrFail();
        $this->assertSame('pending', $appeal->status->value);
        $this->assertSent('Your appeal was received', $this->ara);

        // A second appeal while one is pending is not created.
        $this->tap($this->ara, 'ap:start');
        $this->assertSame(1, Appeal::query()->count());

        app(ModerationService::class)->decideAppeal($appeal, $admin, true, 'Confirmed mistake');
        $this->assertSame(UserStatus::Active, $this->ara->fresh()->status);
        $this->assertFalse(BannedIdentity::query()->exists());
        $this->assertSent('Your appeal was accepted', $this->ara);
        $this->assertDatabaseHas('moderation_actions', ['user_id' => $this->ara->id, 'action' => 'restore']);
    }

    public function test_rejected_profile_is_hidden_explained_and_resubmitted_after_edit(): void
    {
        app(ModerationService::class)->rejectProfile($this->anna->profile, $this->admin(), 'Photo shows another person');

        $this->assertSent('Photo shows another person', $this->anna);
        $this->assertNull(app(DiscoveryService::class)->next($this->ara->fresh(['profile', 'preferences'])));

        $this->tap($this->anna, 'p:e:bio');
        $this->sendText($this->anna, 'A new and honest description.');
        // Editing does not put a rejected profile back: it waits for a moderator.
        $this->assertSame(ModerationStatus::Resubmitted, $this->anna->profile->fresh()->moderation_status);
        $this->assertNull(app(DiscoveryService::class)->next($this->ara->fresh(['profile', 'preferences'])));
        $this->assertNotNull($this->anna->profile->fresh()->review_requested_at);

        app(ModerationService::class)->approveProfile($this->anna->profile, $this->admin());
        $this->assertNotNull(app(DiscoveryService::class)->next($this->ara->fresh(['profile', 'preferences'])));
    }

    public function test_warning_is_recorded_and_delivered(): void
    {
        app(ModerationService::class)->warn($this->ara, $this->admin(), 'Rude messages');

        $this->assertSame(1, $this->ara->fresh()->warnings_count);
        $this->assertSent('Rude messages', $this->ara);
        $this->assertDatabaseHas('audit_logs', ['action' => 'moderation.warning', 'subject_id' => $this->ara->id]);
    }

    // --- Privacy ---------------------------------------------------------------------------

    public function test_hiding_removes_from_discovery_but_keeps_matches(): void
    {
        app(LikeService::class)->like($this->ara, $this->anna);
        app(LikeService::class)->like($this->anna, $this->ara);
        $karen = User::factory()->member(['gender' => 'man'])->create();

        $this->tap($this->anna, 'acc:hide');

        $this->assertSame(UserStatus::Hidden, $this->anna->fresh()->status);
        $this->assertNotContains($this->anna->id, $this->reachableFor($karen));
        $this->assertSame(1, app(MatchService::class)->activeFor($this->ara)->count());
        // The match (and the Telegram contact behind it) stays available to both.
        $this->assertNotNull(app(MatchService::class)->partnerFor($this->ara, DatingMatch::query()->first()));
    }

    public function test_account_deletion_removes_personal_data_immediately(): void
    {
        app(LikeService::class)->like($this->ara, $this->anna);
        app(LikeService::class)->like($this->anna, $this->ara);
        $match = DatingMatch::query()->firstOrFail();
        $annaId = $this->anna->id;
        $telegramId = $this->anna->telegram_id;

        $this->sendText($this->anna, '/delete');
        $this->assertSent('Delete your account?', $this->anna);
        $this->assertNotNull(Profile::query()->where('user_id', $annaId)->first()); // nothing yet
        $this->tap($this->anna, 'acc:delete_yes');

        $deleted = User::query()->findOrFail($annaId);
        $this->assertSame(UserStatus::Deleted, $deleted->status);
        $this->assertNull($deleted->telegram_id);
        $this->assertNull($deleted->telegram_username);
        $this->assertNotNull($deleted->deleted_at);
        $this->assertSame(0, Profile::query()->where('user_id', $annaId)->count());
        $this->assertSame(0, ProfilePhoto::query()->whereIn('profile_id', Profile::query()->where('user_id', $annaId)->select('id'))->count());
        $this->assertSame(1, ProfilePhoto::query()->count()); // only Ara's photo is left
        $this->assertSame(0, Like::query()->count());
        $this->assertSame(0, \DB::table('user_preferences')->where('user_id', $annaId)->count());
        $this->assertSame(0, \DB::table('legal_consents')->where('user_id', $annaId)->count());
        $this->assertSame(0, Notification::query()->where('user_id', $annaId)->count());
        $this->assertSame('ended', $match->fresh()->status);
        $this->assertDatabaseHas('account_deletion_requests', ['user_id' => $annaId, 'status' => 'completed']);
        $this->assertSent('Your account has been deleted', $telegramId);

        // Gone from discovery and from the other person's matches; no further notifications.
        $this->assertNull(app(DiscoveryService::class)->next($this->ara->fresh(['profile', 'preferences'])));
        $this->assertSame(0, app(MatchService::class)->activeFor($this->ara)->count());
        $before = count($this->sentTexts($telegramId));
        app(NotificationService::class)->moderation($deleted, 'warning', 'after-delete', ['reason' => 'x']);
        $this->assertCount($before, $this->sentTexts($telegramId));
    }

    public function test_reports_about_a_deleted_account_are_kept_then_purged_after_retention(): void
    {
        $report = app(ReportService::class)->create($this->ara, $this->anna, ReportCategory::Scam, 'evidence');
        $service = app(AccountDeletionService::class);
        $service->delete($this->anna);

        $this->assertNotNull($report->fresh());
        $this->assertNotNull($this->anna->fresh()->identity_hash);

        $this->travel(91)->days();
        $this->assertSame(1, $service->purgeExpired());
        // Everything about the account is gone after the retention window, open or closed.
        $this->assertNull($this->anna->fresh());
        $this->assertNull($report->fresh());
        $this->assertSame(0, \DB::table('moderation_actions')->where('user_id', $this->anna->id)->count());
        $this->assertNull(\DB::table('account_deletion_requests')->value('identity_hash'));
    }

    public function test_data_export_contains_only_the_members_own_data(): void
    {
        app(LikeService::class)->like($this->anna, $this->ara);
        $export = app(DataExportService::class)->export($this->ara);
        $json = json_encode($export);

        $this->assertSame('Ara', $export['profile']['display_name']);
        $this->assertSame($this->ara->telegram_id, $export['account']['telegram_id']);
        $this->assertSame(1, $export['activity']['likes_received']);
        foreach ([$this->anna->public_id, (string) $this->anna->telegram_id, 'Anna', $this->ara->identity_hash, 'file-'] as $foreign) {
            $this->assertStringNotContainsString($foreign, $json);
        }

        $this->tap($this->ara, 'acc:export');
        $this->assertCount(1, $this->telegramCalls('sendDocument'));
    }

    public function test_notification_preferences_are_respected(): void
    {
        $this->tap($this->anna, 's:n:likes');
        $this->assertFalse($this->anna->notificationPreferences->fresh()->likes);

        app(LikeService::class)->like($this->ara, $this->anna);
        $this->assertNotSent('Someone liked you', $this->anna);
        $this->assertSame('disabled_by_user', Notification::query()->where('type', 'like_received')->value('error'));

        // Matches are still on.
        app(LikeService::class)->like($this->anna, $this->ara);
        $this->assertSent("It's a match", $this->anna);
    }

    public function test_quiet_hours_deliver_silently(): void
    {
        $this->travelTo(now('Asia/Yerevan')->setTime(23, 30));
        $this->anna->notificationPreferences->update(['quiet_start' => 22, 'quiet_end' => 8, 'timezone' => 'Asia/Yerevan']);
        app(LikeService::class)->like($this->ara, $this->anna);

        $call = collect($this->telegramCalls('sendMessage'))->first(fn ($c) => $c[1]['chat_id'] == $this->anna->telegram_id);
        $this->assertTrue($call[1]['disable_notification']);
    }

    public function test_like_notifications_are_throttled(): void
    {
        foreach (User::factory()->count(4)->member(['gender' => 'man'])->create() as $liker) {
            app(LikeService::class)->like($liker, $this->anna);
        }

        $this->assertCount(1, array_filter($this->sentTexts($this->anna), fn ($t) => str_contains($t, 'liked you')));
    }

    public function test_bot_blocked_by_member_stops_delivery(): void
    {
        $this->sendUpdate(['my_chat_member' => [
            'chat' => ['id' => $this->anna->telegram_id, 'type' => 'private'], 'from' => $this->tgFrom($this->anna), 'date' => time(),
            'old_chat_member' => ['status' => 'member'], 'new_chat_member' => ['status' => 'kicked'],
        ]]);
        $this->assertNotNull($this->anna->fresh()->bot_blocked_at);

        app(LikeService::class)->like($this->ara, $this->anna);
        $this->assertSame([], $this->sentTexts($this->anna));
        $this->assertSame('recipient_unavailable', Notification::query()->where('user_id', $this->anna->id)->value('error'));

        // Writing to the bot again re-enables delivery.
        $this->sendText($this->anna, '/start');
        $this->assertNull($this->anna->fresh()->bot_blocked_at);
    }

    public function test_settings_are_validated_server_side(): void
    {
        $prefs = fn () => $this->ara->preferences->fresh();

        $this->tap($this->ara, 's:d:99999');
        $this->assertNull($prefs()->max_distance_km);
        $this->tap($this->ara, 's:d:25');
        $this->assertSame(25, $prefs()->max_distance_km);

        $this->tap($this->ara, 's:age');
        foreach (['17-30', '30-20', '25-120', 'abc', '5'] as $bad) {
            $this->sendText($this->ara, $bad);
        }
        $this->assertSame([18, 100], [$prefs()->min_age, $prefs()->max_age]);
        $this->sendText($this->ara, '24-35');
        $this->assertSame([24, 35], [$prefs()->min_age, $prefs()->max_age]);

        $this->tap($this->ara, 's:q:13-99');
        $this->assertNull($this->ara->notificationPreferences->fresh()->quiet_start);
        $this->tap($this->ara, 's:q:22-8');
        $this->assertSame(22, $this->ara->notificationPreferences->fresh()->quiet_start);
        $this->tap($this->ara, 's:tzs:999');
        $this->assertSame('Asia/Yerevan', $this->ara->notificationPreferences->fresh()->timezone);
    }

    public function test_language_can_be_changed_and_menu_follows(): void
    {
        $this->sendText($this->ara, '/language');
        $this->tap($this->ara, 'lang:hy');
        $this->assertSame('hy', $this->ara->fresh()->locale);

        // The Armenian menu label is understood as a command.
        $this->sendText($this->ara, __('bot.menu.settings', [], 'hy'));
        $this->assertSent(strip_tags(explode("\n", __('bot.settings.summary', [], 'hy'))[0]), $this->ara);
    }

    public function test_photo_management_reorder_main_remove_and_remove_all(): void
    {
        $user = User::factory()->member(['gender' => 'man'], [], 3)->create();
        $files = fn () => $user->profile->photos()->pluck('telegram_file_id')->all();
        $id = $user->id;

        $this->tap($user, 'p:ph:main:2');
        $this->assertSame(["file-{$id}-2", "file-{$id}-0", "file-{$id}-1"], $files());
        $this->tap($user, 'p:ph:down:0');
        $this->assertSame(["file-{$id}-0", "file-{$id}-2", "file-{$id}-1"], $files());
        $this->tap($user, 'p:ph:rm:1');
        $this->assertSame(["file-{$id}-0", "file-{$id}-1"], $files());
        $this->tap($user, 'p:ph:rep:0');
        $this->sendPhoto($user, 'replacement');
        $this->assertSame(['big-replacement', "file-{$id}-1"], $files());
        $this->tap($user, 'p:ph:add:0');
        $this->sendPhoto($user, 'added');
        $this->assertSame(['big-replacement', "file-{$id}-1", 'big-added'], $files());
        $this->assertSame(3, $user->profile->fresh()->photos_count);

        $this->tap($user, 'p:ph:rm:7'); // out of range: nothing removed
        $this->assertCount(3, $files());
        // Photos are optional (2026-12-02): every photo can be removed, the last one too.
        $this->tap($user, 'p:ph:rm:0');
        $this->tap($user, 'p:ph:rm:0');
        $this->tap($user, 'p:ph:rm:0');
        $this->assertCount(0, $files());
        $this->assertSame(0, $user->profile->fresh()->photos_count);
        $this->assertTrue($user->profile->fresh()->is_complete);
    }
}
