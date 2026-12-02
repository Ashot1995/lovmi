<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Monetization\Features;
use App\Monetization\FinancialAudit;
use App\Services\AuditLogger;
use App\Telegram\TelegramClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Payment readiness on a server: `check` (read-only), `open-premium` (opens Premium sales after every
 * check passes) and `close` (stops new purchases). Only Premium is opened: Boost, Super Likes and
 * extra likes stay as they are (inactive unless switched on in the admin panel).
 */
class PaymentsCommand extends Command
{
    protected $signature = 'lovmi:payments {action : check, open-premium or close} {--force : Skip the confirmation}';

    protected $description = 'Check payment readiness, open Premium sales, or stop new purchases. Every change is audited.';

    public function handle(Features $features, TelegramClient $telegram): int
    {
        return match ($this->argument('action')) {
            'check' => $this->report($this->checks($features, $telegram)) ? self::SUCCESS : self::FAILURE,
            'open-premium' => $this->openPremium($features, $telegram),
            'close' => $this->close($features),
            default => $this->invalid(),
        };
    }

    /** @return list<array{string, bool, string}> [check, passed, detail] */
    private function checks(Features $features, TelegramClient $telegram): array
    {
        $checks = [];
        $add = function (string $name, bool $ok, string $detail = '') use (&$checks): void {
            $checks[] = [$name, $ok, $detail];
        };

        $add('APP_KEY set', filled(config('app.key')));
        $add('APP_DEBUG off', ! config('app.debug'), config('app.debug') ? 'set APP_DEBUG=false in production' : '');
        // The newest schema pieces this version relies on (age columns, Premium sections switch, registration
        // funnel with its person links, optional photos).
        $migrated = Schema::hasColumn('payment_orders', 'checkout_approved_at') && Schema::hasColumn('profiles', 'age_years')
            && DB::table('feature_flags')->where('key', 'my_matches')->exists()
            && Schema::hasColumn('registration_journeys', 'root_journey_id') && Schema::hasColumn('registration_step_visits', 'skipped');
        $add('Database migrations current', $migrated, $migrated ? '' : 'run php artisan migrate --force');
        try {
            Redis::connection()->ping();
            $add('Redis (queue) reachable', true);
        } catch (Throwable $e) {
            $add('Redis (queue) reachable', false, $e::class);
        }
        $failed = Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->where('failed_at', '>', now()->subDay())->count() : 0;
        $add('No failed queue jobs in the last 24 h', $failed === 0, $failed > 0 ? "{$failed} failed (php artisan queue:failed)" : '');
        $support = config('lovmi.monetization.support_contact');
        $add('Payment support contact (/paysupport)', filled($support), filled($support) ? (string) $support : 'set LOVMI_PAYMENT_SUPPORT_CONTACT');
        $test = (bool) config('telegram.test_environment');
        $add('Production Telegram (not the test environment)', ! $test, $test ? 'TELEGRAM_TEST_ENVIRONMENT is true' : '');

        if (! $telegram->isConfigured()) {
            $add('Telegram bot token', false, 'TELEGRAM_BOT_TOKEN missing');
        } else {
            try {
                $me = (array) $telegram->call('getMe', []);
                $add('Bot reachable (getMe)', ($me['is_bot'] ?? false) === true, '@'.($me['username'] ?? '?'));
                $info = (array) $telegram->call('getWebhookInfo', []);
                $allowed = (array) ($info['allowed_updates'] ?? []);
                // An empty list means Telegram's default, which excludes neither of the two.
                $receives = $allowed === [] || (in_array('pre_checkout_query', $allowed, true) && in_array('subscription', $allowed, true));
                $add('Bot receives pre_checkout_query and subscription updates', $receives,
                    $receives ? (filled($info['url'] ?? null) ? 'webhook' : 'long polling') : 're-run telegram:webhook set (or restart telegram:poll) with this version');
                $add('No webhook delivery errors', blank($info['last_error_message'] ?? null), (string) ($info['last_error_message'] ?? ''));
            } catch (Throwable $e) {
                $add('Bot reachable (getMe)', false, $e::class);
            }
        }

        $product = Product::query()->where('code', 'premium_monthly')->first();
        $price = $product?->currentPrice();
        $add('Premium product and price', $product !== null && $price !== null && $price->stars >= 1 && $price->stars <= 10000,
            $price ? $price->stars.' Stars per 30 days' : 'missing');
        $max = (int) config('lovmi.monetization.premium_max_stars', 150);
        $add("Premium price within the \$3 target (≤ {$max} Stars)", $price !== null && $price->stars <= $max, $price ? $price->stars.' Stars' : '');
        $add('Emergency stop released', $features->mode('emergency_stop') === 'disabled');

        return $checks;
    }

    private function report(array $checks): bool
    {
        $this->table(['Check', 'Result', 'Detail'], array_map(fn (array $c): array => [$c[0], $c[1] ? 'OK' : 'FAIL', $c[2]], $checks));
        $features = app(Features::class);
        $this->line('Switches: payments='.$features->mode('payments').', premium='.$features->mode('premium').', emergency_stop='.$features->mode('emergency_stop')
            .'; Premium product '.(Product::query()->where('code', 'premium_monthly')->value('is_active') ? 'active' : 'inactive').'.');
        $ok = collect($checks)->every(fn (array $c): bool => $c[1]);
        $ok ? $this->info('All payment checks passed.') : $this->error('Some payment checks failed.');

        return $ok;
    }

    private function openPremium(Features $features, TelegramClient $telegram): int
    {
        if (! $this->report($this->checks($features, $telegram))) {
            $this->error('Premium was NOT opened. Fix the failed checks first.');

            return self::FAILURE;
        }
        $stars = Product::query()->where('code', 'premium_monthly')->firstOrFail()->currentPrice()->stars;
        if (! $this->option('force') && ! $this->confirm("Open Premium for real Telegram Stars ({$stars} Stars per 30 days, auto-renewing)?")) {
            $this->line('Nothing changed.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($features) {
            $product = Product::query()->where('code', 'premium_monthly')->firstOrFail();
            $product->update(['is_active' => true]);
            app(FinancialAudit::class)->log('product.activate', $product, ['code' => 'premium_monthly', 'via' => 'console']);
            // Features::set writes both audit trails and clears the cache.
            $features->set('premium', 'enabled', null);
            $features->set('payments', 'enabled', null);
        });
        app(AuditLogger::class)->log('monetization.open_premium', null, ['stars' => $stars, 'via' => 'console']);
        $this->info("Premium is on sale: {$stars} Stars per 30 days. Stop new purchases with: php artisan lovmi:payments close");

        return self::SUCCESS;
    }

    private function close(Features $features): int
    {
        if (! $this->option('force') && ! $this->confirm('Stop all new purchases (existing Premium keeps working)?')) {
            return self::SUCCESS;
        }
        $features->set('payments', 'disabled', null);
        app(AuditLogger::class)->log('monetization.close', null, ['via' => 'console']);
        $this->info('New purchases are stopped. Existing Premium and balances are not affected.');

        return self::SUCCESS;
    }

    private function invalid(): int
    {
        $this->error('Unknown action. Use check, open-premium or close.');

        return self::INVALID;
    }
}
