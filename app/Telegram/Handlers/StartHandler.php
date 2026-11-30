<?php

namespace App\Telegram\Handlers;

use App\Services\ReferralService;
use App\Services\RegistrationTracker;
use App\Telegram\Context;
use App\Telegram\Keyboard;

class StartHandler
{
    public function __construct(private readonly ReferralService $referrals) {}

    public function start(Context $ctx, ?string $payload = null): void
    {
        if ($code = $this->referrals->parsePayload($payload)) {
            $this->referrals->attribute($ctx->user, $code, $ctx->isNewUser);
        }

        if ($ctx->user->isMember()) {
            $ctx->clearState();
            app(MenuHandler::class)->show($ctx, $ctx->t('menu.welcome_back'));

            return;
        }

        $state = $ctx->state();
        if ($state !== null && $state->flow === 'registration' && $state->step !== 'language') {
            app(RegistrationTracker::class)->activity($ctx->user);
            $ctx->send($ctx->t('registration.resume'), Keyboard::inline([
                [[$ctx->t('buttons.continue'), 'reg:resume']],
                [[$ctx->t('buttons.start_over'), 'reg:restart']],
            ]));

            return;
        }

        app(RegistrationTracker::class)->presented($ctx->user, 'welcome');
        $ctx->send($ctx->t('welcome.text'), Keyboard::inline([
            [[$ctx->t('buttons.create_profile'), 'reg:begin']],
            [[$ctx->t('buttons.how_it_works'), 'info:how']],
            [[$ctx->t('buttons.privacy_safety'), 'info:safety']],
        ]));
    }
}
