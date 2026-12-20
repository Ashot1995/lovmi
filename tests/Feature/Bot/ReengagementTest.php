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
use App\Services\Settings;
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

    public function test_incomplete_registration_is_reminded_and_completion_is_tracked(): void
    {
        $newcomer = $this->startRegistration();
        $this->travel(25)->hours();

        $this->assertSame(1, $this->run_()['registration']);
        $this->assertSent("👋 You haven't completed your Lovmi registration yet!\nContinue your registration, discover new people nearby, and maybe find someone special. ❤️", $newcomer);
        $data = $this->buttonData();
        $this->assertStringStartsWith('re:', $data);
        $this->assertSame(0, $this->run_()['registration'], 'never twice within 24 hours');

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

        // Registration completed: the reminders stop.
        $this->assertSame([], $this->runDaily(3, $newcomer));
    }

    public function test_unfinished_registration_is_reminded_every_24_hours_while_it_stays_unfinished(): void
    {
        $newcomer = $this->startRegistration();
        // Someone who only opened the bot has status "registering" too.
        $this->sendText(7500051, '/start');
        $visitor = User::query()->where('telegram_id', 7500051)->firstOrFail();
        $this->assertSame('registering', $visitor->status->value);

        $this->assertSame(0, $this->run_()['registration'], 'not within the first 24 hours');
        $days = array_fill_keys(range(1, 6), 'registration');
        $this->assertSame($days, $this->runDaily(6, $newcomer));
        $this->assertSame(6, Notification::query()->where('user_id', $visitor->id)->where('status', 'sent')->count());
        $this->assertSame(12, $this->metric('reengage_sent:registration'));

        // A second run on the same day (a retry, an overlapping run) sends nothing more.
        $this->assertSame(0, array_sum($this->run_()));
        $this->travel(12)->hours();
        $this->assertSame(0, array_sum($this->run_()));
    }

    public function test_registration_reminders_stop_when_the_status_changes(): void
    {
        $newcomer = $this->startRegistration();
        $this->assertSame([1 => 'registration'], $this->runDaily(1, $newcomer));

        // Banned (any status other than "registering"): nothing more.
        $newcomer->forceFill(['status' => 'banned'])->save();
        $this->assertSame([], $this->runDaily(3, $newcomer));

        // A reminder queued just before the status changed is not delivered either.
        $id = DB::table('notifications')->insertGetId(['user_id' => $newcomer->id, 'type' => 'reengagement', 'dedupe_key' => 're:test',
            'payload' => json_encode(['kind' => 'registration', 'idle_since' => $newcomer->last_active_at->getTimestamp()]),
            'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
        SendNotification::dispatchSync($id);
        $this->assertSame('skipped', DB::table('notifications')->where('id', $id)->value('status'));
    }

    public function test_registration_reminders_pause_while_the_member_is_registering_again(): void
    {
        $newcomer = $this->startRegistration();
        $this->assertSame([1 => 'registration'], $this->runDaily(1, $newcomer));

        // Back in the bot (still unfinished): no reminder for the next 24 hours of silence, then again.
        $this->travel(20)->hours();
        $this->sendText(self::NEWCOMER, 'Anna');
        $this->travel(4)->hours();
        $this->assertSame(0, $this->run_()['registration']);
        $this->assertSame([1 => 'registration'], $this->runDaily(1, $newcomer));
    }

    public function test_registration_reminders_respect_blocked_bots_preferences_quiet_hours_and_restrictions(): void
    {
        $newcomer = $this->startRegistration();
        $this->travelTo(now()->addDays(2)->startOfDay()->addHours(15));

        $newcomer->forceFill(['bot_blocked_at' => now()])->save();
        $this->assertSame(0, $this->run_()['registration'], 'bot blocked');
        $newcomer->forceFill(['bot_blocked_at' => null, 'underage_locked_at' => now()])->save();
        $this->assertSame(0, $this->run_()['registration'], 'under-18 lock');
        $newcomer->forceFill(['underage_locked_at' => null])->save();

        $newcomer->notificationPreferences()->updateOrCreate([], ['reminders' => false, 'timezone' => 'UTC']);
        $this->assertSame(0, $this->run_()['registration'], 'reminders switched off');
        $newcomer->notificationPreferences()->update(['reminders' => true, 'quiet_start' => 10, 'quiet_end' => 16]);
        $this->assertSame(0, $this->run_()['registration'], 'quiet hours');
        $this->assertSame(0, Notification::query()->where('user_id', $newcomer->id)->count());
        $this->assertNull($newcomer->fresh()->last_reminded_at);

        // After quiet hours the same day: the reminder goes out.
        $this->travel(2)->hours();
        $this->assertSame(1, $this->run_()['registration']);
    }

    public function test_failed_registration_reminders_are_counted_and_a_blocked_bot_ends_them(): void
    {
        $newcomer = $this->startRegistration();
        $this->travel(25)->hours();
        $this->telegramFails(500, 'Internal Server Error');
        $this->run_();
        $this->telegramFails(400, 'Bad Request: message text is empty');
        $this->travel(1)->days();
        $this->run_();
        $this->assertSame('failed', $this->lastNotification()->status);
        $this->assertSame(1, $this->metric('reengage_failed:registration'));

        // A failed delivery does not end the reminders; a blocked bot does.
        $this->telegramFails(403, 'Forbidden: bot was blocked by the user');
        $this->travel(1)->days();
        $this->run_();
        $this->assertNotNull($newcomer->fresh()->bot_blocked_at);
        $this->assertSame(2, $this->metric('reengage_failed:registration'));
        $this->assertSame(0, $this->metric('reengage_sent:registration'));
        $this->fakeTelegram();
        $this->assertSame([], $this->runDaily(3, $newcomer));
    }

    public function test_registration_reminder_follows_the_members_language(): void
    {
        $newcomer = $this->startRegistration();
        $this->sendText(7500052, '/start');
        $second = User::query()->where('telegram_id', 7500052)->firstOrFail();
        $newcomer->forceFill(['locale' => 'ru'])->save();
        $second->forceFill(['locale' => 'hy'])->save();
        $this->travel(25)->hours();

        $this->run_();

        $this->assertSent('👋 Ты ещё не завершил регистрацию в Lovmi!', $newcomer);
        $this->assertSent('👋 Դու դեռ չես ավարտել Lovmi-ում գրանցումը։', $second);
    }

    public function test_thresholds_are_configurable(): void
    {
        $this->woman();
        $this->configure('inactive_5', ['threshold' => 2]);
        $this->idle(2.1);

        $this->assertSame(1, $this->run_()['inactive_5']);
    }

    /**
     * Runs the daily job once a day for $days days; returns [day => kind] for the days a message was queued for
     * the member (other test members grow idle too and get their own).
     */
    private function runDaily(int $days, ?User $user = null): array
    {
        $query = fn () => Notification::query()->where('user_id', ($user ?? $this->member)->id)->where('type', NotificationType::Reengagement);
        $log = [];
        for ($day = 1; $day <= $days; $day++) {
            $seen = (int) $query()->max('id');
            $this->travel(1)->days();
            $this->run_();
            foreach ($query()->where('id', '>', $seen)->get() as $notification) {
                $log[$day] = $notification->payload['kind'];
            }
        }

        return $log;
    }

    /** A like from $liker that is waiting for the member's answer. */
    private function pendingLike(User $liker): Like
    {
        return Like::query()->create(['liker_id' => $liker->id, 'liked_id' => $this->member->id, 'usage_date' => now()->toDateString(), 'created_at' => now()]);
    }

    public function test_reminders_continue_on_the_ongoing_schedule_for_as_long_as_the_member_stays_away(): void
    {
        $this->woman(['published_at' => now()->subDays(10)]);
        $this->idle(0.2);

        $log = $this->runDaily(125);

        $this->assertSame([
            5 => 'inactive_5', 10 => 'inactive_10',
            14 => 'ongoing_discover', 20 => 'ongoing_discover', 30 => 'ongoing_discover', 45 => 'ongoing_discover',
            60 => 'ongoing_discover', 90 => 'ongoing_discover', 120 => 'ongoing_discover',
        ], $log);
        $this->assertSame(7, Notification::query()->where('user_id', $this->member->id)->where('status', 'sent')->where('payload->kind', 'ongoing_discover')->count());
        // The same reason every time (nothing else is true), yet never the same text twice in a row.
        $texts = array_slice($this->sentTexts($this->member), 2);
        $first = '💜 It has been a while! There are people on Lovmi you have not met yet.';
        $second = '👋 We miss you on Lovmi. Someone interesting may be just a tap away.';
        $this->assertSame([$first, $second, $first, $second, $first, $second, $first], $texts);
    }

    public function test_ongoing_reminders_take_turns_between_the_reasons_that_are_true(): void
    {
        app(Features::class)->set('who_liked_me', 'everyone', null);
        $this->idle(13.2);
        $this->pendingLike($this->woman(['published_at' => now()->subDays(20)]));
        $this->woman(['published_at' => now()->subDay()]);

        $log = $this->runDaily(47);

        $this->assertSame([1 => 'ongoing_likes', 7 => 'ongoing_new_profiles', 17 => 'ongoing_discover', 32 => 'ongoing_likes', 47 => 'ongoing_new_profiles'], $log);
        $this->assertSame([
            '❤️ Someone liked you while you were away. Come and see who!',
            '🌟 There are new profiles for you that you have not seen yet.',
            '💜 It has been a while! There are people on Lovmi you have not met yet.',
            '💘 A like is still waiting for your answer on Lovmi.',
            '✨ New people have joined Lovmi since your last visit. Take a look!',
        ], $this->sentTexts($this->member));
        // The like reminder's button opens "who liked me"; the tap is counted for its kind.
        $buttons = collect($this->telegramCalls('sendMessage'))->filter(fn ($call) => $call[1]['chat_id'] == $this->member->telegram_id)
            ->map(fn ($call) => $call[1]['reply_markup']['inline_keyboard'][0][0])->values();
        $this->assertSame('❤️ See who liked me', $buttons[0]['text']);
        $this->assertSame('✨ See new people', $buttons[1]['text']);
        $this->tap($this->member, $buttons[3]['callback_data']);
        $this->assertSame(1, $this->metric('reengage_clicked:ongoing_likes'));
    }

    public function test_ongoing_reminders_never_invent_a_reason(): void
    {
        app(Features::class)->set('who_liked_me', 'everyone', null);
        $this->idle(14.2);
        // Nobody to discover, no like, no new profile: nothing is said, and the turn is not used up.
        $this->assertSame(0, array_sum($this->run_()));
        $this->assertSame(0, Notification::query()->count());
        $this->assertNull($this->member->fresh()->last_reminded_at);

        // A profile published before the member left: only "people to discover" is true.
        $anna = $this->woman(['published_at' => now()->subDays(20)]);
        $this->assertSame(['ongoing_discover' => 1], array_filter($this->run_()));

        // A like queued as the reason but withdrawn before delivery is not announced.
        $like = $this->pendingLike($anna);
        $id = DB::table('notifications')->insertGetId(['user_id' => $this->member->id, 'type' => 'reengagement', 'dedupe_key' => 're:test',
            'payload' => json_encode(['kind' => 'ongoing_likes', 'idle_since' => $this->member->last_active_at->getTimestamp(), 'step' => 1, 'variant' => 1]),
            'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
        $like->delete();
        SendNotification::dispatchSync($id);
        $this->assertSame('no_longer_relevant', DB::table('notifications')->where('id', $id)->value('error'));
        $this->assertNotSent('like', $this->member);
    }

    public function test_like_reason_is_not_used_when_who_liked_me_is_switched_off(): void
    {
        app(Features::class)->set('who_liked_me', 'disabled', null);
        $this->idle(14.2);
        $this->pendingLike($this->woman(['published_at' => now()->subDays(20)]));

        $this->assertSame(['ongoing_discover' => 1], array_filter($this->run_()));
    }

    public function test_ongoing_reminders_stop_when_the_member_returns_and_the_return_is_counted(): void
    {
        $this->woman(['published_at' => now()->subDays(20)]);
        $this->idle(14.2);
        $this->assertSame(1, $this->run_()['ongoing_discover']);

        $this->travel(1)->days();
        $this->sendText($this->member, '/help');
        $this->assertSame(1, $this->metric('reengage_returned:ongoing_discover'));

        // Active again: the schedule starts over from the member's new last activity.
        $this->assertSame([5 => 'inactive_5', 10 => 'inactive_10', 14 => 'ongoing_discover'], $this->runDaily(15));
    }

    public function test_ongoing_reminders_respect_the_reminders_switch_bot_blocks_and_ineligible_accounts(): void
    {
        $this->woman(['published_at' => now()->subDays(40)]);
        foreach ([['status' => 'hidden'], ['status' => 'suspended', 'suspended_until' => now()->addDay()], ['bot_blocked_at' => now()]] as $i => $state) {
            User::factory()->member(['gender' => 'man'], ['interested_in' => 'women'])->create(['telegram_id' => 7500200 + $i] + $state)
                ->forceFill(['last_active_at' => now()->subDays(30)->subHours(5)])->save();
        }
        $this->member->notificationPreferences()->update(['reminders' => false]);
        $this->idle(30.2);

        $this->assertSame(0, array_sum($this->run_()));

        // Switched back on within the step's window: the reminder goes out.
        $this->member->notificationPreferences()->update(['reminders' => true]);
        $this->assertSame(1, $this->run_()['ongoing_discover']);
    }

    public function test_ongoing_reminders_respect_the_minimum_gap_and_quiet_hours(): void
    {
        $this->woman(['published_at' => now()->subDays(40)]);
        $this->travelTo(now()->startOfDay()->addHours(15));
        $this->idle(20.2);
        $this->member->forceFill(['last_reminded_at' => now()->subDay()])->save();
        $this->assertSame(0, array_sum($this->run_()), 'a message went out yesterday');

        // Next day the gap is over, but the member is in quiet hours: not now, and the turn is kept.
        $this->travel(1)->days();
        $this->member->notificationPreferences()->update(['quiet_start' => 10, 'quiet_end' => 16, 'timezone' => 'UTC']);
        $this->assertSame(0, array_sum($this->run_()));
        $this->assertSame(0, Notification::query()->count());

        // The day after, outside quiet hours and still within the step's window.
        $this->member->notificationPreferences()->update(['quiet_start' => null, 'quiet_end' => null]);
        $this->travel(1)->days();
        $this->assertSame(1, $this->run_()['ongoing_discover']);
        // One message per step.
        $this->member->forceFill(['last_reminded_at' => null])->save();
        $this->assertSame(0, array_sum($this->run_()));
    }

    public function test_members_already_away_for_months_join_the_schedule_at_their_next_step(): void
    {
        $this->woman(['published_at' => now()->subDays(300)]);
        $this->idle(200.2);

        // Steps: … 180, 210. Nothing until day 210.
        $this->assertSame([10 => 'ongoing_discover'], $this->runDaily(12));
    }

    public function test_ongoing_schedule_texts_and_switches_are_configurable(): void
    {
        $this->woman(['published_at' => now()->subDays(40)]);
        $settings = app(Settings::class);
        $settings->set('reengagement.ongoing_start_days', 11);
        $settings->set('reengagement.ongoing_repeat_days', 7);
        $this->configure('ongoing_discover', ['texts' => json_encode(['en_2' => 'Second <text>'])]);
        $this->idle(16.2);

        // Start 11: steps 11, 17, 27, 42, 57, then every 7 days.
        $this->assertSame([1 => 'ongoing_discover', 11 => 'ongoing_discover'], $this->runDaily(12));
        $this->assertSame(['Second &lt;text&gt;', '💜 It has been a while! There are people on Lovmi you have not met yet.'], $this->sentTexts($this->member));
        $this->travel(30)->days();
        $this->assertSame([1 => 'ongoing_discover', 6 => 'ongoing_discover', 13 => 'ongoing_discover'], $this->runDaily(14), 'day 57 (still in its window), then 64 and 71');

        // All three reasons switched off: the ongoing reminders are off.
        foreach (Reengagement::ONGOING as $kind) {
            $this->configure($kind, ['enabled' => false]);
        }
        $this->assertSame([], $this->runDaily(30));
    }

    public function test_ongoing_texts_exist_in_every_language(): void
    {
        $engage = app(Reengagement::class);
        $texts = [];
        foreach (Reengagement::ONGOING as $kind) {
            foreach (['en', 'ru', 'hy'] as $locale) {
                foreach ([0, 1] as $variant) {
                    $texts[] = $text = $engage->text($kind, $locale, $variant);
                    $this->assertStringNotContainsString('bot.reengage', $text, "{$kind} {$locale} {$variant}");
                }
            }
        }
        $this->assertCount(18, array_unique($texts));
    }

    public function test_undelivered_messages_are_counted_as_failed(): void
    {
        $this->woman(['published_at' => now()->subDays(40)]);
        $this->idle(14.2);
        $this->telegramFails(400, 'Bad Request: message text is empty');
        $this->run_();
        $this->assertSame('failed', $this->lastNotification()->status);

        $blocked = User::factory()->member(['gender' => 'man'], ['interested_in' => 'women'])->create(['telegram_id' => 7500003]);
        $this->member->forceFill(['last_active_at' => now()])->save();
        $this->idle(14.2, $blocked);
        $this->telegramFails(403, 'Forbidden: bot was blocked by the user');
        $this->run_();
        $this->assertNotNull($blocked->fresh()->bot_blocked_at);

        $this->assertSame(2, $this->metric('reengage_failed:ongoing_discover'));
        $this->assertSame(0, $this->metric('reengage_sent:ongoing_discover'));
        // Blocked: no further reminders.
        $this->fakeTelegram();
        $this->assertSame([], $this->runDaily(20, $blocked));
    }
}
