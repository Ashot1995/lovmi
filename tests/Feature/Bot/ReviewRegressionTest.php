<?php

namespace Tests\Feature\Bot;

use App\Enums\ModerationStatus;
use App\Enums\ReportCategory;
use App\Enums\UserStatus;
use App\Exceptions\ModerationNotAllowed;
use App\Models\AdminUser;
use App\Models\Appeal;
use App\Models\Block;
use App\Models\ConversationMessage;
use App\Models\DatingMatch;
use App\Models\Like;
use App\Models\Notification;
use App\Models\Profile;
use App\Models\TelegramUpdate;
use App\Models\User;
use App\Services\AccountDeletionService;
use App\Services\BlockService;
use App\Services\ChatService;
use App\Services\DailyLikeAllowance;
use App\Services\DiscoveryService;
use App\Services\LikeService;
use App\Services\ModerationService;
use App\Services\ProfileService;
use App\Services\ReportService;
use App\Services\Settings;
use App\Telegram\ProfileCard;
use App\Telegram\UpdateProcessor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** One test (or more) per issue found in the review passes. See docs/REVIEW_REPORT.md. */
class ReviewRegressionTest extends TestCase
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

    private function reregister(User $user): User
    {
        $telegramId = $user->telegram_id;
        app(AccountDeletionService::class)->delete($user);
        $this->sendText($telegramId, '/start');

        return User::query()->where('telegram_id', $telegramId)->firstOrFail();
    }

    // R1-01 Suspension survives delete + re-register
    public function test_suspension_cannot_be_escaped_by_deleting_the_account(): void
    {
        app(ModerationService::class)->suspend($this->ara, $this->admin(), now()->addDays(30), 'Spam');
        $reborn = $this->reregister($this->ara->fresh());

        $this->assertSame(UserStatus::Suspended, $reborn->status);
        $this->assertTrue($reborn->suspended_until->isFuture());
        $this->tap($reborn, 'reg:begin');
        $this->assertNull($reborn->fresh()->conversationState);

        // When the suspension ends the new account goes back to registration, not to "active".
        $this->travel(31)->days();
        $this->sendText($reborn->telegram_id, '/start');
        $this->assertSame(UserStatus::Registering, $reborn->fresh()->status);
    }

    // R1-01 Under-18 lock survives delete + re-register
    public function test_underage_lock_cannot_be_escaped_by_deleting_the_account(): void
    {
        $tg = 7_300_000_001;
        $this->sendText($tg, '/start');
        $this->tap($tg, 'reg:begin');
        $this->tap($tg, 'lang:en');
        $this->tap($tg, 'reg:underage');
        $this->tap($tg, 'acc:delete');
        $this->tap($tg, 'acc:delete_yes');

        $this->sendText($tg, '/start');
        $reborn = User::query()->where('telegram_id', $tg)->firstOrFail();
        $this->assertNotNull($reborn->underage_locked_at);
        $this->tap($tg, 'reg:begin');
        $this->tap($tg, 'reg:accept');
        $this->assertSame(0, Profile::query()->where('user_id', $reborn->id)->count());
        // Kept for a year, not 90 days.
        $this->assertTrue(\App\Models\AccountDeletionRequest::query()->first()->purge_after->gt(now()->addDays(300)));
    }

    // R1-01 Blocks and warnings follow the identity
    public function test_blocks_and_warnings_follow_a_reregistered_identity(): void
    {
        app(BlockService::class)->block($this->anna, $this->ara);
        app(ModerationService::class)->warn($this->ara, $this->admin(), 'Rude');
        $report = app(ReportService::class)->create($this->anna, $this->ara, ReportCategory::Harassment, null);

        $reborn = $this->reregister($this->ara->fresh());

        $this->assertTrue(app(BlockService::class)->existsBetween($this->anna->id, $reborn->id));
        $this->assertSame(1, $reborn->warnings_count);
        $this->assertSame($reborn->id, $report->fresh()->reported_user_id);
    }

    // R1-02 Rejected profile stays hidden after an edit (covered in SafetyAndPrivacyTest) and photo reorder
    public function test_reordering_photos_of_a_rejected_profile_does_not_republish_it(): void
    {
        $user = User::factory()->member(['gender' => 'man'], [], 2)->create();
        app(ModerationService::class)->rejectProfile($user->profile, $this->admin(), 'Not you');
        $this->tap($user, 'p:ph:main:1');

        $this->assertSame(ModerationStatus::Resubmitted, $user->profile->fresh()->moderation_status);
        app(DiscoveryService::class)->skip($this->anna, $this->ara); // the only other visible member
        $this->assertNull(app(DiscoveryService::class)->next($this->anna->fresh(['profile', 'preferences'])));
    }

    // R1-03 The last photo cannot be removed by a moderator; approval needs a photo
    public function test_last_photo_cannot_be_removed_and_views_stay_safe(): void
    {
        $photo = $this->anna->profile->photos()->first();

        $this->expectException(ModerationNotAllowed::class);
        try {
            app(ModerationService::class)->removePhoto($photo, $this->admin(), 'x');
        } finally {
            $this->assertSame(1, $this->anna->profile->photos()->count());
        }
    }

    public function test_cards_without_a_photo_are_sent_as_text_instead_of_failing(): void
    {
        app(LikeService::class)->like($this->ara, $this->anna);
        app(LikeService::class)->like($this->anna, $this->ara);
        $this->anna->profile->photos()->delete(); // corrupt state, e.g. from an old bug

        $this->assertSame('processed', $this->tap($this->ara, 'm:view:'.DatingMatch::query()->value('public_id')));
        $this->assertSent('Anna, 25', $this->ara);
        $this->assertSame(0, TelegramUpdate::query()->where('status', 'failed')->count());
    }

    // R1-04 Chat: recipient named, idle chat mode expires
    public function test_chat_names_the_recipient_and_expires_when_idle(): void
    {
        app(LikeService::class)->like($this->ara, $this->anna);
        app(LikeService::class)->like($this->anna, $this->ara);
        $match = DatingMatch::query()->firstOrFail();

        $this->tap($this->ara, 'm:chat:'.$match->public_id);
        $this->sendText($this->ara, 'hello');
        $this->assertSent('✓ Sent to Anna', $this->ara);

        $this->travel(31)->minutes();
        $this->sendText($this->ara, 'meant for somebody else');
        $this->assertSent('was closed after 30 minutes', $this->ara);
        $this->assertNotSent('meant for somebody else', $this->anna);
        $this->assertNull($this->ara->conversationState()->first());
    }

    // R1-05 Restore returns a hidden member to hidden
    public function test_lifting_a_restriction_restores_the_previous_visibility(): void
    {
        $admin = $this->admin();
        app(\App\Services\ProfileService::class)->hide($this->anna);
        app(ModerationService::class)->suspend($this->anna->fresh(), $admin, now()->addDay(), 'x');
        app(ModerationService::class)->ban($this->anna->fresh(), $admin, 'escalated');
        app(ModerationService::class)->restore($this->anna->fresh(), $admin, 'mistake');

        $this->assertSame(UserStatus::Hidden, $this->anna->fresh()->status);

        app(ModerationService::class)->suspend($this->ara, $admin, now()->addHour(), 'x');
        $this->travel(2)->hours();
        $this->assertTrue(app(ModerationService::class)->expireSuspension($this->ara->fresh()));
        $this->assertSame(UserStatus::Active, $this->ara->fresh()->status);
        // The lazy expiry also tells the member, like the scheduled one.
        $this->assertSent('Your account has been restored', $this->ara);
    }

    public function test_restoring_clears_a_stale_appeal_draft(): void
    {
        $admin = $this->admin();
        app(ModerationService::class)->suspend($this->ara, $admin, now()->addHour(), 'x');
        $this->tap($this->ara, 'ap:start');
        $this->travel(2)->hours();

        $this->sendText($this->ara, 'just saying hello to the bot');
        $this->assertSame(0, Appeal::query()->count());
    }

    // R1-06 Double submission of a ban creates one action and one notification
    public function test_double_ban_is_idempotent(): void
    {
        $admin = $this->admin();
        $this->assertNotNull(app(ModerationService::class)->ban($this->ara, $admin, 'x'));
        $this->assertNull(app(ModerationService::class)->ban($this->ara, $admin, 'x'));

        $this->assertSame(1, DB::table('moderation_actions')->where('action', 'ban')->count());
        $this->assertSame(1, Notification::query()->where('type', 'moderation')->count());
    }

    // R1-07 Appeal acceptance clears both account and profile restrictions and sends the note
    public function test_appeal_acceptance_lifts_account_and_profile_restrictions(): void
    {
        $admin = $this->admin();
        app(ModerationService::class)->rejectProfile($this->ara->profile, $admin, 'Bad photo');
        app(ModerationService::class)->suspend($this->ara->fresh(), $admin, now()->addDays(3), 'Spam');
        $appeal = Appeal::query()->create(['user_id' => $this->ara->id, 'message' => 'It was not me, honestly.']);

        app(ModerationService::class)->decideAppeal($appeal, $admin, true, 'Sorry about that');

        $this->assertSame(UserStatus::Active, $this->ara->fresh()->status);
        $this->assertSame(ModerationStatus::Approved, $this->ara->profile->fresh()->moderation_status);
        $this->assertSent('Your appeal was accepted', $this->ara);
    }

    // R1-08 Auto-hold is announced, appealable and needs at least two reporters
    public function test_auto_hold_is_announced_with_an_appeal_button(): void
    {
        app(Settings::class)->set('moderation.auto_hide_reports', 1);
        $this->assertSame(2, app(Settings::class)->int('moderation.auto_hide_reports'));

        foreach (User::factory()->count(2)->member(['gender' => 'man'])->create() as $reporter) {
            app(ReportService::class)->create($reporter, $this->anna, ReportCategory::Fake, null);
        }

        $this->assertSame(ModerationStatus::Held, $this->anna->profile->fresh()->moderation_status);
        $this->assertSent('Your profile is temporarily hidden', $this->anna);
        $call = collect($this->telegramCalls('sendMessage'))->last(fn ($c) => $c[1]['chat_id'] == $this->anna->telegram_id);
        $this->assertSame('ap:start', $call[1]['reply_markup']['inline_keyboard'][0][0]['callback_data']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'moderation.auto_hide', 'subject_id' => $this->anna->id]);

        // A held member cannot browse or like (so cannot create matches while hidden).
        $this->sendText($this->anna, '/search');
        $this->assertSent('Your profile is not shown right now', $this->anna);
        $this->assertSame('unavailable', app(LikeService::class)->like($this->anna->fresh(), $this->ara)->status);
    }

    // R1-09 Block then unblock never turns an old like into a match
    public function test_unblock_does_not_resurrect_old_likes(): void
    {
        app(LikeService::class)->like($this->ara, $this->anna);
        app(BlockService::class)->block($this->ara, $this->anna);
        app(BlockService::class)->unblock($this->ara, $this->anna);

        $result = app(LikeService::class)->like($this->anna, $this->ara);

        $this->assertFalse($result->matchCreated);
        $this->assertSame(0, DatingMatch::query()->count());
        $this->assertSame(1, app(DailyLikeAllowance::class)->used($this->ara)); // no refund either
    }

    // R1-10 remaining() agrees with what a like would actually allow after a limit change
    public function test_remaining_respects_the_quota_of_todays_row(): void
    {
        app(Settings::class)->set('likes.daily_limit', 10);
        foreach (User::factory()->count(10)->member()->create() as $target) {
            app(LikeService::class)->like($this->ara, $target);
        }
        app(Settings::class)->set('likes.daily_limit', 20); // raised back mid-day: today's row keeps quota 10

        $this->assertSame(0, app(DailyLikeAllowance::class)->remaining($this->ara));
        $this->assertSame('limit_reached', app(LikeService::class)->like($this->ara, User::factory()->member()->create())->status);
    }

    // R1-11 Impressions do not reorder the review queue
    public function test_impressions_do_not_touch_updated_at(): void
    {
        $profile = $this->anna->profile;
        DB::table('profiles')->where('id', $profile->id)->update(['updated_at' => now()->subDay()]);

        app(DiscoveryService::class)->recordImpression($profile);

        $this->assertTrue($profile->fresh()->updated_at->lt(now()->subHours(23)));
        $this->assertSame(1, $profile->fresh()->impressions_count);
    }

    // R1-12 A shared location far from any known city does not break a published profile
    public function test_unknown_shared_location_on_a_published_profile_asks_for_a_city(): void
    {
        $this->tap($this->ara, 'p:e:location');
        $this->sendMessagePayload($this->ara, ['location' => ['latitude' => 64.13, 'longitude' => -21.94]]); // Reykjavik

        $profile = $this->ara->profile->fresh();
        $this->assertSame('AM', $profile->country_code);
        $this->assertSame(40.18, $profile->latitude);
        $this->assertSent('could not match that location', $this->ara);
        $this->assertSame(0, TelegramUpdate::query()->where('status', 'failed')->count());
    }

    public function test_choosing_a_city_after_sharing_never_keeps_foreign_coordinates(): void
    {
        $tg = 7_300_000_002;
        $this->sendText($tg, '/start');
        $this->tap($tg, 'reg:begin');
        $this->tap($tg, 'lang:en');
        $this->tap($tg, 'reg:accept');
        $user = User::query()->where('telegram_id', $tg)->first();
        $user->conversationState->update(['step' => 'location']);
        $this->sendMessagePayload($tg, ['location' => ['latitude' => 64.13, 'longitude' => -21.94]]);
        $this->tap($tg, 'reg:c:AM');
        $this->tap($tg, 'reg:ct:'.\App\Models\City::query()->where('name_en', 'Gyumri')->value('id'));

        $profile = $user->profile()->first();
        $this->assertSame([40.79, 43.85], [$profile->latitude, $profile->longitude]);
    }

    // R1-13 Webhook: a queue failure does not lose the update; stuck updates are swept
    public function test_queue_failure_on_webhook_lets_telegram_retry(): void
    {
        Queue::shouldReceive('connection')->andThrow(new \RuntimeException('redis down'));
        $update = ['update_id' => 777, 'message' => ['message_id' => 1, 'date' => time(), 'text' => '/start',
            'from' => ['id' => 7_300_000_003, 'is_bot' => false], 'chat' => ['id' => 7_300_000_003, 'type' => 'private']]];

        try {
            app(UpdateProcessor::class)->ingest($update, async: true);
        } catch (\RuntimeException) {
        }

        $this->assertNull(TelegramUpdate::query()->find(777)); // so the retry is not a "duplicate"
    }

    public function test_stale_updates_are_requeued_or_given_up(): void
    {
        DB::table('telegram_updates')->insert([
            ['update_id' => 1, 'type' => 'message', 'status' => 'received', 'payload' => null, 'received_at' => now()->subMinutes(5)],
            ['update_id' => 2, 'type' => 'message', 'status' => 'processing', 'payload' => null, 'received_at' => now()->subMinutes(30)],
        ]);
        Queue::fake();

        $result = app(UpdateProcessor::class)->sweep();

        $this->assertSame(['requeued' => 1, 'abandoned' => 1], $result);
        Queue::assertPushed(\App\Jobs\ProcessTelegramUpdate::class, 1);
        $this->assertSame('failed', TelegramUpdate::query()->find(2)->status);
    }

    public function test_a_failing_update_gets_an_apology_instead_of_silence(): void
    {
        $this->app->bind(\App\Telegram\Handlers\InfoHandler::class, fn () => throw new \RuntimeException('boom'));

        $this->assertSame('failed', $this->sendText($this->ara, '/help'));
        $this->assertSent('something went wrong', $this->ara);
    }

    // R1-14 Database errors never put member text into logs
    public function test_query_exception_message_is_not_logged(): void
    {
        \Illuminate\Support\Facades\Log::spy();
        $this->app->bind(\App\Telegram\Handlers\InfoHandler::class, fn () => throw new \Illuminate\Database\QueryException('pgsql', 'insert into x values (?)', ['very private bio'], new \PDOException('boom')));

        $this->sendText($this->ara, '/help');

        \Illuminate\Support\Facades\Log::shouldHaveReceived('error')->withArgs(fn ($msg, $ctx) => $msg === 'telegram.update_failed' && ! str_contains(json_encode($ctx), 'private bio'));
    }

    // R1-15 Notification claims are exclusive; the sweeper does not duplicate waiting jobs
    public function test_a_claimed_notification_is_not_sent_twice(): void
    {
        Queue::fake();
        app(LikeService::class)->like($this->ara, $this->anna);
        $id = Notification::query()->value('id');
        DB::table('notifications')->where('id', $id)->update(['status' => 'sending', 'claimed_at' => now()]);

        app()->call([(new \App\Jobs\SendNotification($id))->withFakeQueueInteractions(), 'handle']);
        $this->assertSame([], $this->telegramCalls('sendMessage'));

        // A dead worker's claim is taken over after 10 minutes.
        $this->travel(11)->minutes();
        app()->call([(new \App\Jobs\SendNotification($id))->withFakeQueueInteractions(), 'handle']);
        $this->assertCount(1, $this->telegramCalls('sendMessage'));
    }

    public function test_sweeper_skips_notifications_waiting_in_backoff(): void
    {
        Queue::fake();
        app(LikeService::class)->like($this->ara, $this->anna);
        Queue::fake(); // forget the original dispatch: only the sweeper's pushes matter here
        DB::table('notifications')->update(['created_at' => now()->subMinutes(20), 'next_attempt_at' => now()->addMinutes(10)]);

        $this->artisan('lovmi:maintain notifications')->assertSuccessful();
        Queue::assertNothingPushed();

        DB::table('notifications')->update(['next_attempt_at' => null]);
        $this->artisan('lovmi:maintain notifications')->assertSuccessful();
        Queue::assertPushed(\App\Jobs\SendNotification::class, 1);
    }

    // R1-16 Chat messages are delivered (silently) even with message notifications off, and never kept
    public function test_chat_is_delivered_silently_when_message_notifications_are_off(): void
    {
        app(LikeService::class)->like($this->ara, $this->anna);
        app(LikeService::class)->like($this->anna, $this->ara);
        $this->anna->notificationPreferences->update(['messages' => false]);

        app(ChatService::class)->send($this->ara, DatingMatch::query()->first(), 'quiet hello');

        $call = collect($this->telegramCalls('sendMessage'))->last(fn ($c) => $c[1]['chat_id'] == $this->anna->telegram_id);
        $this->assertStringContainsString('quiet hello', $call[1]['text']);
        $this->assertTrue($call[1]['disable_notification']);
        $this->assertSame(0, ConversationMessage::query()->count());
    }

    public function test_undeliverable_chat_message_is_not_kept(): void
    {
        app(LikeService::class)->like($this->ara, $this->anna);
        app(LikeService::class)->like($this->anna, $this->ara);
        $this->anna->update(['bot_blocked_at' => now()]);

        app(ChatService::class)->send($this->ara, DatingMatch::query()->first(), 'into the void');

        $this->assertSame(0, ConversationMessage::query()->count());
    }

    // R1-17 Stale "Yes, delete" buttons do nothing
    public function test_old_delete_confirmation_button_does_not_delete(): void
    {
        $this->sendText($this->ara, '/delete');
        $this->travel(11)->minutes();
        $this->tap($this->ara, 'acc:delete_yes');
        $this->assertSame(UserStatus::Active, $this->ara->fresh()->status);

        $this->tap($this->ara, 'acc:delete_yes'); // never confirmed at all
        $this->assertSame(UserStatus::Active, $this->ara->fresh()->status);

        $this->sendText($this->ara, '/delete');
        $this->tap($this->ara, 'acc:delete_yes');
        $this->assertSame(UserStatus::Deleted, $this->ara->fresh()->status);
    }

    // R1-18 Profile status is sent apart from the caption (1024-char limit)
    public function test_profile_caption_stays_within_telegram_limits(): void
    {
        $this->anna->profile->update(['bio' => str_repeat('word ', 100)]);
        app(ModerationService::class)->rejectProfile($this->anna->profile, $this->admin(), str_repeat('reason ', 70));

        $this->sendText($this->anna, '/profile');

        foreach ($this->telegramCalls('sendPhoto') as $call) {
            $this->assertLessThanOrEqual(1024, mb_strlen($call[1]['caption']));
        }
    }

    // R1-19 Distances are bucketed
    public function test_distance_is_shown_in_coarse_steps(): void
    {
        $this->assertSame(2, ProfileCard::bucket(2.4));
        $this->assertSame(5, ProfileCard::bucket(7.9));
        $this->assertSame(15, ProfileCard::bucket(13.2));
        $this->assertSame(85, ProfileCard::bucket(84.0));
    }

    // R1-20 Retention: abandoned registrations are removed, purged accounts leave nothing behind
    public function test_abandoned_registrations_are_pruned(): void
    {
        $this->sendText(7_300_000_004, '/start');
        $this->tap(7_300_000_004, 'reg:begin');
        $this->tap(7_300_000_004, 'lang:en');
        $this->tap(7_300_000_004, 'reg:accept');
        $this->sendText(7_300_000_004, 'Draft');

        $this->travel(31)->days();
        $this->artisan('lovmi:maintain prune')->assertSuccessful();

        $user = User::query()->where('identity_hash', app(\App\Services\IdentityHasher::class)->hash(7_300_000_004))->first();
        $this->assertSame(UserStatus::Deleted, $user->status);
        $this->assertNull($user->telegram_id);
        $this->assertSame(0, Profile::query()->where('user_id', $user->id)->count());
    }

    // R1-21 Database session runs in UTC like the application
    public function test_database_session_timezone_is_utc(): void
    {
        $this->assertSame('UTC', DB::selectOne('show timezone')->TimeZone);
        app(DiscoveryService::class)->skip($this->ara, $this->anna);
        $skipped = \Carbon\Carbon::parse(DB::table('profile_skips')->value('skipped_at'), 'UTC');
        $this->assertLessThan(60, abs($skipped->diffInSeconds(now())));
    }

    // R1-22 Publishing twice is a no-op
    public function test_publish_is_idempotent(): void
    {
        $this->assertFalse(app(ProfileService::class)->publish($this->ara));
        $this->assertSame(UserStatus::Active, $this->ara->fresh()->status);
    }

    // R1-23 A like racing a deletion cannot leave a like on a deleted account
    public function test_like_after_deletion_of_target_is_unavailable(): void
    {
        $stale = User::query()->find($this->anna->id); // loaded before the deletion
        app(AccountDeletionService::class)->delete($this->anna);

        $this->assertSame('unavailable', app(LikeService::class)->like($this->ara, $stale)->status);
        $this->assertSame(0, Like::query()->count());
        $this->assertSame(0, app(DailyLikeAllowance::class)->used($this->ara));
    }

    // R1-24 Legal texts state the configured limit and the real appeal scope
    public function test_terms_follow_the_configured_limit(): void
    {
        app(Settings::class)->set('likes.daily_limit', 15);
        $this->sendText($this->ara, '/terms');

        $this->assertSent('up to 15 profiles per day', $this->ara);
        $this->assertNotSent('You can appeal any decision', $this->ara);
    }

    // ---------------------------------------------------------------- pass 2

    // R2-01 A menu tap is not filed as an appeal; /cancel leaves the appeal flow
    public function test_menu_label_is_not_filed_as_an_appeal(): void
    {
        app(ModerationService::class)->ban($this->ara, $this->admin(), 'x');
        $this->tap($this->ara, 'ap:start');
        $this->sendText($this->ara, __('bot.menu.profile', [], 'en'));
        $this->assertSame(0, Appeal::query()->count());

        $this->sendText($this->ara, '/cancel');
        $this->assertNull($this->ara->conversationState()->first());
    }

    // R2-02 Re-opening the same chat restarts the idle timer
    public function test_reopening_a_chat_restarts_the_idle_timer(): void
    {
        app(LikeService::class)->like($this->ara, $this->anna);
        app(LikeService::class)->like($this->anna, $this->ara);
        $id = DatingMatch::query()->value('public_id');
        $this->tap($this->ara, 'm:chat:'.$id);
        $this->travel(40)->minutes();

        $this->tap($this->ara, 'chat:open:'.$id);
        $this->sendText($this->ara, 'still here');
        $this->assertSent('still here', $this->anna);
    }

    // R2-03 A member under review cannot keep browsing from an old card or loop in "who liked me"
    public function test_member_under_review_cannot_browse_from_callbacks(): void
    {
        $third = User::factory()->member(['display_name' => 'Nare'])->create();
        app(LikeService::class)->like($third, $this->ara);
        app(ModerationService::class)->rejectProfile($this->ara->profile, $this->admin(), 'x');

        $this->tap($this->ara, 'd:skip:'.$this->anna->public_id);
        $this->assertCount(0, $this->telegramCalls('sendPhoto'));

        $this->sendText($this->ara, '/likes');
        $this->assertSent('Your profile is not shown right now', $this->ara);
    }

    // R2-04 No distance from city-centre coordinates
    public function test_distance_is_shown_only_between_shared_locations(): void
    {
        $this->ara->profile->update(['location_source' => 'shared', 'latitude' => 40.20, 'longitude' => 44.55]);
        $this->anna->profile->update(['location_source' => 'manual']);
        $this->sendText($this->ara, '/search');
        $this->assertStringNotContainsString('km', $this->telegramCalls('sendPhoto')[0][1]['caption']);

        \App\Models\ProfileSkip::query()->delete();
        $this->anna->profile->update(['location_source' => 'shared']);
        $this->sendText($this->ara, '/search');
        $this->assertStringContainsString('km', $this->telegramCalls('sendPhoto')[1][1]['caption']);
    }

    // R2-05 Contact share arrives even with message notifications off
    public function test_contact_share_is_delivered_with_message_notifications_off(): void
    {
        app(LikeService::class)->like($this->ara, $this->anna);
        app(LikeService::class)->like($this->anna, $this->ara);
        $this->anna->notificationPreferences->update(['messages' => false]);

        app(ChatService::class)->shareContact($this->ara, DatingMatch::query()->first());

        $this->assertSent('@'.$this->ara->telegram_username, $this->anna);
    }

    // R2-06 A held profile stays held after an edit and stays appealable
    public function test_held_profile_stays_held_after_edit(): void
    {
        $this->anna->profile->update(['moderation_status' => 'held']);
        $this->tap($this->anna, 'p:e:bio');
        $this->sendText($this->anna, 'A changed description.');

        $this->assertSame(ModerationStatus::Held, $this->anna->profile->fresh()->moderation_status);
        $this->tap($this->anna, 'ap:start');
        $this->assertSame('appeal', $this->anna->conversationState()->first()->flow);
    }

    // R2-07 The profile status message carries an appeal button
    public function test_rejected_profile_status_offers_an_appeal(): void
    {
        app(ModerationService::class)->rejectProfile($this->anna->profile, $this->admin(), 'x');
        $this->sendText($this->anna, '/profile');

        $buttons = collect($this->telegramCalls('sendMessage'))->pluck('1.reply_markup.inline_keyboard')->flatten(2)->pluck('callback_data');
        $this->assertContains('ap:start', $buttons->all());
    }

    // R2-08 /delete during registration and "keep" returns to the registration step
    public function test_delete_then_keep_during_registration_keeps_the_step(): void
    {
        $tg = 7_300_000_010;
        $this->sendText($tg, '/start');
        $this->tap($tg, 'reg:begin');
        $this->tap($tg, 'lang:en');
        $this->tap($tg, 'reg:accept');
        $this->sendText($tg, '/delete');
        $this->tap($tg, 'acc:keep');

        $state = User::query()->where('telegram_id', $tg)->first()->conversationState;
        $this->assertSame(['registration', 'name'], [$state->flow, $state->step]);
    }

    // R2-10 A mistaken under-18 lock can be lifted by a moderator
    public function test_underage_lock_can_be_lifted(): void
    {
        $this->ara->update(['underage_locked_at' => now()]);
        $this->assertNotNull(app(ModerationService::class)->liftUnderageLock($this->ara, $this->admin(), 'ID checked in support'));

        $this->assertNull($this->ara->fresh()->underage_locked_at);
        $this->assertSent('under-18 lock was lifted', $this->ara);
    }

    // R2-14 Carry-over survives two incarnations blocked/reported by the same person
    public function test_reregistration_with_duplicate_blocks_and_reports_does_not_lock_out(): void
    {
        $tg = $this->ara->telegram_id;
        app(BlockService::class)->block($this->anna, $this->ara);
        app(ReportService::class)->create($this->anna, $this->ara, ReportCategory::Spam, null);
        $second = $this->reregister($this->ara->fresh());
        $second->update(['status' => 'active']);

        // Anna still holds a block and an open report against the first incarnation too.
        DB::table('blocks')->insert(['blocker_id' => $this->anna->id, 'blocked_id' => $this->ara->id, 'created_at' => now()]);
        \App\Models\Report::query()->create(['public_id' => 'dupreport001', 'reporter_id' => $this->anna->id, 'reported_user_id' => $this->ara->id,
            'category' => 'spam', 'priority' => 20, 'status' => 'pending', 'context' => 'discovery']);

        $third = $this->reregister($second);

        $this->assertTrue(app(BlockService::class)->existsBetween($this->anna->id, $third->id));
        $this->assertSame(1, \App\Models\Report::query()->where('reported_user_id', $third->id)->whereIn('status', ['pending', 'in_review'])->count());
        $this->assertSame('processed', $this->sendText($tg, '/help'));
    }

    // R2-15 Banning a deleted row bans the account the person opened again; a suspension ending keeps the ban
    public function test_ban_of_a_deleted_row_reaches_the_live_account(): void
    {
        $old = $this->ara->fresh();
        $live = $this->reregister($old);

        app(ModerationService::class)->ban($old->fresh(), $this->admin(), 'Scam');

        $this->assertSame(UserStatus::Banned, $live->fresh()->status);
    }

    public function test_suspension_ending_never_removes_an_identity_ban(): void
    {
        \App\Models\BannedIdentity::query()->create(['identity_hash' => $this->ara->identity_hash, 'created_at' => now()]);
        app(ModerationService::class)->suspend($this->ara, $this->admin(), now()->addHour(), 'x');
        $this->travel(2)->hours();
        app(ModerationService::class)->expireSuspension($this->ara->fresh());

        $this->assertTrue(\App\Models\BannedIdentity::query()->where('identity_hash', $this->ara->identity_hash)->exists());
    }

    // R2-16 An unexpected error while sending returns the notification to the queue
    public function test_unexpected_send_error_does_not_leave_the_row_claimed(): void
    {
        Queue::fake();
        app(LikeService::class)->like($this->ara, $this->anna);
        $id = Notification::query()->value('id');
        $this->mock(\App\Telegram\TelegramClient::class, fn ($mock) => $mock->shouldReceive('sendMessage')->andThrow(new \RuntimeException('boom')));

        try {
            app()->call([(new \App\Jobs\SendNotification($id))->withFakeQueueInteractions(), 'handle']);
        } catch (\Throwable) {
        }

        $row = Notification::query()->find($id);
        $this->assertSame('pending', $row->status);
        $this->assertNull($row->claimed_at);
        $this->assertNotNull($row->next_attempt_at);
    }

    // R2-19 The limit can never exceed 20
    public function test_daily_limit_cannot_be_raised_above_twenty(): void
    {
        app(Settings::class)->set('likes.daily_limit', 500);
        $this->assertSame(20, app(DailyLikeAllowance::class)->limit());

        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('daily_like_usage')->insert(['identity_hash' => str_repeat('q', 64), 'usage_date' => now()->toDateString(), 'used' => 0, 'quota' => 21, 'created_at' => now(), 'updated_at' => now()]);
    }

    // ---------------------------------------------------------------- pass 3

    // R3-02 A lifted restriction stays lifted across another delete and re-register
    public function test_lifted_underage_lock_is_not_inherited_again(): void
    {
        $this->ara->update(['underage_locked_at' => now()]);
        $second = $this->reregister($this->ara->fresh());
        $this->assertNotNull($second->underage_locked_at);

        app(ModerationService::class)->liftUnderageLock($second, $this->admin(), 'ID checked');
        $third = $this->reregister($second->fresh());

        $this->assertNull($third->underage_locked_at);
    }

    public function test_restored_suspension_is_not_inherited_again(): void
    {
        app(ModerationService::class)->suspend($this->ara, $this->admin(), now()->addDays(30), 'x');
        $second = $this->reregister($this->ara->fresh());
        app(ModerationService::class)->restore($second, $this->admin(), 'mistake');

        $third = $this->reregister($second->fresh());
        $this->assertNotSame(UserStatus::Suspended, $third->status);
    }

    // R3-03 Banning a deleted account twice records one ban
    public function test_ban_of_a_deleted_account_is_idempotent(): void
    {
        app(AccountDeletionService::class)->delete($this->ara);
        $admin = $this->admin();

        $this->assertNotNull(app(ModerationService::class)->ban($this->ara->fresh(), $admin, 'x'));
        $this->assertNull(app(ModerationService::class)->ban($this->ara->fresh(), $admin, 'x'));
        $this->assertSame(1, DB::table('moderation_actions')->where('action', 'ban')->count());
    }

    // ---------------------------------------------------------------- pass 4

    // R4-01 Hiding with a stale model cannot undo a ban committed meanwhile
    public function test_hide_with_a_stale_model_does_not_undo_a_ban(): void
    {
        $stale = User::query()->find($this->ara->id); // loaded as "active" before the ban
        app(ModerationService::class)->ban($this->ara, $this->admin(), 'x');

        app(ProfileService::class)->hide($stale);
        app(ProfileService::class)->show($stale);

        $this->assertSame(UserStatus::Banned, $this->ara->fresh()->status);
    }

    // R4-03 A re-registration that raced a ban of the old account is banned
    public function test_reregistration_sees_a_ban_committed_before_carry_over(): void
    {
        $old = $this->ara->fresh();
        app(AccountDeletionService::class)->delete($old);
        // The ban of the deleted row commits after the resolver's first check but before carry-over:
        \App\Models\BannedIdentity::query()->create(['identity_hash' => $old->identity_hash, 'created_at' => now()]);
        $new = User::query()->create(['public_id' => 'racerace0001', 'telegram_id' => 7_300_000_099, 'identity_hash' => $old->identity_hash,
            'status' => UserStatus::Registering, 'referral_code' => 'RACE0001']);

        $method = new \ReflectionMethod(\App\Services\UserResolver::class, 'carryOver');
        $method->invoke(app(\App\Services\UserResolver::class), $new);

        $this->assertSame(UserStatus::Banned, $new->fresh()->status);
    }

    // R4-04 Auto-hold does not overwrite a rejection
    public function test_auto_hold_does_not_overwrite_a_rejection(): void
    {
        config(['lovmi.moderation.auto_hide_reports' => 2]);
        $reporters = User::factory()->count(2)->member(['gender' => 'man'])->create();
        app(ReportService::class)->create($reporters[0], $this->anna, ReportCategory::Fake, null);
        app(ModerationService::class)->rejectProfile($this->anna->profile, $this->admin(), 'Fake photos');
        app(ReportService::class)->create($reporters[1], $this->anna, ReportCategory::Fake, null);

        $this->assertSame(ModerationStatus::Rejected, $this->anna->profile->fresh()->moderation_status);
    }

    // R4-05 The prune re-checks its criteria on the locked row; deletion is idempotent
    public function test_prune_does_not_delete_an_account_that_became_active(): void
    {
        $stale = User::factory()->create(['last_active_at' => now()->subDays(40)]);
        $stale->update(['status' => UserStatus::Active, 'registered_at' => now()]); // published meanwhile

        $deleted = app(AccountDeletionService::class)->delete($stale->replicate()->forceFill(['id' => $stale->id, 'status' => UserStatus::Registering]),
            fn (User $locked) => $locked->status === UserStatus::Registering && $locked->registered_at === null);

        $this->assertFalse($deleted);
        $this->assertSame(UserStatus::Active, $stale->fresh()->status);
    }

    public function test_double_deletion_creates_one_deletion_record(): void
    {
        $stale = User::query()->find($this->ara->id);
        app(AccountDeletionService::class)->delete($this->ara);
        $this->assertFalse(app(AccountDeletionService::class)->delete($stale));

        $this->assertSame(1, \App\Models\AccountDeletionRequest::query()->count());
    }

    // ---------------------------------------------------------------- pass 5

    // R5-03 An account deleted between loading and updating is treated as a new person
    public function test_resolve_does_not_write_to_an_account_deleted_meanwhile(): void
    {
        $telegramId = $this->ara->telegram_id;
        $stale = User::query()->find($this->ara->id);
        app(AccountDeletionService::class)->delete($this->ara);

        // Simulates the stale read: the resolver's conditional write finds no live row and starts over.
        $resolver = app(\App\Services\UserResolver::class);
        DB::table('users')->where('id', $stale->id)->update(['last_active_at' => now()->subDays(40)]);
        [$user, $created] = $resolver->resolve(['id' => $telegramId, 'is_bot' => false, 'first_name' => 'T']);

        $this->assertTrue($created);
        $this->assertNotSame($stale->id, $user->id);
        $this->assertSame('deleted', User::query()->find($stale->id)->status->value);
    }
}
