<?php

namespace Tests\Feature\Admin;

use App\Filament\Pages\Monetization\FeatureSwitches;
use App\Filament\Pages\Settings;
use App\Filament\Resources\Monetization\Products\Pages\ListProducts;
use App\Filament\Resources\Monetization\Products\Pages\ViewProduct;
use App\Models\AuditLog;
use App\Models\FinancialAuditLog;
use App\Models\ProductPrice;
use App\Monetization\Features;
use App\Services\Settings as SettingsService;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;

class MonetizationConfigurationTest extends MonetizationTestCase
{
    public function test_price_change_creates_a_new_version_and_keeps_existing_orders(): void
    {
        $admin = $this->signIn('super_admin');
        $product = $this->product('premium_monthly');
        $oldPrice = $product->currentPrice();
        $order = $this->order($this->member(), $product);

        Livewire::test(ListProducts::class)
            ->callAction(TestAction::make('changePrice')->table($product), ['stars' => 0])->assertHasFormErrors(['stars']);
        Livewire::test(ListProducts::class)
            ->callAction(TestAction::make('changePrice')->table($product), ['stars' => 10_001])->assertHasFormErrors(['stars']);
        Livewire::test(ListProducts::class)
            ->callAction(TestAction::make('changePrice')->table($product), ['stars' => 'abc'])->assertHasFormErrors(['stars']);
        $this->assertSame(1, ProductPrice::query()->where('product_id', $product->id)->count());

        Livewire::test(ListProducts::class)
            ->callAction(TestAction::make('changePrice')->table($product), ['stars' => 150])->assertHasNoFormErrors();

        $this->assertSame(2, ProductPrice::query()->where('product_id', $product->id)->count());
        $this->assertSame(150, $product->fresh()->currentPrice()->stars);
        $this->assertSame($admin->id, $product->fresh()->currentPrice()->created_by_id);
        $order = $order->fresh();
        $this->assertSame($oldPrice->id, $order->price_id);
        $this->assertSame($oldPrice->stars, $order->stars);
        $this->assertSame(100, $oldPrice->fresh()->stars);

        $this->assertTrue(FinancialAuditLog::query()->where('action', 'price.set')->where('subject_id', $product->id)->where('admin_user_id', $admin->id)->exists());
        $this->assertAudited('price.set', $admin->id, $product->id);

        // Other kinds accept up to 100,000 Stars.
        $boost = $this->product('boost_30m');
        Livewire::test(ListProducts::class)
            ->callAction(TestAction::make('changePrice')->table($boost), ['stars' => 50_000])->assertHasNoFormErrors();
        $this->assertSame(50_000, $boost->fresh()->currentPrice()->stars);

        $this->get('/admin/products/'.$product->id)->assertOk()->assertSee('Price history')->assertSee('150');
    }

    public function test_activation_and_quantity_are_confirmed_audited_and_subscription_stays_30_days(): void
    {
        $admin = $this->signIn('super_admin');
        $boost = $this->product('boost_30m');
        $premium = $this->product('premium_monthly');

        Livewire::test(ListProducts::class)->callAction(TestAction::make('toggleActive')->table($boost));
        $this->assertTrue($boost->fresh()->is_active);
        $this->assertAudited('product.activate', $admin->id, $boost->id);
        $this->assertTrue(FinancialAuditLog::query()->where('action', 'product.activate')->exists());

        Livewire::test(ViewProduct::class, ['record' => $boost->id])->callAction('editProduct', ['quantity' => 45, 'sort' => 3]);
        $this->assertSame(45, $boost->fresh()->quantity);
        $this->assertSame(3, $boost->fresh()->sort);
        $this->assertAudited('product.update', $admin->id, $boost->id);

        Livewire::test(ViewProduct::class, ['record' => $premium->id])->callAction('editProduct', ['quantity' => 60, 'sort' => 2])->assertHasNoFormErrors()->assertNotified();
        $this->assertSame(30, $premium->fresh()->quantity);
        $this->assertSame(2, $premium->fresh()->sort);
    }

    public function test_moderator_cannot_change_prices_even_by_calling_the_action(): void
    {
        $this->signIn('moderator');
        $product = $this->product('boost_30m');

        $this->get('/admin/products')->assertForbidden();
        Livewire::test(ListProducts::class)->assertForbidden();
        $this->assertSame(1, ProductPrice::query()->where('product_id', $product->id)->count());
    }

