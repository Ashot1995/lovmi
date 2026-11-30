<?php

namespace App\Telegram\Handlers;

use App\Models\Payment;
use App\Models\Product;
use App\Monetization\Balances;
use App\Monetization\BoostService;
use App\Monetization\Catalog;
use App\Monetization\Features;
use App\Monetization\InvoicePayload;
use App\Monetization\Membership;
use App\Monetization\OrderService;
use App\Monetization\SubscriptionService;
use App\Services\DailyLikeAllowance;
use App\Services\Eligibility;
use App\Services\Settings;
use App\Support\Html;
use App\Telegram\Context;
use App\Telegram\Keyboard;
use App\Telegram\TelegramApiException;
use Illuminate\Support\Facades\DB;

/**
 * Premium and the shop. Buying never grants anything here: this only creates an order and shows
 * Telegram's invoice. Benefits are granted by PaymentProcessor once Telegram confirms the payment.
 */
class PremiumHandler
{
    public function __construct(
        private readonly Features $features,
        private readonly Membership $membership,
        private readonly Catalog $catalog,
        private readonly OrderService $orders,
        private readonly SubscriptionService $subscriptions,
        private readonly Balances $balances,
        private readonly BoostService $boosts,
        private readonly Settings $settings,
    ) {}

    public function show(Context $ctx, ?string $argument = null): void
    {
        $user = $ctx->user;
        $current = $this->membership->current($user);
        $lines = [$ctx->t('premium.title')];

        if ($current !== null) {
            $until = $current->current_period_end->utc()->format('Y-m-d H:i').' UTC';
            $lines[] = $ctx->t(match (true) {
                $current->source === 'complimentary' => 'premium.status_complimentary',
                $current->auto_renew => 'premium.status_renews',
                default => 'premium.status_ends',
            }, ['date' => $until]);
        } else {
            $lines[] = $ctx->t('premium.status_free');
        }

        $hash = $user->identity_hash;
        $lines[] = $ctx->t('premium.balances', [
            'likes' => $this->balances->get($hash, 'extra_likes'),
            'super' => $this->balances->get($hash, 'super_likes'),
            'boosts' => $this->balances->get($hash, 'boost_credits'),
        ]);
        if (($minutes = $this->boosts->remainingMinutes($user)) > 0) {
            $lines[] = $ctx->t('premium.boost_running', ['minutes' => $minutes]);
        }

        $rows = [[[$ctx->t('buttons.premium_compare'), 'pm:cmp']]];
        $premiumProduct = $this->catalog->forSale('subscription')->first();
        // A paid subscription keeps its Cancel/Resume button even when complimentary Premium lasts longer.
        $stars = $hash ? app(SubscriptionService::class)->runningStars($hash) : null;
        if ($stars !== null) {
            $rows[] = [$stars->auto_renew ? [$ctx->t('buttons.premium_cancel'), 'pm:cancel'] : [$ctx->t('buttons.premium_resume'), 'pm:resume']];
        } elseif ($premiumProduct && ($current === null || $current->source === 'complimentary')) {
            $rows[] = [[$ctx->t('buttons.premium_buy', ['stars' => $premiumProduct->currentPrice()->stars]), 'pm:buy:'.$premiumProduct->code]];
        }
        $shop = array_values(array_filter([
            $this->features->isOn('boost') ? [$ctx->t('buttons.shop_boost'), 'pm:boost'] : null,
            $this->catalog->forSale('super_likes')->isNotEmpty() ? [$ctx->t('buttons.shop_super'), 'pm:shop:super_likes'] : null,
            $this->catalog->forSale('extra_likes')->isNotEmpty() ? [$ctx->t('buttons.shop_likes'), 'pm:shop:extra_likes'] : null,
        ]));
        foreach (array_chunk($shop, 2) as $row) {
            $rows[] = $row;
        }
        $rows[] = [[$ctx->t('buttons.payment_history'), 'pm:hist'], [$ctx->t('buttons.payment_support'), 'pm:support']];
        if (! $this->features->paymentsOpen()) {
            $lines[] = $ctx->t('premium.not_on_sale');
        }

        $ctx->send(implode("\n\n", $lines), Keyboard::inline($rows));
    }

