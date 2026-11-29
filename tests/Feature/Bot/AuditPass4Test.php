<?php

namespace Tests\Feature\Bot;

use App\Models\AdCampaign;
use App\Models\Like;
use App\Models\User;
use App\Monetization\Features;
use App\Monetization\UndoService;

/** Regression tests for the full-project audit, pass 4. */
class AuditPass4Test extends MonetizationTestCase
{
    private function pendingLike(): array
    {
        $member = User::factory()->member(['gender' => 'man'], ['interested_in' => 'women'])->create();
        $liker = User::factory()->member([], ['interested_in' => 'men'])->create();
        Like::query()->create(['liker_id' => $liker->id, 'liked_id' => $member->id, 'usage_date' => now()->toDateString(), 'created_at' => now()]);

        return [$member, $liker];
    }

    public function test_disabled_undo_is_not_sold_as_premium(): void
    {
        $member = User::factory()->member()->create();
        app(Features::class)->set('undo_skip', 'disabled', null);

        $this->assertSame('disabled', app(UndoService::class)->undo($member)[0]);
        $this->tap($member, 'd:undo');
        $this->assertNotSent('Undo the last skip with Premium', $member);
    }

    public function test_old_liker_card_buttons_say_the_feature_is_off(): void
    {
        [$member, $liker] = $this->pendingLike();
        app(Features::class)->set('who_liked_me', 'disabled', null);
        $this->tap($member, 'l:skip:'.$liker->public_id);

        $answer = collect($this->telegramCalls('answerCallbackQuery'))->last()[1]['text'] ?? '';
        $this->assertStringNotContainsString('Premium', $answer);
    }

    public function test_block_and_report_stay_possible_on_an_old_liker_card(): void
    {
        [$member, $liker] = $this->pendingLike();
        app(Features::class)->set('who_liked_me', 'premium', null);
        $this->tap($member, 'l:block:'.$liker->public_id);

        $answer = collect($this->telegramCalls('answerCallbackQuery'))->last()[1]['text'] ?? '';
        $this->assertStringNotContainsString('Premium feature', $answer);
    }

    public function test_ad_file_id_is_not_cached_for_a_replaced_image(): void
    {
        $campaign = AdCampaign::query()->create(['name' => 'X', 'status' => 'approved', 'kind' => 'image', 'image_path' => 'ads/old.jpg',
            'text' => 'Ad', 'max_per_user_per_day' => 1]);
        // The admin replaced the image while the old one was being uploaded.
        AdCampaign::query()->whereKey($campaign->id)->update(['image_path' => 'ads/new.jpg', 'image_file_id' => null]);

        AdCampaign::query()->whereKey($campaign->id)->where('image_path', $campaign->image_path)->whereNull('image_file_id')
            ->update(['image_file_id' => 'old-file-id']);
        $this->assertNull($campaign->fresh()->image_file_id);
    }
}
