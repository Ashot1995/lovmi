<?php

namespace Tests\Feature\Bot;

use App\Enums\UserStatus;
use App\Models\Block;
use App\Models\Like;
use App\Models\Profile;
use App\Models\ProfilePhoto;
use App\Models\ProfileSkip;
use App\Models\User;
use App\Services\DiscoveryService;
use App\Services\LikeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DiscoveryTest extends TestCase
{
    use RefreshDatabase;

    private User $viewer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeTelegram();
        // A 28-year-old man in Yerevan looking for women aged 22-32 within 50 km.
        $this->viewer = User::factory()->member(
            ['gender' => 'man', 'birth_date' => now()->subYears(28)->subDay()->toDateString()],
            ['interested_in' => 'women', 'min_age' => 22, 'max_age' => 32, 'max_distance_km' => 50],
        )->create();
    }

    private function woman(array $profile = [], array $prefs = [], array $user = []): User
    {
        return User::factory()->member($profile + ['gender' => 'woman'], $prefs + ['interested_in' => 'men'])->create($user);
    }

    private function next(?User $viewer = null): ?User
    {
        $viewer = ($viewer ?? $this->viewer)->fresh(['profile', 'preferences']);

        return app(DiscoveryService::class)->next($viewer)['profile']->user ?? null;
    }

    /** All candidates the viewer can reach by skipping through the queue. */
    private function reachable(): array
    {
        $ids = [];
        while (($candidate = $this->next()) !== null && count($ids) < 50) {
            $ids[] = $candidate->id;
            app(DiscoveryService::class)->skip($this->viewer, $candidate);
        }

        return $ids;
    }

    public function test_compatible_candidate_is_shown_with_card_and_buttons(): void
    {
        $anna = $this->woman(['display_name' => 'Anna', 'bio' => 'I enjoy travelling.'], [], []);
        ProfilePhoto::query()->create(['profile_id' => $anna->profile->id, 'telegram_file_id' => 'f2', 'telegram_file_unique_id' => 'u2', 'position' => 1]);
        $anna->profile->update(['photos_count' => 2]);

        $this->sendText($this->viewer, '/search');

        // The browsing keyboard: one persistent row of four buttons.
        $keyboard = $this->telegramCalls('sendMessage')[0][1]['reply_markup'];
        $this->assertSame(['❤️', '💌', '👎', '💤'], array_column($keyboard['keyboard'][0], 'text'));
        $this->assertTrue($keyboard['is_persistent']);

        // Two photos: a native album with the profile text as its caption, under the photos in the same bubble.
        $album = $this->telegramCalls('sendMediaGroup')[0][1];
        $this->assertCount(2, $album['media']);
        $this->assertTrue($album['protect_content']);
        $caption = $album['media'][0]['caption'];
        $this->assertStringContainsString('<b>Anna, 25</b>', $caption);
        $this->assertStringContainsString('Yerevan', $caption);
        $this->assertStringContainsString('I enjoy travelling.', $caption);
        $this->assertStringNotContainsString('Likes remaining', $caption);
        // An album cannot carry buttons: the like counter and the extra buttons follow in one short line.
        $call = $this->telegramCalls('sendMessage')[1][1];
        $this->assertSame('❤️ Likes remaining today: 20/20', $call['text']);
        $this->assertTrue($call['protect_content']);

        $data = collect($call['reply_markup']['inline_keyboard'])->flatten(1)->pluck('callback_data')->all();
        $id = $anna->public_id;
        // Super Like is offered (it explains how to get one when none is available); Undo appears only after a skip.
        $this->assertSame(["d:super:{$id}", "d:report:{$id}"], $data);
    }

    public function test_card_never_exposes_private_data(): void
    {
        $anna = $this->woman(['display_name' => 'Anna', 'latitude' => 40.21, 'longitude' => 44.53]);
        $this->sendText($this->viewer, '/search');

        $payload = json_encode($this->telegramCalls('sendPhoto')[0][1]);
        foreach ([(string) $anna->telegram_id, $anna->telegram_username, '40.21', '44.53', $anna->identity_hash, '"'.$anna->id.'"'] as $secret) {
            $this->assertStringNotContainsString($secret, $payload);
        }
        // No verification badge without a real verification.
        $this->assertStringNotContainsString('✅', $payload);
    }

    public function test_incompatible_candidates_are_never_recommended(): void
    {
        $ok = $this->woman();
        $excluded = [
            'own gender' => User::factory()->member(['gender' => 'man'], ['interested_in' => 'men'])->create(),
            'not interested in men' => $this->woman([], ['interested_in' => 'women']),
            'too young for viewer' => $this->woman(['birth_date' => now()->subYears(20)->toDateString()]),
            'too old for viewer' => $this->woman(['birth_date' => now()->subYears(40)->toDateString()]),
            'viewer too old for her' => $this->woman([], ['min_age' => 18, 'max_age' => 26]),
            'hidden' => $this->woman([], [], ['status' => UserStatus::Hidden]),
            'suspended' => $this->woman([], [], ['status' => UserStatus::Suspended]),
            'banned' => $this->woman([], [], ['status' => UserStatus::Banned]),
            'deleted' => $this->woman([], [], ['status' => UserStatus::Deleted]),
            'still registering' => $this->woman([], [], ['status' => UserStatus::Registering]),
            'incomplete' => $this->woman(['is_complete' => false]),
            'rejected by moderator' => $this->woman(['moderation_status' => 'rejected']),
            'held after reports' => $this->woman(['moderation_status' => 'held']),
            'other country' => $this->woman(['country_code' => 'GE', 'city_id' => null, 'city_key' => 'GE:tbilisi', 'latitude' => 41.72, 'longitude' => 44.79]),
            'too far' => $this->woman(['latitude' => 40.79, 'longitude' => 43.85]), // Gyumri, ~85 km
            'her radius too small' => $this->woman(['latitude' => 40.27, 'longitude' => 44.63], ['max_distance_km' => 5]),
        ];
        $blockedByMe = $this->woman();
        Block::query()->create(['blocker_id' => $this->viewer->id, 'blocked_id' => $blockedByMe->id, 'created_at' => now()]);
        $blockedMe = $this->woman();
        Block::query()->create(['blocker_id' => $blockedMe->id, 'blocked_id' => $this->viewer->id, 'created_at' => now()]);
        $liked = $this->woman();
        app(LikeService::class)->like($this->viewer, $liked);

        $reachable = $this->reachable();

        $this->assertSame([$ok->id], $reachable);
        foreach ($excluded as $why => $user) {
            $this->assertNotContains($user->id, $reachable, $why);
        }
        $this->assertNotContains($this->viewer->id, $reachable);
    }

    public function test_matched_profiles_are_not_recommended_again(): void
    {
        $anna = $this->woman();
        app(LikeService::class)->like($anna, $this->viewer);
        app(LikeService::class)->like($this->viewer, $anna);

        $this->assertNull($this->next());
        $this->assertNull($this->next($anna));
    }

    public function test_location_filter_uses_same_city_when_coordinates_are_missing(): void
    {
        $sameCity = $this->woman(['latitude' => null, 'longitude' => null]);
        $otherCity = $this->woman(['latitude' => null, 'longitude' => null, 'city_id' => null, 'city_name' => 'Meghri', 'city_key' => 'AM:meghri']);

        $this->assertSame([$sameCity->id], $this->reachable());

        // With "whole country" on both sides the other city becomes reachable.
        ProfileSkip::query()->delete();
        $this->viewer->preferences->update(['max_distance_km' => null]);
        $this->assertEqualsCanonicalizing([$sameCity->id, $otherCity->id], $this->reachable());
    }

    public function test_skipped_profile_does_not_reappear_until_cooldown_passes(): void
    {
        $anna = $this->woman();
        $this->sendText($this->viewer, '/search');
        $this->tap($this->viewer, 'd:skip:'.$anna->public_id);

        $this->assertNull($this->next());
        $this->assertSent('nobody new to show');

        ProfileSkip::query()->update(['skipped_at' => now()->subDays(15)]);
        $this->assertSame($anna->id, $this->next()->id);
    }

    public function test_no_duplicate_recommendations_within_a_session(): void
    {
        foreach (range(1, 8) as $i) {
            $this->woman();
        }
        $seen = $this->reachable();

        $this->assertCount(8, $seen);
        $this->assertCount(8, array_unique($seen));
    }

    public function test_empty_results_offer_real_options_and_no_fake_profiles(): void
    {
        $this->sendText($this->viewer, '/search');

        $this->assertSent('nobody new to show');
        $this->assertCount(0, $this->telegramCalls('sendPhoto'));
        // [0] sets the browsing keyboard; [1] is the empty state with its options.
        $this->assertSame(['❤️', '💌', '👎', '💤'], array_column($this->telegramCalls('sendMessage')[0][1]['reply_markup']['keyboard'][0], 'text'));
        $data = collect($this->telegramCalls('sendMessage')[1][1]['reply_markup']['inline_keyboard'])->flatten(1)->pluck('callback_data')->all();
        $this->assertSame(['s:dist', 's:age', 'p:e:location', 'menu:invite', 'menu:main'], $data);
        $this->assertSame(1, Profile::query()->count());
    }

    public function test_people_who_liked_the_viewer_and_nearby_people_rank_first(): void
    {
        config(['lovmi.discovery.weights.jitter' => 0]);
        $far = $this->woman(['latitude' => 40.40, 'longitude' => 44.64]);
        $near = $this->woman(['latitude' => 40.18, 'longitude' => 44.51]);
        $this->assertSame($near->id, $this->next()->id);

        $admirer = $this->woman(['latitude' => 40.40, 'longitude' => 44.64]);
        app(LikeService::class)->like($admirer, $this->viewer);
        $this->assertSame($admirer->id, $this->next()->id);
        $this->assertNotSame($far->id, $this->next()->id);
    }

    public function test_exposure_balancing_prefers_less_shown_profiles(): void
    {
        config(['lovmi.discovery.weights.jitter' => 0]);
        $overexposed = $this->woman(['impressions_count' => 5000]);
        $fresh = $this->woman(['impressions_count' => 0]);

        $this->assertSame($fresh->id, $this->next()->id);
        $this->assertNotNull($overexposed);
    }

    public function test_showing_a_card_records_an_impression(): void
    {
        $anna = $this->woman();
        $this->sendText($this->viewer, '/search');

        $this->assertSame(1, $anna->profile->fresh()->impressions_count);
    }

    public function test_distance_is_shown_only_when_both_allow_it(): void
    {
        $anna = $this->woman(['latitude' => 40.27, 'longitude' => 44.63, 'location_source' => 'shared']);
        $this->viewer->profile->update(['location_source' => 'shared']);
        $this->sendText($this->viewer, '/search');
        $this->assertStringContainsString('km away', $this->telegramCalls('sendPhoto')[0][1]['caption']);

        ProfileSkip::query()->delete();
        $anna->preferences->update(['show_distance' => false]);
        $this->sendText($this->viewer, '/search');
        $this->assertStringNotContainsString('km away', $this->telegramCalls('sendPhoto')[1][1]['caption']);
    }

    public function test_hidden_member_cannot_browse_or_like(): void
    {
        $anna = $this->woman();
        $this->viewer->update(['status' => UserStatus::Hidden]);

        $this->sendText($this->viewer, '/search');
        $this->tap($this->viewer, 'd:like:'.$anna->public_id);

        $this->assertCount(0, $this->telegramCalls('sendPhoto'));
        $this->assertSame(0, Like::query()->count());
    }

    public function test_more_photos_cannot_be_fetched_for_unavailable_profiles(): void
    {
        $anna = $this->woman([], [], []);
        ProfilePhoto::query()->create(['profile_id' => $anna->profile->id, 'telegram_file_id' => 'second', 'telegram_file_unique_id' => 'u2', 'position' => 1]);

        $anna->update(['status' => UserStatus::Banned]);
        $this->tap($this->viewer, 'd:photos:'.$anna->public_id);
        $this->assertCount(0, $this->telegramCalls('sendPhoto'));

        $anna->update(['status' => UserStatus::Active]);
        $this->tap($this->viewer, 'd:photos:'.$anna->public_id);
        $this->assertSame('second', $this->telegramCalls('sendPhoto')[0][1]['photo']);
    }

    public function test_profile_changes_are_reflected_immediately(): void
    {
        $anna = $this->woman();
        $this->assertSame($anna->id, $this->next()->id);

        $this->tap($anna, 'acc:hide');
        $this->assertNull($this->next());

        $this->tap($anna, 'acc:show');
        $this->assertSame($anna->id, $this->next()->id);
    }
}