    public function callback(Context $ctx, array $args): void
    {
        $action = $args[0] ?? 'main';
        $arg = $args[1] ?? '';

        match ($action) {
            'cmp' => $this->compare($ctx),
            'buy' => $this->confirm($ctx, $arg),
            'ok' => $this->purchase($ctx, $arg),
            'cancel' => $this->renewal($ctx, false),
            'resume' => $this->renewal($ctx, true),
            'shop' => $this->shop($ctx, $arg),
            'boost' => $this->boostMenu($ctx),
            'useboost' => $this->useBoost($ctx),
            'hist' => $this->history($ctx),
            'support' => $this->support($ctx),
            default => $this->show($ctx),
        };
    }

    /** /paysupport — required by Telegram for bots that accept Stars. */
    public function support(Context $ctx, ?string $argument = null): void
    {
        $contact = config('lovmi.monetization.support_contact') ?: config('lovmi.support_contact');
        $recent = Payment::query()->where('identity_hash', $ctx->user->identity_hash)->orderByDesc('id')->limit(3)->pluck('public_id')->implode(', ');
        $ctx->send($ctx->t('premium.support', [
            'contact' => $contact ? Html::e($contact) : $ctx->t('premium.support_in_bot'),
            'references' => $recent !== '' ? Html::e($recent) : '—',
        ]));
    }

    /**
     * The Premium offer shown when a free member opens a Premium section ("My matches", "Who liked me"):
     * what the section holds, the current price and a purchase button (when Premium is on sale).
     */
    public function offer(Context $ctx, string $intro): void
    {
        $product = $this->catalog->forSale('subscription')->first();
        $price = $product?->currentPrice();
        $text = $intro."\n\n".($price !== null
            ? $ctx->t('offer.price', ['stars' => $price->stars])
            : $ctx->t('offer.not_on_sale'));
        $ctx->send($text, Keyboard::inline(array_values(array_filter([
            $price !== null ? [[$ctx->t('buttons.premium_buy', ['stars' => $price->stars]), 'pm:buy:'.$product->code]] : null,
            [[$ctx->t('buttons.premium_compare'), 'pm:cmp']],
            [[$ctx->t('buttons.keep_browsing'), 'menu:search']],
        ]))));
    }

    private function compare(Context $ctx): void
    {
        $ctx->send($ctx->t('premium.compare', [
            'limit' => app(DailyLikeAllowance::class)->limit(),
            'super' => $this->settings->int('premium.daily_super_likes'),
            'boosts' => $this->settings->int('premium.monthly_boost_credits'),
            'who' => $ctx->t('premium.mode_'.$this->effectiveMode('who_liked_me')),
            'premium' => implode("\n", $this->premiumLines($ctx)),
        ]), Keyboard::inline([[[$ctx->t('buttons.back'), 'pm:main']]]));
    }

    /** A Premium-only section is open to everyone while Premium cannot be bought (Features::includedFor). */
    private function effectiveMode(string $key): string
    {
        $mode = $this->features->mode($key);

        return $mode === 'premium' && in_array($key, Features::PREMIUM_SECTIONS, true) && ! $this->features->premiumOnSale() ? 'everyone' : $mode;
    }