    public function test_feature_switches_validate_modes_save_and_audit(): void
    {
        $admin = $this->signIn('super_admin');
        $features = app(Features::class);

        Livewire::test(FeatureSwitches::class)
            ->assertSchemaStateSet(['boost' => 'purchase', 'who_liked_me' => 'premium'], 'form')
            ->fillForm(['boost' => 'premium'])->call('save')->assertHasFormErrors(['boost'])
            ->fillForm(['boost' => 'purchase', 'super_like' => 'everyone'])->call('save')->assertHasFormErrors(['super_like']);
        $this->assertSame('purchase', $features->mode('boost'));
        $this->assertSame(0, AuditLog::query()->where('action', 'feature.set')->count());

        Livewire::test(FeatureSwitches::class)
            ->fillForm(['who_liked_me' => 'everyone', 'super_like' => 'premium'])->call('save')->assertHasNoFormErrors();
        $features->flush();
        $this->assertSame('everyone', $features->mode('who_liked_me'));
        $this->assertSame('premium', $features->mode('super_like'));
        $log = AuditLog::query()->where('action', 'feature.set')->where('metadata->key', 'who_liked_me')->sole();
        $this->assertSame($admin->id, $log->admin_user_id);
        $this->assertEquals(['key' => 'who_liked_me', 'from' => 'premium', 'to' => 'everyone'], $log->metadata);
        $this->assertTrue(FinancialAuditLog::query()->where('action', 'feature.set')->where('admin_user_id', $admin->id)->exists());
        // The master switches are not part of the bulk form.
        $this->assertSame('disabled', $features->mode('payments'));
    }

    public function test_payment_master_switches_are_separate_confirmed_actions(): void
    {
        // Enabling payments requires a /paysupport contact (Telegram requires working payment support).
        config(['lovmi.monetization.support_contact' => '@lovmi_support']);
        $admin = $this->signIn('super_admin');
        $features = app(Features::class);

        $this->get('/admin/feature-switches')->assertOk()->assertSee('Payments — master switches')->assertSee('Enable payments')->assertSee('Activate emergency stop');

        Livewire::test(FeatureSwitches::class)->callAction('togglePayments');
        $features->flush();
        $this->assertSame('enabled', $features->mode('payments'));
        $this->assertTrue($features->paymentsOpen());

        Livewire::test(FeatureSwitches::class)->callAction('toggleEmergencyStop');
        $features->flush();
        $this->assertSame('enabled', $features->mode('emergency_stop'));
        $this->assertFalse($features->paymentsOpen());
        $this->assertSame(2, AuditLog::query()->where('action', 'feature.set')->where('admin_user_id', $admin->id)->count());

        $this->signIn('analyst');
        Livewire::test(FeatureSwitches::class)->assertForbidden();
    }

    public function test_numeric_monetisation_settings_respect_their_bounds(): void
    {
        $admin = $this->signIn('super_admin');
        $field = fn (string $key): string => FeatureSwitches::field($key);

        Livewire::test(FeatureSwitches::class)
            ->assertSchemaStateSet([$field('ads.interval') => 20], 'form')
            ->fillForm([$field('ads.interval') => 2])->call('save')->assertHasFormErrors([$field('ads.interval')])
            ->fillForm([$field('ads.interval') => 20, $field('premium.monthly_boost_credits') => 11])->call('save')->assertHasFormErrors([$field('premium.monthly_boost_credits')])
            ->fillForm([$field('premium.monthly_boost_credits') => 1, $field('premium.daily_like_safety_cap') => 49])->call('save')->assertHasFormErrors([$field('premium.daily_like_safety_cap')]);
        $this->assertDatabaseCount('app_settings', 0);

        Livewire::test(FeatureSwitches::class)
            ->fillForm([$field('ads.interval') => 30, $field('orders.ttl_minutes') => 90])->call('save')->assertHasNoFormErrors();

        $settings = app(SettingsService::class);
        $this->assertSame(30, $settings->int('ads.interval'));
        $this->assertSame(90, $settings->int('orders.ttl_minutes'));
        $this->assertDatabaseHas('app_settings', ['key' => 'ads.interval', 'updated_by_id' => $admin->id]);
        $log = AuditLog::query()->where('action', 'settings.update')->sole();
        $this->assertEquals(['from' => 20, 'to' => 30], $log->metadata['changes']['ads.interval']);
        $this->assertTrue(FinancialAuditLog::query()->where('action', 'settings.update')->exists());

        // The general settings page no longer edits monetisation numbers, and the free like limit stays capped at 20.
        Livewire::test(Settings::class)
            ->fillForm(['likes__daily_limit' => 21])->call('save')->assertHasFormErrors(['likes__daily_limit']);
        $this->get('/admin/settings')->assertOk()->assertDontSee('Ranking weight: Premium')->assertSee('Payments: off');
    }
}
