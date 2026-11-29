<?php

namespace App\Telegram\Handlers;

use App\Telegram\Context;

class InfoHandler
{
    public function help(Context $ctx, ?string $argument = null): void
    {
        $ctx->send($ctx->t('help.text', ['limit' => app(\App\Services\DailyLikeAllowance::class)->limit()]));
    }

    public function privacy(Context $ctx, ?string $argument = null): void
    {
        $ctx->send($ctx->t('legal.privacy', ['version' => config('lovmi.legal.privacy_version')]));
    }

    public function terms(Context $ctx, ?string $argument = null): void
    {
        $ctx->send($ctx->t('legal.terms', ['version' => config('lovmi.legal.terms_version'), 'limit' => app(\App\Services\DailyLikeAllowance::class)->limit()]));
    }

    public function callback(Context $ctx, array $args): void
    {
        match ($args[0] ?? '') {
            'how' => $ctx->send($ctx->t('help.how_it_works', ['limit' => app(\App\Services\DailyLikeAllowance::class)->limit()])),
            'safety' => $ctx->send($ctx->t('help.safety')),
            'terms' => $this->terms($ctx),
            'privacy' => $this->privacy($ctx),
            'purchase' => $ctx->send($ctx->t('legal.purchase_terms', ['version' => config('lovmi.legal.purchase_terms_version')])),
            default => $this->help($ctx),
        };
    }
}