    /** Only what Premium actually adds with the current feature switches and allowances. */
    private function premiumLines(Context $ctx): array
    {
        $f = $this->features;
        $super = $this->settings->int('premium.daily_super_likes');
        $boosts = $this->settings->int('premium.monthly_boost_credits');
        $lines = [
            'unlimited' => true,
            'who' => $this->effectiveMode('who_liked_me') === 'premium',
            'matches' => $this->effectiveMode('my_matches') === 'premium',
            'undo' => $f->mode('undo_skip') === 'premium',
            'visibility' => $f->mode('priority_visibility') === 'premium',
            'filters' => collect(Features::FILTERS)->contains(fn (string $key): bool => $f->mode($key) === 'premium'),
            'super' => in_array($f->mode('super_like'), ['premium', 'premium_purchase'], true) && $super > 0,
            'boosts' => $f->isOn('boost') && $boosts > 0,
            'no_ads' => true,
        ];

        return collect($lines)->filter()->keys()
            ->map(fn (string $key): string => $ctx->t('premium.premium_lines.'.$key, ['super' => $super, 'boosts' => $boosts]))->all();
    }

    /** Shows the exact price, period, renewal and cancellation terms before anything is bought. */
    private function confirm(Context $ctx, string $code): void
    {
        $product = $this->product($code);
        if ($product === null || ! $this->catalog->forSale($product->kind)->contains('id', $product->id)) {
            $ctx->answer($ctx->t('premium.not_on_sale'), true);

            return;
        }
        $stars = $product->currentPrice()->stars;
        $text = match ($product->kind) {
            'subscription' => $ctx->t('premium.confirm_subscription', ['stars' => $stars, 'days' => 30]),
            'boost' => $ctx->t('premium.confirm_boost', ['stars' => $stars, 'duration' => $this->duration($ctx, $product->quantity)]),
            'super_likes' => $ctx->t('premium.confirm_super', ['stars' => $stars, 'quantity' => $product->quantity]),
            'extra_likes' => $ctx->t('premium.confirm_likes', ['stars' => $stars, 'quantity' => $product->quantity]),
        };

        $ctx->send($text."\n\n".$ctx->t('premium.confirm_terms', ['version' => config('lovmi.legal.purchase_terms_version')]), Keyboard::inline([
            [[$ctx->t('buttons.purchase_confirm', ['stars' => $stars]), 'pm:ok:'.$product->code]],
            [[$ctx->t('buttons.read_purchase_terms'), 'info:purchase'], [$ctx->t('buttons.cancel'), 'pm:main']],
        ]));
    }

    private function purchase(Context $ctx, string $code): void
    {
        $user = $ctx->user;
        $product = $this->product($code);
        if ($product === null) {
            $ctx->answer($ctx->t('premium.not_on_sale'), true);

            return;
        }

        [$status, $order] = $this->orders->create($user, $product);
        if ($status !== OrderService::OK) {
            $ctx->answer($ctx->t('premium.order_'.$status), true);

            return;
        }

        // Accepting the purchase terms is recorded once per version.
        DB::table('legal_consents')->insertOrIgnore(['user_id' => $user->id, 'document' => 'purchase_terms',
            'version' => config('lovmi.legal.purchase_terms_version'), 'accepted_at' => now()]);
        $ctx->removeButtons();

        $title = $ctx->t('products.'.$product->code.'.title');
        $description = $ctx->t('products.'.$product->code.'.description');
        $payload = InvoicePayload::make($order->public_id);

        try {
            if ($product->kind === 'subscription') {
                // Telegram sells Stars subscriptions only through an invoice link.
                $link = $ctx->tg->createStarsSubscriptionLink($title, $description, $payload, $title, $order->stars);
                $ctx->send($ctx->t('premium.pay_link', ['stars' => $order->stars]), ['inline_keyboard' => [[['text' => $ctx->t('buttons.pay_stars', ['stars' => $order->stars]), 'url' => $link]]]]);
            } else {
                $ctx->tg->sendStarsInvoice($ctx->chatId, $title, $description, $payload, $title, $order->stars);
            }
        } catch (TelegramApiException $e) {
            report($e);
            $order->update(['status' => 'cancelled']);
            $ctx->send($ctx->t('premium.invoice_failed'));
        }
    }

