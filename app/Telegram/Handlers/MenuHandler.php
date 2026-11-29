<?php

namespace App\Telegram\Handlers;

use App\Enums\UserStatus;
use App\Services\ReferralService;
use App\Telegram\Context;
use App\Telegram\Keyboard;

class MenuHandler
{
    private const ACTIONS = ['search', 'likes', 'matches', 'profile', 'premium', 'invite', 'settings', 'help'];

    public function __construct(private readonly ReferralService $referrals) {}

    public function keyboard(Context $ctx): array
    {
        return Keyboard::reply([
            [$ctx->t('menu.search')],
            [$ctx->t('menu.likes'), $ctx->t('menu.matches')],
            [$ctx->t('menu.profile'), $ctx->t('menu.premium')],
            [$ctx->t('menu.settings')],
            [$ctx->t('menu.invite'), $ctx->t('menu.help')],
        ]);
    }

    public function show(Context $ctx, ?string $text = null): void
    {
        $text ??= $ctx->t('menu.title');
        if ($ctx->user->status === UserStatus::Hidden) {
            $text .= "\n\n".$ctx->t('menu.hidden_note');
        }
        $ctx->send($text, $this->keyboard($ctx));
    }

    /** Maps a pressed main-menu button (in any supported language) to its command. */
    public function actionForLabel(string $text): ?string
    {
        foreach (config('lovmi.locales') as $locale) {
            foreach (self::ACTIONS as $action) {
                if ($text === __('bot.menu.'.$action, [], $locale)) {
                    return $action;
                }
            }
        }

        return null;
    }

    public function callback(Context $ctx, array $args): void
    {
        $ctx->clearState();
        match ($args[0] ?? 'main') {
            'search' => app(DiscoveryHandler::class)->start($ctx),
            'likes' => app(LikesHandler::class)->start($ctx),
            'matches' => app(MatchesHandler::class)->list($ctx),
            'profile' => app(ProfileHandler::class)->show($ctx),
            'settings' => app(SettingsHandler::class)->show($ctx),
            'invite' => $this->invite($ctx),
            'help' => app(InfoHandler::class)->help($ctx),
            'premium' => app(PremiumHandler::class)->show($ctx),
            default => $this->show($ctx),
        };
    }

    public function invite(Context $ctx, ?string $argument = null): void
    {
        $stats = $this->referrals->stats($ctx->user);
        $link = $this->referrals->link($ctx->user);

        $ctx->send($ctx->t('invite.text', ['link' => $link, 'joined' => $stats['joined'], 'completed' => $stats['completed']]));
        // A ready-to-forward invitation as a separate message.
        $ctx->send($ctx->t('invite.share_message', ['link' => $link]));
    }
}
