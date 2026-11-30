<?php

namespace Tests\Feature\Bot;

use App\Models\AdCampaign;
use App\Models\AdImpression;
use App\Models\Boost;
use App\Models\DailyLikeUsage;
use App\Models\Like;
use App\Models\ProfileSkip;
use App\Models\User;
use App\Monetization\AdService;
use App\Monetization\Balances;
use App\Monetization\BoostService;
use App\Monetization\Features;
use App\Monetization\Membership;
use App\Monetization\UndoService;
use App\Services\BlockService;
use App\Services\DailyLikeAllowance;
use App\Services\DiscoveryService;
use App\Services\LikeResult;
use App\Services\LikeService;
use App\Services\Settings;
use App\Telegram\ProfileCard;

class PremiumFeaturesTest extends MonetizationTestCase
{
    private User $viewer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->viewer = User::factory()->member(['gender' => 'man'], ['interested_in' => 'women'])->create();
    }

    private function women(int $n): array
    {
        return User::factory()->count($n)->member([], ['interested_in' => 'men'])->create()->all();
    }

    private function like(User $target, ?User $liker = null): LikeResult
    {
        return app(LikeService::class)->like($liker ?? $this->viewer, $target);
    }

    // --- likes: free, premium, extra ----------------------------------------------------------------

    public function test_free_members_keep_exactly_twenty(): void
    {
        $targets = $this->women(21);
        foreach (array_slice($targets, 0, 20) as $t) {
            $this->assertSame('free', $this->like($t)->source);
        }
        $this->assertSame(LikeResult::LIMIT_REACHED, $this->like($targets[20])->status);
    }

    public function test_premium_likes_are_unlimited_and_counted_separately(): void
    {
        $this->premium($this->viewer);
        $targets = $this->women(25);
        foreach ($targets as $t) {
            $result = $this->like($t);
            $this->assertTrue($result->created());
            $this->assertTrue($result->unlimited);
        }
        $row = app(DailyLikeAllowance::class)->todayRow($this->viewer);
        $this->assertSame(0, $row->used, 'the free counter is untouched');
        $this->assertSame(25, $row->premium_used);
    }

    public function test_premium_has_an_anti_spam_ceiling(): void
    {
        $this->premium($this->viewer);
        app(Settings::class)->set('premium.daily_like_safety_cap', 50);
        $targets = $this->women(51);
        foreach (array_slice($targets, 0, 50) as $t) {
            $this->like($t);
        }
        $this->assertSame(LikeResult::SAFETY_LIMIT, $this->like($targets[50])->status);
    }

    public function test_expiry_immediately_restores_the_free_allowance(): void
    {
        $this->premium($this->viewer, 1);
        $targets = $this->women(25);
        foreach (array_slice($targets, 0, 3) as $t) {
            $this->like($t);
        }
        $this->travel(25)->hours();
        $this->assertFalse(app(Membership::class)->isPremium($this->viewer));
        $result = $this->like($targets[3]);
        $this->assertSame('free', $result->source);
        $this->assertFalse($result->unlimited);
    }

    public function test_extra_likes_are_used_only_after_the_free_twenty(): void
    {
        app(Balances::class)->credit($this->viewer->identity_hash, 'extra_likes', 2, 'grant');
        $targets = $this->women(23);
        foreach (array_slice($targets, 0, 20) as $t) {
            $this->assertSame('free', $this->like($t)->source);
        }
        $this->assertSame(2, app(Balances::class)->get($this->viewer->identity_hash, 'extra_likes'));
        $this->assertSame('extra', $this->like($targets[20])->source);
        $this->assertSame('extra', $this->like($targets[21])->source);
        $this->assertSame(LikeResult::LIMIT_REACHED, $this->like($targets[22])->status);
        $this->assertSame(0, app(Balances::class)->get($this->viewer->identity_hash, 'extra_likes'));
    }

    public function test_duplicate_like_never_spends_extra_likes(): void
    {
        app(Balances::class)->credit($this->viewer->identity_hash, 'extra_likes', 5, 'grant');
        $targets = $this->women(21);
        foreach (array_slice($targets, 0, 20) as $t) {
            $this->like($t);
        }
        $this->like($targets[20]);
        $this->assertSame(LikeResult::DUPLICATE, $this->like($targets[20])->status);
        $this->assertSame(4, app(Balances::class)->get($this->viewer->identity_hash, 'extra_likes'));
    }

    // --- super likes ----------------------------------------------------------------------------------

    public function test_premium_gets_three_super_likes_a_day_then_purchased_ones(): void
    {
        $this->premium($this->viewer);
        $targets = $this->women(5);
        foreach (array_slice($targets, 0, 3) as $t) {
            $this->assertSame('super', app(LikeService::class)->superLike($this->viewer, $t)->source);
        }
        $this->assertSame(LikeResult::NO_SUPER_LIKES, app(LikeService::class)->superLike($this->viewer, $targets[3])->status);

        app(Balances::class)->credit($this->viewer->identity_hash, 'super_likes', 1, 'grant');
        $this->assertTrue(app(LikeService::class)->superLike($this->viewer, $targets[3])->created());
        $this->assertSame(0, app(Balances::class)->get($this->viewer->identity_hash, 'super_likes'));
    }

    public function test_free_member_needs_a_purchased_super_like(): void
    {
        [$anna] = $this->women(1);
        $this->assertSame(LikeResult::NO_SUPER_LIKES, app(LikeService::class)->superLike($this->viewer, $anna)->status);

        app(Balances::class)->credit($this->viewer->identity_hash, 'super_likes', 1, 'grant');
        $this->assertTrue(app(LikeService::class)->superLike($this->viewer, $anna)->created());
        $this->assertTrue(Like::query()->first()->is_super);
        $this->assertSame(0, app(DailyLikeAllowance::class)->used($this->viewer), 'does not use the normal allowance');
        $this->assertSent('Someone sent you a Super Like', $anna);
        $this->assertNotSent((string) $this->viewer->profile->display_name, $anna);
    }

    public function test_super_likes_are_listed_first_and_cannot_duplicate(): void
    {
        [$anna] = $this->women(1);
        $ordinary = User::factory()->member(['gender' => 'man'], ['interested_in' => 'women'])->create();
        $this->like($anna, $ordinary);
        app(Balances::class)->credit($this->viewer->identity_hash, 'super_likes', 2, 'grant');
        app(LikeService::class)->superLike($this->viewer, $anna);

        $this->assertSame($this->viewer->id, app(DiscoveryService::class)->receivedLikes($anna)->first()->liker_id);
        $this->assertSame(LikeResult::DUPLICATE, app(LikeService::class)->superLike($this->viewer, $anna)->status);
        $this->assertSame(1, app(Balances::class)->get($this->viewer->identity_hash, 'super_likes'));
    }

    public function test_super_like_respects_blocks_and_the_disabled_switch_keeps_purchased_ones(): void
    {
        [$anna, $nare] = $this->women(2);
        app(Balances::class)->credit($this->viewer->identity_hash, 'super_likes', 2, 'grant');
        app(BlockService::class)->block($anna, $this->viewer);
        $this->assertSame(LikeResult::UNAVAILABLE, app(LikeService::class)->superLike($this->viewer, $anna)->status);

        $this->assertSame(2, app(Balances::class)->get($this->viewer->identity_hash, 'super_likes'));

        // Disabled: nothing is included or sold any more, but Super Likes already bought stay usable
        // (purchase terms §4); with none left, a Super Like is refused.
        app(Features::class)->set('super_like', 'disabled', null);
        $this->assertTrue(app(LikeService::class)->superLike($this->viewer, $nare)->created());
        $this->assertSame(1, app(Balances::class)->get($this->viewer->identity_hash, 'super_likes'));
        app(Balances::class)->debit($this->viewer->identity_hash, 'super_likes', 1, 'super_like');
        [$lilit] = $this->women(1);
        $this->assertSame(LikeResult::NO_SUPER_LIKES, app(LikeService::class)->superLike($this->viewer, $lilit)->status);
    }

    // --- undo -----------------------------------------------------------------------------------------

    public function test_undo_is_premium_only_and_brings_back_the_last_skip(): void
    {
        [$anna] = $this->women(1);
        $this->sendText($this->viewer, '/search');
        $this->tap($this->viewer, 'd:skip:'.$anna->public_id);
        $this->tap($this->viewer, 'd:undo');
        $this->assertSent('Undo the last skip with Premium', $this->viewer);
        $this->assertSame(1, ProfileSkip::query()->count());

        $this->premium($this->viewer);
        $this->tap($this->viewer, 'd:undo');
        $this->assertSame(0, ProfileSkip::query()->count());
        $this->assertSame($anna->public_id, $this->viewer->conversationState()->first()->data['candidate']);

        // Only once.
        $this->tap($this->viewer, 'd:undo');
        $this->assertSame(0, ProfileSkip::query()->count());
    }

    public function test_undo_handles_unavailable_profiles_and_limits(): void
    {
        $this->premium($this->viewer);
        app(Settings::class)->set('undo.daily_limit', 1);
        [$anna, $nare] = $this->women(2);

        app(DiscoveryService::class)->skip($this->viewer, $anna, undoable: true);
        $anna->update(['status' => 'banned']);
        [$status] = app(UndoService::class)->undo($this->viewer->fresh());
        $this->assertSame('unavailable', $status);

        app(DiscoveryService::class)->skip($this->viewer, $nare, undoable: true);
        $this->assertSame('ok', app(UndoService::class)->undo($this->viewer->fresh())[0], 'an unavailable target did not use the daily undo');
        app(DiscoveryService::class)->skip($this->viewer, $nare, undoable: true);
        $this->assertSame('limit', app(UndoService::class)->undo($this->viewer->fresh())[0]);
    }

    public function test_undo_window_expires(): void
    {
        $this->premium($this->viewer);
        [$anna] = $this->women(1);
        app(DiscoveryService::class)->skip($this->viewer, $anna, undoable: true);
        $this->travel(2)->hours();
        $this->assertSame('nothing', app(UndoService::class)->undo($this->viewer->fresh())[0]);
    }

    // --- boost and priority ---------------------------------------------------------------------------

    public function test_boost_raises_ranking_and_expires(): void
    {
        config(['lovmi.discovery.weights.jitter' => 0]);
        $plain = User::factory()->member(['impressions_count' => 0], ['interested_in' => 'men'])->create();
        $boosted = User::factory()->member(['impressions_count' => 0, 'latitude' => 40.30, 'longitude' => 44.70], ['interested_in' => 'men'])->create();
        $this->assertSame($plain->id, app(DiscoveryService::class)->next($this->viewer->fresh(['profile', 'preferences']))['profile']->user_id);

        app(BoostService::class)->activate($boosted, 30, 'admin');
        $next = app(DiscoveryService::class)->next($this->viewer->fresh(['profile', 'preferences']));
        $this->assertSame($boosted->id, $next['profile']->user_id);
        app(DiscoveryService::class)->recordImpression($next['profile']);
        $this->assertSame(1, Boost::query()->first()->impressions);

        $this->travel(31)->minutes();
        $this->assertSame($plain->id, app(DiscoveryService::class)->next($this->viewer->fresh(['profile', 'preferences']))['profile']->user_id);
    }

    public function test_premium_priority_is_bounded(): void
    {
        config(['lovmi.discovery.weights.jitter' => 0]);
        $premium = User::factory()->member(['latitude' => 40.30, 'longitude' => 44.70], ['interested_in' => 'men'])->create();
        $this->premium($premium);
        $plain = User::factory()->member([], ['interested_in' => 'men'])->create();
        // Premium bonus wins over a small distance difference …
        $this->assertSame($premium->id, app(DiscoveryService::class)->next($this->viewer->fresh(['profile', 'preferences']))['profile']->user_id);
        // … but not over heavy over-exposure: free profiles keep a fair share.
        $premium->profile->update(['impressions_count' => 5000]);
        $this->assertSame($plain->id, app(DiscoveryService::class)->next($this->viewer->fresh(['profile', 'preferences']))['profile']->user_id);
    }

    public function test_boost_credit_from_premium_can_be_used_once(): void
    {
        app(Balances::class)->credit($this->viewer->identity_hash, 'boost_credits', 1, 'premium_monthly');
        $this->tap($this->viewer, 'pm:useboost');
        $this->assertNotNull(app(BoostService::class)->active($this->viewer));
        $this->tap($this->viewer, 'pm:useboost');
        $this->assertSent('You have no boost credits', $this->viewer);
        $this->assertSame(1, Boost::query()->count());
    }

    // --- advanced filters -----------------------------------------------------------------------------

    public function test_premium_filters_apply_only_to_premium_members(): void
    {
        $serious = User::factory()->member(['intention' => 'serious'], ['interested_in' => 'men'])->create();
        $casual = User::factory()->member(['intention' => 'casual'], ['interested_in' => 'men'])->create();
        $this->viewer->preferences->update(['filter_intentions' => ['serious']]);
        $reach = function () {
            $ids = [];
            while (($n = app(DiscoveryService::class)->next($this->viewer->fresh(['profile', 'preferences']))) && count($ids) < 10) {
                $ids[] = $n['profile']->user_id;
                app(DiscoveryService::class)->skip($this->viewer, $n['profile']->user);
            }
            ProfileSkip::query()->delete();

            return $ids;
        };

        $this->assertEqualsCanonicalizing([$serious->id, $casual->id], $reach(), 'premium filter ignored for a free member');
        $this->premium($this->viewer);
        $this->assertSame([$serious->id], $reach());
    }

    public function test_free_filter_and_attribute_filters(): void
    {
        $withBio = User::factory()->member(['bio' => 'Hello there', 'languages' => ['hy', 'en'], 'interests' => ['music'], 'height_cm' => 170], ['interested_in' => 'men'])->create();
        $noBio = User::factory()->member(['bio' => null, 'languages' => ['ru'], 'interests' => ['sport'], 'height_cm' => 190], ['interested_in' => 'men'])->create();
        $first = fn () => app(DiscoveryService::class)->next($this->viewer->fresh(['profile', 'preferences']))['profile']->user_id ?? null;

        $this->viewer->preferences->update(['filter_has_bio' => true]);
        $this->assertSame($withBio->id, $first(), 'has-bio filter is free by default');

        $this->premium($this->viewer);
        $this->viewer->preferences->update(['filter_has_bio' => false, 'filter_languages' => ['ru']]);
        $this->assertSame($noBio->id, $first());
        $this->viewer->preferences->update(['filter_languages' => [], 'filter_interests' => ['music']]);
        $this->assertSame($withBio->id, $first());
        $this->viewer->preferences->update(['filter_interests' => [], 'filter_min_height' => 180, 'filter_max_height' => 195]);
        $this->assertSame($noBio->id, $first());
    }

    public function test_filter_screen_marks_premium_filters_and_refuses_them_for_free_members(): void
    {
        $this->tap($this->viewer, 's:f');
        $this->tap($this->viewer, 's:f:intent:serious');
        $this->assertSame([], $this->viewer->preferences->fresh()->filter_intentions ?? []);

        $this->premium($this->viewer);
        $this->tap($this->viewer, 's:f:intent:serious');
        $this->assertSame(['serious'], $this->viewer->preferences->fresh()->filter_intentions);
        $this->tap($this->viewer, 's:f:intent:<script>');
        $this->assertSame(['serious'], $this->viewer->preferences->fresh()->filter_intentions);
    }

    public function test_profile_details_are_validated(): void
    {
        $this->tap($this->viewer, 'p:in:serious');
        $this->tap($this->viewer, 'p:lg:hy');
        $this->tap($this->viewer, 'p:lg:xx');
        $this->tap($this->viewer, 'p:hgt');
        $this->sendText($this->viewer, '400');
        $this->sendText($this->viewer, '178');

        $profile = $this->viewer->profile->fresh();
        $this->assertSame('serious', $profile->intention);
        $this->assertSame(['hy'], $profile->languages);
        $this->assertSame(178, $profile->height_cm);
        $this->assertStringContainsString('🎯', app(ProfileCard::class)->caption($profile->load('photos'), 'en'));
    }

    // --- who liked me --------------------------------------------------------------------------------

    public function test_who_liked_me_premium_only_mode(): void
    {
        $this->openShop(); // the paywall applies once Premium is on sale
        [$anna] = $this->women(1);
        $this->like($this->viewer, $anna);
        app(Features::class)->set('who_liked_me', 'premium', null);

        $this->sendText($this->viewer, '/likes');
        $this->assertSent('People waiting for your answer: <b>1</b>', $this->viewer);
        $this->assertCount(0, $this->telegramCalls('sendPhoto'));
        $this->tap($this->viewer, 'l:like:'.$anna->public_id);
        $this->tap($this->viewer, 'l:photos:'.$anna->public_id);
        $this->assertSame(1, Like::query()->count());

        $this->premium($this->viewer);
        $this->sendText($this->viewer, '/likes');
        $this->assertCount(1, $this->telegramCalls('sendPhoto'));
    }

    public function test_who_liked_me_disabled_and_premium_by_default(): void
    {
        $this->openShop(); // the paywall applies once Premium is on sale
        [$anna] = $this->women(1);
        $this->like($this->viewer, $anna);

        $this->sendText($this->viewer, '/likes');
        $this->assertCount(0, $this->telegramCalls('sendPhoto'), 'Premium-only by default');
        $this->assertSent('Who liked you', $this->viewer);

        app(Features::class)->set('who_liked_me', 'disabled', null);
        $this->sendText($this->viewer, '/likes');
        $this->assertSent('not available right now', $this->viewer);
    }

    // --- ads -------------------------------------------------------------------------------------------

    private function campaign(array $overrides = []): AdCampaign
    {
        return AdCampaign::query()->create($overrides + [
            'name' => 'Test campaign', 'status' => 'approved', 'kind' => 'text', 'text' => 'Synthetic test advertisement',
            'url' => 'https://example.test/offer', 'button_label' => 'Visit', 'max_per_user_per_day' => 5,
        ]);
    }

    private function browse(int $cards): void
    {
        User::factory()->count($cards)->member([], ['interested_in' => 'men'])->create();
        $this->sendText($this->viewer, '/search');
        for ($i = 1; $i < $cards; $i++) {
            $id = $this->viewer->conversationState()->first()->data['candidate'];
            $this->tap($this->viewer, 'd:skip:'.$id);
        }
    }

    public function test_sponsored_card_after_every_n_profiles_and_never_for_premium(): void
    {
        app(Settings::class)->set('ads.interval', 3);
        $this->campaign();
        $this->browse(6);

        $this->assertCount(2, array_filter($this->sentTexts($this->viewer), fn ($t) => str_contains($t, 'Sponsored')));
        $this->assertSame(2, AdImpression::query()->count());

        AdImpression::query()->delete();
        DailyLikeUsage::query()->delete();
        $this->premium($this->viewer);
        ProfileSkip::query()->delete();
        $this->sendText($this->viewer, '/search');
        for ($i = 1; $i < 6; $i++) {
            $this->tap($this->viewer, 'd:skip:'.$this->viewer->conversationState()->first()->data['candidate']);
        }
        $this->assertSame(0, AdImpression::query()->count());
    }

    public function test_image_ad_caption_stays_within_telegram_limit(): void
    {
        app(Settings::class)->set('ads.interval', 3);
        $this->campaign(['kind' => 'image', 'image_file_id' => 'AgACAgIAAxkBAAIad', 'advertiser' => str_repeat('A', 120), 'text' => str_repeat('t', 900)]);
        $this->browse(3);

        $ad = collect($this->telegramCalls('sendPhoto'))->first(fn ($c) => str_contains($c[1]['caption'] ?? '', 'Sponsored'));
        $this->assertNotNull($ad);
        $this->assertLessThanOrEqual(1024, mb_strlen(strip_tags($ad[1]['caption'])));
    }

    public function test_ads_respect_status_targeting_and_caps(): void
    {
        $this->campaign(['status' => 'pending']);
        $this->campaign(['country_code' => 'GE']);
        $this->campaign(['ends_at' => now()->subDay()]);
        $capped = $this->campaign(['max_impressions' => 1]);
        $service = app(AdService::class);

        $first = $service->serve($this->viewer);
        $this->assertSame($capped->id, $first['campaign']->id);
        $this->assertNull($service->serve($this->viewer), 'impression limit reached; others not eligible');

        app(Features::class)->set('ads', 'disabled', null);
        app(Settings::class)->set('ads.interval', 3);
        $this->campaign();
        for ($i = 0; $i < 6; $i++) {
            $service->afterProfileView($this->viewer);
        }
        $this->assertSame(1, AdImpression::query()->count());
    }

    public function test_ad_frequency_cap_and_click_tracking(): void
    {
        $campaign = $this->campaign(['max_per_user_per_day' => 1]);
        $service = app(AdService::class);
        $shown = $service->serve($this->viewer);
        $this->assertNull($service->serve($this->viewer));

        $this->tap($this->viewer, 'ad:c:'.$shown['impression']->public_id);
        $this->tap($this->viewer, 'ad:c:'.$shown['impression']->public_id);
        $this->assertSame(1, $campaign->fresh()->clicks_count);

        $stranger = User::factory()->member()->create();
        $this->tap($stranger, 'ad:c:'.$shown['impression']->public_id);
        $this->assertSame(1, $campaign->fresh()->clicks_count);
    }
}