    private function renewal(Context $ctx, bool $renew): void
    {
        $result = $this->subscriptions->setAutoRenew($ctx->user, $renew);
        $ctx->removeButtons();
        $ctx->send($ctx->t('premium.renewal_'.($renew ? 'resume_' : 'cancel_').$result));
    }

    private function shop(Context $ctx, string $kind): void
    {
        $products = in_array($kind, ['super_likes', 'extra_likes', 'boost'], true) ? $this->catalog->forSale($kind) : collect();
        if ($products->isEmpty()) {
            $ctx->answer($ctx->t('premium.not_on_sale'), true);

            return;
        }
        $rows = $products->map(fn (Product $product) => [[$ctx->t('products.'.$product->code.'.button', ['stars' => $product->currentPrice()->stars]), 'pm:buy:'.$product->code]])->all();
        $rows[] = [[$ctx->t('buttons.back'), 'pm:main']];
        $ctx->send($ctx->t('premium.shop_'.$kind, ['balance' => $this->balances->get($ctx->user->identity_hash, $kind)]), Keyboard::inline($rows));
    }

    private function boostMenu(Context $ctx): void
    {
        $user = $ctx->user;
        $credits = $this->balances->get($user->identity_hash, 'boost_credits');
        $rows = [];
        if ($credits > 0) {
            $rows[] = [[$ctx->t('buttons.boost_use_credit', ['minutes' => $this->settings->int('boost.credit_minutes')]), 'pm:useboost']];
        }
        foreach ($this->catalog->forSale('boost') as $product) {
            $rows[] = [[$ctx->t('products.'.$product->code.'.button', ['stars' => $product->currentPrice()->stars]), 'pm:buy:'.$product->code]];
        }
        $rows[] = [[$ctx->t('buttons.back'), 'pm:main']];

        $minutes = $this->boosts->remainingMinutes($user);
        $ctx->send($ctx->t('premium.boost_info', ['credits' => $credits])
            .($minutes > 0 ? "\n\n".$ctx->t('premium.boost_running', ['minutes' => $minutes]) : ''), Keyboard::inline($rows));
    }

    private function useBoost(Context $ctx): void
    {
        if (! $this->features->isOn('boost') || ! $ctx->user->isActive()) {
            $ctx->answer($ctx->t('premium.not_on_sale'), true);

            return;
        }
        if (! app(Eligibility::class)->isDiscoverable($ctx->user->loadMissing('profile'))) {
            $ctx->answer($ctx->t('premium.order_not_visible'), true);

            return;
        }
        $boost = $this->boosts->useCredit($ctx->user);
        $ctx->removeButtons();
        $ctx->send($boost
            ? $ctx->t('premium.boost_started', ['minutes' => $this->boosts->remainingMinutes($ctx->user)])
            : $ctx->t('premium.boost_no_credit'));
    }

    private function history(Context $ctx): void
    {
        $payments = Payment::query()->where('identity_hash', $ctx->user->identity_hash)->orderByDesc('id')->limit(10)->get();
        if ($payments->isEmpty()) {
            $ctx->send($ctx->t('premium.history_empty'));

            return;
        }
        $lines = $payments->map(fn (Payment $p) => $ctx->t('premium.history_line', [
            'date' => $p->paid_at->utc()->format('Y-m-d'),
            'item' => $ctx->t('products.'.($p->product?->code ?? 'unknown').'.title'),
            'stars' => $p->stars,
            'status' => $ctx->t('premium.payment_'.$p->status),
            'ref' => $p->public_id,
        ]))->implode("\n");
        $ctx->send($ctx->t('premium.history_title')."\n\n".$lines);
    }

    private function product(string $code): ?Product
    {
        return preg_match('/^[a-z0-9_]{1,40}$/', $code) ? Product::query()->where('code', $code)->first() : null;
    }

    private function duration(Context $ctx, int $minutes): string
    {
        return $minutes >= 60 ? $ctx->t('premium.hours', ['n' => intdiv($minutes, 60)]) : $ctx->t('premium.minutes', ['n' => $minutes]);
    }
}
