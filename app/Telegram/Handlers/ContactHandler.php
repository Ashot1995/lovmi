<?php

namespace App\Telegram\Handlers;

use App\Services\TelegramContact;
use App\Support\Html;
use App\Telegram\Context;
use App\Telegram\Keyboard;

/**
 * Telegram contact set-up: Lovmi has no internal chat, so mutual matches are shown each other's
 * Telegram profile. Used as a registration step and, for existing members, before discovery.
 */
class ContactHandler
{
    public function __construct(private readonly TelegramContact $contact) {}

    /** @param  string  $prefix  callback prefix: "reg" inside registration, "tg" otherwise */
    public function prompt(Context $ctx, string $prefix = 'tg', ?string $intro = null): void
    {
        $user = $ctx->user;
        $method = $this->contact->check($user, force: true);
        $back = $prefix === 'reg' ? [[$ctx->t('buttons.back'), 'reg:back']] : [[$ctx->t('buttons.menu'), 'menu:main']];
        $text = ($intro ? $intro."\n\n" : '').$ctx->t('contact.explain');

        if ($method === null) {
            $ctx->send($text."\n\n".$ctx->t('contact.missing'), Keyboard::inline([
                [[$ctx->t('buttons.contact_recheck'), $prefix.':tgcheck']],
                $back,
            ]));

            return;
        }

        $how = $method === 'username'
            ? $ctx->t('contact.as_username', ['username' => Html::e($user->telegram_username)])
            : $ctx->t('contact.as_link');
        $ctx->send($text."\n\n".$how, Keyboard::inline([
            [[$ctx->t('buttons.contact_agree'), $prefix.':tgok']],
            $back,
        ]));
    }

    /** Callbacks with prefix "tg" (members outside registration). */
    public function callback(Context $ctx, array $args): void
    {
        match ($args[0] ?? '') {
            'tgok' => $this->accept($ctx, 'tg'),
            default => $this->recheck($ctx, 'tg'),
        };
    }

    public function recheck(Context $ctx, string $prefix): void
    {
        $ctx->removeButtons();
        $this->prompt($ctx, $prefix);
    }

    /** Records consent once a contact is available. Returns true when the member is ready. */
    public function accept(Context $ctx, string $prefix): bool
    {
        $user = $ctx->user;
        if ($this->contact->check($user, force: true) === null) {
            $ctx->answer($ctx->t('contact.missing_short'), true);

            return false;
        }
        $this->contact->consent($user);
        $ctx->removeButtons();
        if ($prefix === 'tg') {
            app(MenuHandler::class)->show($ctx, $ctx->t('contact.ready'));
        }

        return true;
    }

    /** Members who are not ready are shown the prompt instead of discovery. Returns true if shown. */
    public function gate(Context $ctx): bool
    {
        $user = $ctx->user;
        if ($user->contact_consent_at !== null && $this->contact->check($user) !== null) {
            return false;
        }
        $this->prompt($ctx, 'tg', $ctx->t('contact.needed_for_discovery'));

        return true;
    }
}
