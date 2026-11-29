<?php

namespace Tests\Feature\Admin;

use App\Filament\Resources\Monetization\AdCampaigns\Pages\CreateAdCampaign;
use App\Filament\Resources\Monetization\AdCampaigns\Pages\EditAdCampaign;
use App\Filament\Resources\Monetization\AdCampaigns\Pages\ViewAdCampaign;
use App\Models\AdCampaign;
use App\Models\AdImpression;
use App\Models\City;
use App\Models\FinancialAuditLog;
use App\Models\Role;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;

class MonetizationAdsTest extends MonetizationTestCase
{
    private function form(array $overrides = []): array
    {
        return $overrides + [
            'name' => 'Cafe promo', 'advertiser' => 'Cafe Aragats', 'kind' => 'text', 'text' => 'Two coffees for one this week.',
            'button_label' => 'Get the offer', 'url' => 'https://cafe.example/offer', 'max_per_user_per_day' => 2,
        ];
    }

    public function test_full_workflow_from_draft_to_live_and_back(): void
    {
        $author = $this->signIn('super_admin');

        Livewire::test(CreateAdCampaign::class)->fillForm($this->form())->call('create')->assertHasNoFormErrors();
        $campaign = AdCampaign::query()->sole();
        $this->assertSame('draft', $campaign->status);
        $this->assertSame($author->id, $campaign->created_by_id);
        $this->assertAudited('ad.create', $author->id, $campaign->id);

        Livewire::test(ViewAdCampaign::class, ['record' => $campaign->id])->assertActionHidden('approve')->callAction('submit');
        $this->assertSame('pending', $campaign->fresh()->status);

        // A reviewer who is not the author approves.
        $reviewer = $this->signIn('moderator');
        Livewire::test(ViewAdCampaign::class, ['record' => $campaign->id])
            ->assertActionHidden('pause')->assertActionHidden('edit')
            ->callAction('approve');
        $campaign = $campaign->fresh();
        $this->assertSame('approved', $campaign->status);
        $this->assertSame($reviewer->id, $campaign->reviewed_by_id);
        $this->assertAudited('ad.approve', $reviewer->id, $campaign->id);
        $this->assertTrue(FinancialAuditLog::query()->where('action', 'ad.approve')->where('admin_user_id', $reviewer->id)->exists());

        $this->actingAs($author, 'admin');
        Livewire::test(ViewAdCampaign::class, ['record' => $campaign->id])->callAction('pause');
        $this->assertSame('paused', $campaign->fresh()->status);
        Livewire::test(ViewAdCampaign::class, ['record' => $campaign->id])->callAction('resume');
        $this->assertSame('approved', $campaign->fresh()->status);

        // Editing the content of an approved campaign sends it back to review.
        Livewire::test(EditAdCampaign::class, ['record' => $campaign->id])
            ->fillForm(['text' => 'Three coffees for one.'])->call('save')->assertHasNoFormErrors();
        $campaign = $campaign->fresh();
        $this->assertSame('pending', $campaign->status);
        $this->assertNull($campaign->reviewed_by_id);
        $this->assertSame('Three coffees for one.', $campaign->text);

        Livewire::test(ViewAdCampaign::class, ['record' => $campaign->id])->callAction('end');
        $this->assertSame('ended', $campaign->fresh()->status);
        $this->get('/admin/ad-campaigns/'.$campaign->id.'/edit')->assertForbidden();
    }

    public function test_author_cannot_approve_their_own_campaign_unless_super_admin(): void
    {
        $author = $this->admin('moderator');
        $author->roles()->attach(Role::query()->where('name', 'super_admin')->value('id'));
        $campaign = $this->campaign(['status' => 'pending', 'created_by_id' => $author->id]);

        $moderator = $this->admin('moderator');
        $own = $this->campaign(['status' => 'pending', 'created_by_id' => $moderator->id]);
        $this->actingAs($moderator, 'admin');

        $page = Livewire::test(ViewAdCampaign::class, ['record' => $own->id])->assertActionHidden('approve')->assertActionHidden('reject');
        try {
            $page->callAction('approve');
        } catch (\Throwable) {
            // Refusing loudly is fine.
        }
        $this->assertSame('pending', $own->fresh()->status);

        // A super administrator may approve their own campaign.
        $this->actingAs($author, 'admin');
        Livewire::test(ViewAdCampaign::class, ['record' => $campaign->id])->callAction('approve');
        $this->assertSame('approved', $campaign->fresh()->status);
    }

    public function test_reject_requires_a_note(): void
    {
        $this->signIn('moderator');
        $campaign = $this->campaign(['status' => 'pending']);

        Livewire::test(ViewAdCampaign::class, ['record' => $campaign->id])
            ->callAction('reject', ['note' => ''])->assertHasFormErrors(['note']);
        $this->assertSame('pending', $campaign->fresh()->status);

        Livewire::test(ViewAdCampaign::class, ['record' => $campaign->id])
            ->callAction('reject', ['note' => 'The link points to a gambling site.'])->assertHasNoFormErrors();
        $campaign = $campaign->fresh();
        $this->assertSame('rejected', $campaign->status);
        $this->assertSame('The link points to a gambling site.', $campaign->review_note);
    }

