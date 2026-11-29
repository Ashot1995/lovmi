<?php

namespace App\Telegram\Handlers;

use App\Telegram\Context;
use App\Telegram\Keyboard;

class LanguageHandler
{
    public function show(Context $ctx, ?string $argument = null): void
    {
        $ctx->send($ctx->t('registration.language'), Keyboard::inline([
            [['Հայերեն', 'lang:hy'], ['Русский', 'lang:ru'], ['English', 'lang:en']],
        ]));
    }

    public function callback(Context $ctx, array $args): void
    {
        $locale = $args[0] ?? '';
        if (! in_array($locale, config('lovmi.locales'), true)) {
            return;
        }

        $ctx->user->forceFill(['locale' => $locale])->save();
        $ctx->removeButtons();

        $state = $ctx->state();
        if ($state?->flow === 'registration' && $state->step === 'language') {
            app(RegistrationFlow::class)->languageChosen($ctx);

            return;
        }

        if ($ctx->user->isMember()) {
            // Re-send the menu so the keyboard labels switch language too.
            app(MenuHandler::class)->show($ctx, $ctx->t('settings.language_saved'));
        } else {
            $ctx->send($ctx->t('settings.language_saved'));
            if ($state?->flow === 'registration') {
                app(RegistrationFlow::class)->prompt($ctx);
            }
        }
    }
}
