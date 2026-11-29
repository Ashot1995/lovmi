<?php

namespace Tests\Feature\Admin;

use App\Filament\Pages\Monetization\FeatureSwitches;
use App\Filament\Resources\Monetization\AdCampaigns\AdCampaignResource;
use App\Filament\Resources\Monetization\FinancialAuditLogs\FinancialAuditLogResource;
use App\Filament\Resources\Monetization\PaymentEvents\PaymentEventResource;
use App\Filament\Resources\Monetization\Payments\PaymentResource;
use App\Filament\Resources\Monetization\Products\Pages\ListProducts;
use App\Filament\Resources\Monetization\Products\ProductResource;
use App\Filament\Resources\Monetization\Subscriptions\SubscriptionResource;
use App\Models\FinancialAuditLog;
use App\Models\PaymentEvent;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;

class MonetizationPermissionsTest extends MonetizationTestCase
{
    private const PAGES = [
        'monetization', 'products', 'products.view', 'feature-switches', 'subscriptions', 'subscriptions.view',
        'payments', 'payments.view', 'payment-events', 'ad-campaigns', 'ad-campaigns.view', 'ad-campaigns.create', 'ad-campaigns.edit',
        'financial-audit-log',
    ];

    public static function matrix(): array
    {
        return [
            'super_admin' => ['super_admin', self::PAGES],
            // Moderators only review advertisements.
            'moderator' => ['moderator', ['ad-campaigns', 'ad-campaigns.view']],
            // Analysts see aggregates and read-only configuration/audit, never payments or members.
            'analyst' => ['analyst', ['monetization', 'products', 'products.view', 'financial-audit-log']],
            'support' => ['support', []],
        ];
    }

    /** @return array<string, string> */
    private function urls(): array
    {
        $member = $this->member();
        $payment = $this->payment($member, 'extra_likes_10');
        $subscription = $this->subscription($member);
        $campaign = $this->campaign();
        $product = $this->product('premium_monthly');

        return [
            'monetization' => '/admin/monetization',
            'products' => '/admin/products',
            'products.view' => '/admin/products/'.$product->id,
            'feature-switches' => '/admin/feature-switches',
            'subscriptions' => '/admin/subscriptions',
            'subscriptions.view' => '/admin/subscriptions/'.$subscription->id,
            'payments' => '/admin/payments',
            'payments.view' => '/admin/payments/'.$payment->id,
            'payment-events' => '/admin/payment-events',
            'ad-campaigns' => '/admin/ad-campaigns',
            'ad-campaigns.view' => '/admin/ad-campaigns/'.$campaign->id,
            'ad-campaigns.create' => '/admin/ad-campaigns/create',
            'ad-campaigns.edit' => '/admin/ad-campaigns/'.$campaign->id.'/edit',
            'financial-audit-log' => '/admin/financial-audit-log',
        ];
    }

    #[DataProvider('matrix')]
    public function test_each_role_reaches_only_its_monetization_pages(string $role, array $allowed): void
    {
        $urls = $this->urls();
        $this->signIn($role);

        foreach ($urls as $name => $url) {
            $response = $this->get($url);
            in_array($name, $allowed, true)
                ? $response->assertOk()
                : $response->assertForbidden();
        }
    }

    public function test_analyst_reads_products_but_cannot_change_them(): void
    {
        $product = $this->product('boost_30m');
        $this->signIn('analyst');

        Livewire::test(ListProducts::class)
            ->assertCanSeeTableRecords([$product])
            ->assertActionHidden(TestAction::make('changePrice')->table($product))
            ->assertActionHidden(TestAction::make('toggleActive')->table($product))
            ->assertActionHidden(TestAction::make('editProduct')->table($product));
        Livewire::test(FeatureSwitches::class)->assertForbidden();
    }

    public function test_nothing_in_monetization_is_deletable(): void
    {
        $admin = $this->signIn('super_admin');
        $member = $this->member();
        $payment = $this->payment($member, 'boost_30m');
        $event = PaymentEvent::query()->create(['type' => 'payment', 'event_key' => 'pay:x', 'telegram_user_id' => 1, 'currency' => 'XTR', 'total_amount' => 5, 'status' => 'unmatched']);
        $log = FinancialAuditLog::query()->create(['action' => 'test', 'metadata' => [], 'created_at' => now()]);

        $cases = [
            [ProductResource::class, $this->product('boost_30m')], [SubscriptionResource::class, $this->subscription($member)],
            [PaymentResource::class, $payment], [PaymentEventResource::class, $event], [AdCampaignResource::class, $this->campaign()],
            [FinancialAuditLogResource::class, $log],
        ];
        foreach ($cases as [$resource, $record]) {
            $this->assertFalse($resource::canDelete($record), $resource);
            $this->assertFalse($resource::canDeleteAny(), $resource);
            $this->assertFalse($resource::canForceDelete($record), $resource);
            foreach (['delete', 'forceDelete', 'restore', 'replicate'] as $ability) {
                $this->assertFalse(Gate::forUser($admin)->allows($ability, $record), $resource.' '.$ability);
            }
            if ($resource !== AdCampaignResource::class) {
                $this->assertFalse($resource::canCreate(), $resource);
                $this->assertArrayNotHasKey('create', $resource::getPages());
                $this->assertArrayNotHasKey('edit', $resource::getPages());
            }
        }
    }
}
