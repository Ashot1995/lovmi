<?php

namespace Tests\Feature\Bot;

use App\Enums\NotificationType;
use App\Jobs\SendNotification;
use App\Models\City;
use App\Models\Like;
use App\Models\Notification;
use App\Models\User;
use App\Monetization\Features;
use App\Services\BlockService;
use App\Services\DiscoveryService;
use App\Services\MatchService;
use App\Services\Metrics;
use App\Services\NotificationService;
use App\Services\Reengagement;
use App\Telegram\TelegramClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Automatic re-engagement messages: honest, deduplicated, configurable, tracked. */
class ReengagementTest extends TestCase
{
    use RefreshDatabase;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeTelegram();
        $this->member = User::factory()->member(['gender' => 'man', 'display_name' => 'Aram'], ['interested_in' => 'women'])->create(['telegram_id' => 7500001]);
    }

    private function woman(array $profile = []): User
    {
        return User::factory()->member(['gender' => 'woman'] + $profile, ['interested_in' => 'men'])->create();
    }

    /** The member was last active $days ago. */
    private function idle(float $days, ?User $user = null): void
    {
        ($user ?? $this->member)->forceFill(['last_active_at' => now()->subMinutes((int) round($days * 1440))])->save();
    }

    private function run_(): array
    {
        return app(Reengagement::class)->run();
    }

    private function metric(string $name): int
    {
        return (int) DB::table('metric_counters')->where('metric', $name)->sum('value');
    }

    private function lastNotification(): ?Notification
    {
        return Notification::query()->where('type', NotificationType::Reengagement)->latest('id')->first();
    }

    private function buttonData(): ?string
    {
        $call = collect($this->telegramCalls('sendMessage'))->last();

        return $call[1]['reply_markup']['inline_keyboard'][0][0]['callback_data'] ?? null;
    }

    private function configure(string $kind, array $values): void
    {
        DB::table('reengagement_campaigns')->where('key', $kind)->update($values);
        app(Reengagement::class)->forget();
    }

    public function test_five_days_of_inactivity_sends_the_message_once_with_a_button(): void
    {
        $this->woman();
        $this->idle(5.2);

        $this->assertSame(1, $this->run_()['inactive_5']);
        $this->assertSent('💜 Your soulmate might already be on Lovmi. Discover new people! ✨', $this->member);
        $id = $this->lastNotification()->id;
        $this->assertSame("re:{$id}", $this->buttonData());
        $this->assertSame(1, $this->metric('reengage_sent:inactive_5'));

        // Same period of inactivity: never twice.
        $this->travel(3)->days();
        $this->assertSame(0, array_sum($this->run_()));
    }

    public function test_nothing_is_sent_when_there_is_nobody_to_discover(): void
    {
        $this->idle(5.2);

        $this->assertSame(0, array_sum($this->run_()));
        $this->assertCount(0, $this->telegramCalls('sendMessage'));
    }

    public function test_new_profiles_only_when_someone_was_published_since_the_last_visit(): void
    {
        $this->woman(['published_at' => now()->subDays(10)]);
        $this->idle(3.5);
        $this->assertSame(0, $this->run_()['new_profiles'], 'an old profile is not "new"');

        $this->woman(['published_at' => now()->subDay()]);
        $this->assertSame(1, $this->run_()['new_profiles']);
        $this->assertSent('✨ New connections are waiting for you!', $this->member);
    }

    public function test_ten_days_sends_the_second_message_and_only_one_per_run(): void
    {
        $this->woman(['published_at' => now()->subDay()]);
        $this->idle(10.3);

        $sent = $this->run_();
        $this->assertSame(1, array_sum($sent));
        $this->assertSame(1, $sent['inactive_10']);
        $this->assertSent('💌 Maybe today is the day you meet your special someone.', $this->member);
    }

    public function test_minimum_gap_between_two_automatic_messages(): void
    {
        $this->woman(['published_at' => now()->subHour()]);
        $this->idle(3.1);
        $this->assertSame(1, $this->run_()['new_profiles']);

        // Two days later the member is idle 5.1 days, but the last message was only a day ago at most.
        $this->travel(1)->days();
        $this->idle(5.1); // (simulates the same silence; last_reminded_at is a day old)
        $this->assertSame(0, array_sum($this->run_()));

        $this->travel(1)->days();
        $this->assertSame(1, $this->run_()['inactive_5']);
    }

    public function test_members_inactive_for_long_are_not_suddenly_messaged(): void
    {
        $this->woman();
        $this->idle(40);

        $this->assertSame(0, array_sum($this->run_()));
    }

    public function test_reminders_switched_off_means_no_message(): void
    {
        $this->woman();
        $this->member->notificationPreferences()->update(['reminders' => false]);
        $this->idle(5.2);

        $this->assertSame(0, array_sum($this->run_()));
    }

    /** Review round 9: quiet hours at run time do not use up the member's turn; a later run still reaches them. */
    public function test_quiet_hours_postpone_without_using_the_turn(): void
    {
        $this->woman();
        $this->member->notificationPreferences()->update(['quiet_start' => 10, 'quiet_end' => 16, 'timezone' => 'UTC']);
        $this->travelTo(now()->startOfDay()->addHours(15));
        $this->idle(5.2);

        $this->assertSame(0, array_sum($this->run_()));
        $this->assertSame(0, Notification::query()->count());
        $this->assertNull($this->member->fresh()->last_reminded_at);

        // Same day, after quiet hours (e.g. a run delayed by a deploy), still within the window.
        $this->travel(2)->hours();
        $this->assertSame(1, $this->run_()['inactive_5']);
    }

    /** Review round 9: a delivery that falls into quiet hours is skipped, not sent. */
    public function test_delayed_delivery_in_quiet_hours_is_skipped(): void
    {
        $this->woman();
        $this->idle(5.2);
        $since = $this->member->last_active_at->getTimestamp();
        $id = DB::table('notifications')->insertGetId(['user_id' => $this->member->id, 'type' => 'reengagement', 'dedupe_key' => 're:test',
            'payload' => json_encode(['kind' => 'inactive_5', 'idle_since' => $since]), 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
        $this->member->notificationPreferences()->update(['quiet_start' => 0, 'quiet_end' => 23, 'timezone' => 'UTC']);
        $this->travelTo(now()->startOfDay()->addHours(12));

        SendNotification::dispatchSync($id);

        $this->assertSame('quiet_hours', DB::table('notifications')->where('id', $id)->value('error'));
        $this->assertCount(0, $this->telegramCalls('sendMessage'));
    }

    /** Review round 9: "at least 2 days" is the run two days later, even though the stamp is a little after it starts. */
    public function test_minimum_gap_is_exact_at_a_fixed_daily_run_time(): void
    {
        $this->woman();
        $runAt = now()->startOfDay()->addHours(15);
        $this->travelTo($runAt);
        $this->idle(5.2);
        $this->member->forceFill(['last_reminded_at' => $runAt->copy()->subDays(2)->addSeconds(5)])->save();

        $this->assertSame(1, $this->run_()['inactive_5']);
    }

    public function test_hidden_suspended_and_bot_blocked_members_get_nothing(): void
    {
        $this->woman();
        foreach ([['status' => 'hidden'], ['status' => 'suspended', 'suspended_until' => now()->addDay()], ['bot_blocked_at' => now()]] as $i => $state) {
            User::factory()->member(['gender' => 'man'], ['interested_in' => 'women'])->create(['telegram_id' => 7500100 + $i] + $state)
                ->forceFill(['last_active_at' => now()->subDays(5)->subHours(5)])->save();
        }
        $this->member->forceFill(['last_active_at' => now()])->save();

        $this->assertSame(0, array_sum($this->run_()));
    }

    public function test_a_restricted_members_tap_is_not_counted(): void
    {
        $this->woman();
        $this->idle(5.2);
        $this->run_();
        $data = $this->buttonData();
        $this->member->forceFill(['status' => 'suspended', 'suspended_until' => now()->addDay()])->save();

        $this->tap($this->member, $data);
        $this->assertSame(0, $this->metric('reengage_clicked:inactive_5'));
    }

    /** Review round 9: a like to someone who is active is not counted as bringing them back. */
    public function test_like_return_counts_only_members_who_had_been_away(): void
    {
        app(Features::class)->set('who_liked_me', 'everyone', null);
        $anna = $this->woman();
        $this->member->forceFill(['last_active_at' => now()->subHours(2)])->save();
        $this->sendText($anna, '/search');
        $this->travel(2)->seconds();
        $this->sendText($anna, '❤️');
        $this->travel(10)->minutes();
        $this->sendText($this->member, '/help');
        $this->assertSame(0, $this->metric('reengage_returned:like'));

        $lilit = $this->woman();
        $this->member->forceFill(['last_active_at' => now()->subDays(3)])->save();
        $this->travel(31)->minutes();
        $this->sendText($lilit, '/search');
        $this->travel(2)->seconds();
        $this->sendText($lilit, '❤️');
        $this->travel(10)->minutes();
        $this->sendText($this->member, '/help');
        $this->assertSame(1, $this->metric('reengage_returned:like'));
    }

    public function test_a_member_who_came_back_before_delivery_gets_nothing(): void
    {
        $this->woman();
        $this->idle(5.2);
        $key = 're:inactive_5:'.$this->member->id.':'.$this->member->last_active_at->getTimestamp();
        DB::table('notifications')->insert(['user_id' => $this->member->id, 'type' => 'reengagement', 'dedupe_key' => $key,
            'payload' => json_encode(['kind' => 'inactive_5', 'idle_since' => $this->member->last_active_at->getTimestamp()]),
            'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
        $this->member->forceFill(['last_active_at' => now()])->save();

        (new SendNotification((int) DB::table('notifications')->where('dedupe_key', $key)->value('id')))->handle(...array_map('app', [
            TelegramClient::class, BlockService::class, MatchService::class, DiscoveryService::class, Metrics::class,
        ]));

        $this->assertSame('no_longer_relevant', DB::table('notifications')->where('dedupe_key', $key)->value('error'));
    }

    public function test_button_tap_is_counted_once_and_opens_browsing(): void
    {
        $this->woman();
        $this->idle(5.2);
        $this->run_();
        $data = $this->buttonData();

        $this->tap($this->member, $data);
        $this->tap($this->member, $data);

        $this->assertSame(1, $this->metric('reengage_clicked:inactive_5'));
        $this->assertNotNull($this->lastNotification()->clicked_at);
        // Browsing started: the persistent ❤️ 💌 👎 💤 keyboard was sent.
        $this->assertTrue(collect($this->telegramCalls('sendMessage'))->contains(fn ($c) => isset($c[1]['reply_markup']['keyboard'])));
        // Coming back counts as "returned" once.
        $this->assertSame(1, $this->metric('reengage_returned:inactive_5'));
    }

    public function test_someone_elses_notification_id_is_not_counted(): void
    {
        $other = $this->woman();
        $this->idle(5.2, $other);
        $this->member->forceFill(['last_active_at' => now()->subDays(5)->subHours(5)])->save();
        $this->run_();
        $notification = Notification::query()->where('user_id', $other->id)->first() ?? $this->lastNotification();

        $stranger = User::factory()->member(['gender' => 'man'], ['interested_in' => 'women'])->create(['telegram_id' => 7500099]);
        $this->tap($stranger, 're:'.$notification->id);

        $this->assertNull($notification->fresh()->clicked_at);
    }

    public function test_texts_follow_the_language_and_admin_overrides_are_escaped(): void
    {
        $this->woman();
        $this->member->forceFill(['locale' => 'ru'])->save();
        $this->idle(5.2);
        $this->run_();
        $this->assertSent('Возможно, ваша вторая половинка уже в Lovmi', $this->member);

        $member2 = User::factory()->member(['gender' => 'man'], ['interested_in' => 'women'])->create(['telegram_id' => 7500002, 'locale' => 'hy']);
        $this->configure('inactive_5', ['texts' => json_encode(['hy' => 'Բարև <b>ընկեր</b> & Lovmi'])]);
        $this->idle(5.2, $member2);
        $this->run_();
        $this->assertSent('Բարև &lt;b&gt;ընկեր&lt;/b&gt; &amp; Lovmi', $member2);
    }

    public function test_disabled_kind_is_not_sent_even_if_already_queued(): void
    {
        $this->woman(['published_at' => now()->subDays(10)]);
        $this->configure('inactive_5', ['enabled' => false]);
        $this->idle(5.2);
        $this->assertSame(0, array_sum($this->run_()));

        // A like notification queued before the admin switched likes off is skipped too.
        $this->configure('like', ['enabled' => false]);
        $anna = $this->woman();
        $this->sendText($anna, '/search');
        Like::query()->create(['liker_id' => $anna->id, 'liked_id' => $this->member->id, 'usage_date' => now()->toDateString(), 'created_at' => now()]);
        app(NotificationService::class)->likeReceived($this->member, Like::query()->latest('id')->first());
        $this->assertSame('disabled_by_admin', Notification::query()->where('type', NotificationType::LikeReceived)->value('error'));
    }

    public function test_new_like_notification_uses_the_configured_text_and_tracks_the_tap(): void
    {
        app(Features::class)->set('who_liked_me', 'everyone', null);
        $anna = $this->woman();
        $this->idle(2); // away: the like brings them back
        $this->sendText($anna, '/search');
        $this->travel(2)->seconds();
        $this->sendText($anna, '❤️');

        $this->assertSent('❤️ Someone liked you!', $this->member);
        $data = collect($this->telegramCalls('sendMessage'))->first(fn ($c) => $c[1]['chat_id'] == $this->member->telegram_id)[1]['reply_markup']['inline_keyboard'][0][0];
        $this->assertSame('❤️ See who liked me', $data['text']);
        $this->assertSame(1, $this->metric('reengage_sent:like'));

        $this->travel(10)->minutes();
        $this->tap($this->member, $data['callback_data']);
        $this->assertSame(1, $this->metric('reengage_clicked:like'));
        $this->assertSame(1, $this->metric('reengage_returned:like'));
        // "Who liked me" opened, showing Anna's card.
        $this->assertSent($anna->profile->display_name, $this->member);
    }

    public function test_no_like_notification_without_a_real_pending_like(): void
    {
        $anna = $this->woman();
        $like = Like::query()->create(['liker_id' => $anna->id, 'liked_id' => $this->member->id, 'usage_date' => now()->toDateString(), 'created_at' => now()]);
        $like->delete(); // e.g. withdrawn before delivery
        app(NotificationService::class)->likeReceived($this->member, $like);

        $this->assertNotSent('Someone liked you', $this->member);
    }

    private const NEWCOMER = 7500050;

    private function startRegistration(): User
    {
        $this->sendText(self::NEWCOMER, '/start');
        $this->tap(self::NEWCOMER, 'reg:begin');
        $this->tap(self::NEWCOMER, 'lang:en');
        $this->tap(self::NEWCOMER, 'reg:accept');

        return User::query()->where('telegram_id', self::NEWCOMER)->firstOrFail();
    }

    public function test_incomplete_registration_gets_one_nudge_and_completion_is_tracked(): void
    {
        $newcomer = $this->startRegistration();
        $this->travel(25)->hours();

        $this->assertSame(1, $this->run_()['registration']);
        $this->assertSent('👋 Complete your registration and start meeting new people.', $newcomer);
        $data = $this->buttonData();
        $this->assertStringStartsWith('re:', $data);
        $this->assertSame(0, $this->run_()['registration'], 'once per registration attempt');

        // The button offers to continue where they stopped.
        $this->tap(self::NEWCOMER, $data);
        $this->assertSame(1, $this->metric('reengage_clicked:registration'));
        $this->assertSame(1, $this->metric('reengage_returned:registration'));
        $this->assertSent('unfinished registration', $newcomer);

        // Finishing the registration is counted as a completed registration after the message.
        $this->tap(self::NEWCOMER, 'reg:resume');
        $this->sendText(self::NEWCOMER, 'Anna');
        $this->sendText(self::NEWCOMER, '28');
        $this->tap(self::NEWCOMER, 'reg:g:woman');
        $this->tap(self::NEWCOMER, 'reg:i:men');
        $this->sendText(self::NEWCOMER, '🏙 Choose a city');
        $this->tap(self::NEWCOMER, 'reg:c:AM');
        $this->tap(self::NEWCOMER, 'reg:ct:'.City::query()->where('name_en', 'Yerevan')->value('id'));
        $this->tap(self::NEWCOMER, 'reg:pskip');
        $this->sendText(self::NEWCOMER, 'I enjoy travelling, music and meeting new people.');
        $this->tap(self::NEWCOMER, 'reg:in:serious');
        $this->tap(self::NEWCOMER, 'reg:tgok');
        $this->tap(self::NEWCOMER, 'reg:publish');

        $this->assertTrue($newcomer->fresh()->isMember());
        $this->assertSame(1, $this->metric('reengage_registered:registration'));
    }

    public function test_registration_nudge_needs_a_real_unfinished_registration(): void
    {
        // Saw only the welcome message (no registration conversation): nothing to complete yet.
        $this->sendText(self::NEWCOMER, '/start');
        $this->travel(25)->hours();
        $this->assertSame(0, $this->run_()['registration']);

        // Too long ago: not suddenly messaged.
        $this->startRegistration();
        $this->travel(5)->days();
        $this->assertSame(0, $this->run_()['registration']);
    }

    public function test_thresholds_are_configurable(): void
    {
        $this->woman();
        $this->configure('inactive_5', ['threshold' => 2]);
        $this->idle(2.1);

        $this->assertSame(1, $this->run_()['inactive_5']);
    }
}
