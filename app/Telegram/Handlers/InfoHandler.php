<?php

namespace App\Telegram\Handlers;

use App\Services\DailyLikeAllowance;
use App\Telegram\Context;
use App\Telegram\Keyboard;

class InfoHandler
{
    public function help(Context $ctx, ?string $argument = null): void
    {
        $ctx->send($ctx->t('help.text', ['limit' => app(DailyLikeAllowance::class)->limit()]));
    }

    public function privacy(Context $ctx, ?string $argument = null): void
    {
        $ctx->send($ctx->t('legal.privacy', ['version' => config('lovmi.legal.privacy_version')]));
    }

    public function terms(Context $ctx, ?string $argument = null): void
    {
        $ctx->send($ctx->t('legal.terms', ['version' => config('lovmi.legal.terms_version'), 'limit' => app(DailyLikeAllowance::class)->limit()]),
            // The terms point to the purchase terms: they must be reachable even while nothing is on sale.
            Keyboard::inline([[[$ctx->t('buttons.read_purchase_terms'), 'info:purchase']]]));
    }

    public function callback(Context $ctx, array $args): void
    {
        match ($args[0] ?? '') {
            'how' => $ctx->send($ctx->t('help.how_it_works', ['limit' => app(DailyLikeAllowance::class)->limit()])),
            'safety' => $ctx->send($ctx->t('help.safety')),
            'terms' => $this->terms($ctx),
            'privacy' => $this->privacy($ctx),
            'purchase' => $ctx->send($ctx->t('legal.purchase_terms', ['version' => config('lovmi.legal.purchase_terms_version')])),
            default => $this->help($ctx),
        };
    }
}
