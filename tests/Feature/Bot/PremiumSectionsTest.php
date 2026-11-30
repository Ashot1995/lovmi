<?php

namespace Tests\Feature\Bot;

use App\Enums\UserStatus;
use App\Models\AccountDeletionRequest;
use App\Models\DatingMatch;
use App\Models\Like;
use App\Models\Notification;
use App\Models\Subscription;
use App\Models\User;
use App\Monetization\Features;
use App\Services\BlockService;
use App\Services\DataExportService;
use App\Services\DiscoveryService;
use App\Services\LikeService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * "My matches" and "Who liked me" are Premium sections; match notifications stay free; ages are entered
 * as a number and work in discovery next to older profiles that have a birth date.
 */
class PremiumSectionsTest extends MonetizationTestCase
{
    private User $ara;

    private User $anna;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ara = User::factory()->member(['gender' => 'man', 'display_name' => 'Ara'], ['interested_in' => 'women'])->create(['telegram_username' => 'ara_real']);
        $this->anna = User::factory()->member(['display_name' => 'Anna', 'bio' => 'Loves hiking in Dilijan.'], ['interested_in' => 'men'])
            ->create(['telegram_username' => 'anna_real']);
    }

    private function match(): DatingMatch
    {
        app(LikeService::class)->like($this->ara, $this->anna);
        app(LikeService::class)->like($this->anna, $this->ara);

        return DatingMatch::query()->sole();
    }

    private function matchNotificationTo(User $to): ?array
    {
        $call = collect($this->telegramCalls('sendPhoto'))->last(fn ($c) => $c[1]['chat_id'] == $to->telegram_id && str_contains($c[1]['caption'] ?? '', "It's a match"));

        return $call[1] ?? null;
    }

    // --- match notification (free) ---------------------------------------------------------------

    public function test_free_members_get_a_full_match_notification(): void
    {
        $this->match();

        $toAra = $this->matchNotificationTo($this->ara);
        $this->assertNotNull($toAra, 'match notification with a photo');
        $this->assertSame('file-'.$this->anna->id.'-0', $toAra['photo']);
        foreach (['Anna, 25', 'Yerevan', 'Loves hiking in Dilijan.', '@anna_real'] as $part) {
            $this->assertStringContainsString($part, $toAra['caption']);
        }
        $buttons = collect($toAra['reply_markup']['inline_keyboard'])->flatten(1)->all();
        // One link button (the Telegram profile) plus the free safety buttons: Block, Report, Unmatch.
        $this->assertCount(1, array_filter($buttons, fn ($b) => isset($b['url'])));
        $this->assertSame('https://t.me/anna_real', $buttons[0]['url']);
        $this->assertSame(['m:block', 'm:report', 'm:unmatch'], array_values(array_map(fn ($b) => substr($b['callback_data'], 0, strrpos($b['callback_data'], ':')), array_filter($buttons, fn ($b) => isset($b['callback_data'])))));
        $this->assertLessThanOrEqual(1024, mb_strlen(strip_tags($toAra['caption'])));
        $this->assertNotNull($this->matchNotificationTo($this->anna));
        $this->assertSame(0, Subscription::query()->count(), 'nobody is Premium');
    }

    public function test_match_notification_is_sent_once(): void
    {
        $this->match();
        // Repeated likes, duplicate updates and the sweeper never notify twice.
        app(LikeService::class)->like($this->ara, $this->anna);
        app(LikeService::class)->like($this->anna, $this->ara);
        $this->artisan('lovmi:maintain notifications')->assertSuccessful();

        $this->assertSame(2, Notification::query()->where('type', 'match_created')->count());
        $toAra = collect($this->telegramCalls('sendPhoto'))->filter(fn ($c) => $c[1]['chat_id'] == $this->ara->telegram_id && str_contains($c[1]['caption'] ?? '', "It's a match"));
        $this->assertCount(1, $toAra);
    }

    public function test_long_description_keeps_the_caption_within_telegram_limits(): void
    {
        $this->anna->profile->update(['bio' => str_repeat('Long text. ', 45)]);
        $this->anna->profile->update(['interests' => ['music', 'travel', 'sport', 'books', 'cinema', 'cooking']]);
        $this->match();

        $caption = $this->matchNotificationTo($this->ara)['caption'];
        $this->assertLessThanOrEqual(1024, mb_strlen(html_entity_decode(strip_tags($caption))));
        $this->assertStringContainsString('@anna_real', $caption);
    }

    public function test_no_contact_without_consent_and_nothing_after_a_block(): void
    {
        $this->anna->update(['contact_consent_at' => null]);
        app(LikeService::class)->like($this->ara, $this->anna);
        // Anna cannot like without consent (not discoverable): no match, no contact anywhere.
        app(LikeService::class)->like($this->anna, $this->ara);
        $this->assertSame(0, DatingMatch::query()->count());
        $this->assertStringNotContainsString('anna_real', json_encode($this->telegramCalls()));

        $this->anna->update(['contact_consent_at' => now()]);
        Like::query()->delete();
        app(LikeService::class)->like($this->ara, $this->anna);
        $match = (function () {
            app(LikeService::class)->like($this->anna, $this->ara);

            return DatingMatch::query()->sole();
        })();
        app(BlockService::class)->block($this->ara, $this->anna);
        $this->tap($this->ara, 'm:view:'.$match->public_id);
        $this->assertSame('ended', $match->fresh()->status);
    }

    // --- My matches -------------------------------------------------------------------------------------

    public function test_free_member_sees_a_premium_offer_with_price_instead_of_matches(): void
    {
        $this->openShop();
        $this->match();
        $this->sendText($this->ara, '/matches');

        $this->assertSent('Mutual matches: <b>1</b>', $this->ara);
        $this->assertSent('Premium: 100 Stars per 30 days', $this->ara);
        $buttons = json_encode(collect($this->telegramCalls('sendMessage'))->last()[1]['reply_markup']);
        $this->assertStringContainsString('pm:buy:premium_monthly', $buttons);
        $this->assertStringNotContainsString('m:view:', $buttons);
    }

    public function test_sections_stay_open_to_everyone_while_premium_is_not_on_sale(): void
    {
        // Payments off (the shipped default): no dead end, the sections work for free members.
        $match = $this->match();
        $this->sendText($this->ara, '/matches');
        $this->assertStringContainsString('m:view:'.$match->public_id, json_encode(collect($this->telegramCalls('sendMessage'))->last()[1]['reply_markup']));
        $this->assertNotSent('Premium: 100 Stars', $this->ara);
    }

    public function test_direct_callbacks_are_refused_for_free_members(): void
    {
        $this->openShop();
        $match = $this->match();
        $before = count($this->telegramCalls('sendPhoto'));

        $this->tap($this->ara, 'm:view:'.$match->public_id);
        $this->tap($this->ara, 'm:photos:'.$match->public_id);
        $this->tap($this->ara, 'm:list:0');

        $this->assertCount($before, $this->telegramCalls('sendPhoto'), 'no partner card');
        $this->assertCount(0, $this->telegramCalls('sendMediaGroup'));
        $this->assertSent('Mutual matches', $this->ara);
    }

    public function test_block_and_report_stay_free_on_an_old_card(): void
    {
        $match = $this->match();
        $this->tap($this->ara, 'm:block:'.$match->public_id);
        $this->tap($this->ara, 'm:block_yes:'.$match->public_id);

        $this->assertTrue(app(BlockService::class)->existsBetween($this->ara->id, $this->anna->id));
    }

    public function test_buying_premium_opens_existing_matches_and_expiry_hides_them_again(): void
    {
        $this->openShop();
        $match = $this->match();

        $this->pay($this->ara, $this->order($this->ara, 'premium_monthly'));
        $this->sendText($this->ara, '/matches');
        $list = json_encode(collect($this->telegramCalls('sendMessage'))->last()[1]['reply_markup']);
        $this->assertStringContainsString('m:view:'.$match->public_id, $list);
        $this->tap($this->ara, 'm:view:'.$match->public_id);
        $this->assertStringContainsString('Anna', collect($this->telegramCalls('sendPhoto'))->last()[1]['caption']);

        // Expiry (renewal off, period over): the list is closed again, nothing is deleted.
        Subscription::query()->update(['auto_renew' => false, 'status' => 'cancelled', 'current_period_end' => now()->subMinute()]);
        $this->sendText($this->ara, '/matches');
        $this->assertSent('Mutual matches: <b>1</b>', $this->ara);
        $this->assertSame('active', $match->fresh()->status);
    }

    // --- Who liked me -------------------------------------------------------------------------------------

    public function test_who_liked_me_is_premium_only_with_offer_and_backend_checks(): void
    {
        $this->openShop();
        app(LikeService::class)->like($this->anna, $this->ara);

        $this->sendText($this->ara, '/likes');
        $this->assertSent('People waiting for your answer: <b>1</b>', $this->ara);
        $this->assertSent('Premium: 100 Stars per 30 days', $this->ara);
        $this->assertCount(0, collect($this->telegramCalls('sendPhoto'))->filter(fn ($c) => $c[1]['chat_id'] == $this->ara->telegram_id));

        // Forged buttons do nothing: no like back, no photos.
        $this->tap($this->ara, 'l:like:'.$this->anna->public_id);
        $this->tap($this->ara, 'l:photos:'.$this->anna->public_id);
        $this->assertSame(0, DatingMatch::query()->count());
        $this->assertCount(0, $this->telegramCalls('sendMediaGroup'));

        // Premium opens the existing incoming like at once.
        $this->premium($this->ara);
        $this->sendText($this->ara, '/likes');
        $this->assertStringContainsString('Anna', collect($this->telegramCalls('sendPhoto'))->last()[1]['caption']);
        $this->assertSame(1, app(DiscoveryService::class)->receivedLikes($this->ara)->count());
    }

    // --- age ------------------------------------------------------------------------------------------------

    public function test_discovery_filters_by_entered_age_and_by_older_birth_dates(): void
    {
        $viewer = User::factory()->member(['gender' => 'man', 'age_years' => 30], ['interested_in' => 'women', 'min_age' => 26, 'max_age' => 32])->create();
        $inRange = User::factory()->member(['display_name' => 'InRange', 'age_years' => 28], ['interested_in' => 'men'])->create();
        User::factory()->member(['display_name' => 'TooYoung', 'age_years' => 24], ['interested_in' => 'men'])->create();
        User::factory()->member(['display_name' => 'TooOld', 'age_years' => 40], ['interested_in' => 'men'])->create();
        $legacy = User::factory()->member(['display_name' => 'Legacy', 'age_years' => null, 'age_set_on' => null, 'birth_date' => now()->subYears(31)->subDays(3)->toDateString()], ['interested_in' => 'men'])->create();
        // A candidate whose own age range excludes the viewer (reciprocal filter).
        User::factory()->member(['display_name' => 'Picky', 'age_years' => 29], ['interested_in' => 'men', 'min_age' => 18, 'max_age' => 25])->create();

        $seen = [];
        $discovery = app(DiscoveryService::class);
        while ($card = $discovery->next($viewer->fresh(['profile', 'preferences']))) {
            $seen[] = $card['profile']->display_name ?? $card->display_name ?? null;
            $discovery->skip($viewer, User::query()->whereHas('profile', fn ($q) => $q->where('display_name', end($seen)))->first());
        }
        sort($seen);
        $this->assertSame(['InRange', 'Legacy'], $seen);
        $this->assertSame(31, $legacy->profile->age());
        $this->assertSame(28, $inRange->profile->age());
    }

    public function test_entered_age_grows_with_time(): void
    {
        $member = User::factory()->member(['age_years' => 25, 'age_set_on' => now()->subYears(2)->subDay()->toDateString()])->create();
        $this->assertSame(27, $member->profile->age());
    }

    // --- review pass 1 fixes -------------------------------------------------------------------------------

    public function test_muted_match_notifications_are_still_delivered_silently(): void
    {
        $this->openShop();
        $this->ara->notificationPreferences()->updateOrCreate([], ['matches' => false]);
        $this->match();

        $toAra = $this->matchNotificationTo($this->ara);
        $this->assertNotNull($toAra, 'free members must still learn about the match');
        $this->assertTrue($toAra['disable_notification']);
    }

    public function test_no_offer_when_there_is_nothing_to_unlock(): void
    {
        $this->openShop();
        $this->sendText($this->ara, '/matches');
        $this->sendText($this->ara, '/likes');

        $this->assertNotSent('Premium: 100 Stars', $this->ara);
        $this->assertStringNotContainsString('pm:buy', json_encode($this->telegramCalls('sendMessage')));
    }

    public function test_free_contact_card_and_safety_buttons_for_a_match(): void
    {
        $this->openShop();
        $match = $this->match();
        $this->tap($this->ara, 'm:contact:'.$match->public_id);

        $card = collect($this->telegramCalls('sendMessage'))->last()[1];
        $this->assertStringContainsString('@anna_real', $card['text']);
        $this->assertStringContainsString('m:block:'.$match->public_id, json_encode($card['reply_markup']));

        $this->tap($this->ara, 'm:unmatch:'.$match->public_id);
        $this->tap($this->ara, 'm:unmatch_yes:'.$match->public_id);
        $this->assertSame('ended', $match->fresh()->status);
    }

    public function test_under_18_declared_while_editing_closes_the_account_cleanly(): void
    {
        $this->openShop();
        $match = $this->match();
        $this->pay($this->ara, $this->order($this->ara, 'premium_monthly'));

        $this->tap($this->ara, 'p:e:age');
        $this->sendText($this->ara, '16');
        // Warned before confirming: the account will be closed.
        $this->assertSent('your account will be closed', $this->ara->telegram_id);
        $this->assertStringContainsString('close my account', json_encode(collect($this->telegramCalls('sendMessage'))->last()[1]['reply_markup']));
        $this->tap($this->ara, 'reg:agek:yes');

        $ara = $this->ara->fresh();
        $this->assertSame(UserStatus::Deleted, $ara->status);
        $this->assertNotNull($ara->underage_locked_at);
        $this->assertSame('ended', $match->fresh()->status);
        $this->assertFalse(Subscription::query()->sole()->auto_renew, 'Premium renewal stopped');
        $this->assertSent('account has been closed', $this->ara->telegram_id);
        $closing = collect($this->telegramCalls('sendMessage'))->last()[1];
        $this->assertTrue($closing['reply_markup']['remove_keyboard'] ?? false, 'menu keyboard removed');
        $this->assertSame(365, (int) round(now()->diffInDays(AccountDeletionRequest::query()->sole()->purge_after)), 'under-18 retention');
    }

    public function test_age_range_can_end_at_100(): void
    {
        $this->tap($this->ara, 's:age');
        $this->sendText($this->ara, '30-100');

        $this->assertSame([30, 100], [$this->ara->preferences->fresh()->min_age, $this->ara->preferences->fresh()->max_age]);
    }

    public function test_a_missing_matches_switch_never_locks_the_list(): void
    {
        $this->openShop();
        DB::table('feature_flags')->where('key', 'my_matches')->delete();
        app(Features::class)->flush();

        $this->assertSame('everyone', app(Features::class)->mode('my_matches'));
        $match = $this->match();
        $this->sendText($this->ara, '/matches');
        $this->assertStringContainsString('m:view:'.$match->public_id, json_encode(collect($this->telegramCalls('sendMessage'))->last()[1]['reply_markup']));
    }

    public function test_export_contains_the_entered_age(): void
    {
        $export = app(DataExportService::class)->export($this->ara->fresh());
        $this->assertSame(25, $export['profile']['age_entered']);
        $this->assertSame(now()->toDateString(), $export['profile']['age_entered_on']);
    }

    public function test_check_contact_again_survives_a_refused_profile_link(): void
    {
        $this->anna->update(['telegram_username' => null, 'contact_method' => 'link', 'contact_checked_at' => now()]);
        $match = $this->match();
        $this->fakeBotApi(['telegram.test/*/sendMessage' => Http::sequence()
            ->push(['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: BUTTON_USER_PRIVACY_RESTRICTED'], 400)
            ->push(['ok' => true, 'result' => ['message_id' => 7]])]);

        $this->tap($this->ara, 'm:contact:'.$match->public_id);

        $calls = $this->telegramCalls('sendMessage');
        $this->assertCount(2, $calls);
        $this->assertStringNotContainsString('tg://user', json_encode($calls[1][1]));
        $this->assertStringContainsString('m:block:'.$match->public_id, json_encode($calls[1][1]));
    }

    public function test_comparison_matches_effective_access_while_premium_is_not_on_sale(): void
    {
        $this->tap($this->ara, 'pm:cmp');
        $text = collect($this->telegramCalls('sendMessage'))->last()[1]['text'];
        $this->assertStringContainsString('Who liked you: free for everyone', $text);
        $this->assertStringNotContainsString('Your full list of matches', $text);

        $this->openShop();
        $this->tap($this->ara, 'pm:cmp');
        $text = collect($this->telegramCalls('sendMessage'))->last()[1]['text'];
        $this->assertStringContainsString('Your full list of matches', $text);
    }

    public function test_old_liker_card_shows_no_offer_when_no_like_is_waiting(): void
    {
        $this->openShop();
        // The liker's card is stale: the like is gone (e.g. the liker deleted their account).
        $this->tap($this->ara, 'l:like:'.$this->anna->public_id);

        $this->assertNotSent('Premium: 100 Stars', $this->ara);
        $this->assertStringNotContainsString('pm:buy', json_encode($this->telegramCalls('sendMessage')));
    }
}