    public function test_only_https_urls_and_valid_limits_are_accepted(): void
    {
        $this->signIn('super_admin');

        foreach (['http://cafe.example/offer', 'javascript:alert(1)', 'ftp://cafe.example', 'cafe.example', 'https://'.str_repeat('a', 500).'.com'] as $url) {
            Livewire::test(CreateAdCampaign::class)->fillForm($this->form(['url' => $url]))->call('create')->assertHasFormErrors(['url']);
        }
        Livewire::test(CreateAdCampaign::class)->fillForm($this->form(['text' => str_repeat('x', 901)]))->call('create')->assertHasFormErrors(['text']);
        Livewire::test(CreateAdCampaign::class)->fillForm($this->form(['max_per_user_per_day' => 21]))->call('create')->assertHasFormErrors(['max_per_user_per_day']);
        Livewire::test(CreateAdCampaign::class)->fillForm($this->form(['button_label' => str_repeat('b', 41)]))->call('create')->assertHasFormErrors(['button_label']);
        Livewire::test(CreateAdCampaign::class)->fillForm($this->form(['starts_at' => '2026-12-10 10:00', 'ends_at' => '2026-12-09 10:00']))->call('create')->assertHasFormErrors(['ends_at']);
        Livewire::test(CreateAdCampaign::class)->fillForm($this->form(['kind' => 'image']))->call('create')->assertHasFormErrors(['image_path']);
        Livewire::test(CreateAdCampaign::class)->fillForm($this->form(['country_code' => 'XX']))->call('create')->assertHasFormErrors(['country_code']);
        $this->assertDatabaseCount('ad_campaigns', 0);

        $city = City::query()->where('country_code', 'AM')->first();
        Livewire::test(CreateAdCampaign::class)->fillForm($this->form(['country_code' => 'AM', 'city_id' => $city?->id]))->call('create')->assertHasNoFormErrors();
        $this->assertSame('AM', AdCampaign::query()->sole()->country_code);
    }

    public function test_image_campaign_and_replacing_the_image_clears_the_telegram_file_id(): void
    {
        Storage::fake('local');
        $this->signIn('super_admin');

        Livewire::test(CreateAdCampaign::class)
            ->fillForm($this->form(['kind' => 'image', 'image_path' => UploadedFile::fake()->image('ad.gif')]))
            ->call('create')->assertHasFormErrors(['image_path']);
        Livewire::test(CreateAdCampaign::class)
            ->fillForm($this->form(['kind' => 'image', 'image_path' => UploadedFile::fake()->image('big.jpg')->size(3000)]))
            ->call('create')->assertHasFormErrors(['image_path']);

        Livewire::test(CreateAdCampaign::class)
            ->fillForm($this->form(['kind' => 'image', 'image_path' => UploadedFile::fake()->image('ad.jpg', 800, 600)]))
            ->call('create')->assertHasNoFormErrors();
        $campaign = AdCampaign::query()->sole();
        $this->assertStringStartsWith('ads/', $campaign->image_path);
        Storage::disk('local')->assertExists($campaign->image_path);

        $campaign->forceFill(['status' => 'approved', 'image_file_id' => 'AgACAgIAAxkBAAI'])->save();
        Livewire::test(EditAdCampaign::class, ['record' => $campaign->id])
            ->set('data.image_path', [])
            ->fillForm(['image_path' => UploadedFile::fake()->image('new.png', 800, 600)])->call('save')->assertHasNoFormErrors();
        $old = $campaign->image_path;
        $campaign = $campaign->fresh();
        $this->assertNotSame($old, $campaign->image_path);
        $this->assertNull($campaign->image_file_id);
        $this->assertSame('pending', $campaign->status);
    }

    public function test_statistics_are_aggregate_only(): void
    {
        $member = $this->member([], ['display_name' => 'Hidden Viewer']);
        $campaign = $this->campaign(['status' => 'approved', 'impressions_count' => 200, 'clicks_count' => 5]);
        AdImpression::query()->create(['public_id' => 'imp123', 'campaign_id' => $campaign->id, 'user_id' => $member->id, 'day' => now()->toDateString(), 'clicked_at' => now(), 'created_at' => now()]);
        $this->signIn('super_admin');

        $this->get('/admin/ad-campaigns/'.$campaign->id)->assertOk()
            ->assertSee('2.50%')->assertSee('200')
            ->assertDontSee('Hidden Viewer')->assertDontSee($member->public_id);
        $this->get('/admin/ad-campaigns')->assertOk()->assertSee('2.50%')->assertDontSee($member->public_id);
    }

    public static function rolesWithoutAds(): array
    {
        return ['support' => ['support'], 'analyst' => ['analyst']];
    }

    #[DataProvider('rolesWithoutAds')]
    public function test_roles_without_ad_permissions_have_no_access(string $role): void
    {
        $campaign = $this->campaign(['status' => 'pending']);
        $this->signIn($role);

        $this->get('/admin/ad-campaigns')->assertForbidden();
        $this->get('/admin/ad-campaigns/'.$campaign->id)->assertForbidden();
        Livewire::test(CreateAdCampaign::class)->assertForbidden();
        $this->assertSame('pending', $campaign->fresh()->status);
    }
}
