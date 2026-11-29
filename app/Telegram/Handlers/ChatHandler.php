<?php

namespace App\Telegram\Handlers;

use App\Models\DatingMatch;
use App\Models\User;
use App\Services\ChatService;
use App\Services\MatchService;
use App\Support\Html;
use App\Telegram\Context;
use App\Telegram\Keyboard;

/** Chat mode: while it is on, text the member types is relayed to one specific match. */
class ChatHandler
{
    /** Chat mode ends after this long without a message, so a later reply cannot go to an old chat. */
    public const IDLE_MINUTES = 30;

    public function __construct(private readonly ChatService $chat, private readonly MatchService $matches) {}

    public function open(Context $ctx, DatingMatch $match, User $partner): void
    {
        // touch(): re-opening the same chat leaves the row unchanged, but must restart the idle timer.
        $ctx->setState('chat', 'active', ['match' => $match->public_id])->touch();
        $ctx->send($ctx->t('chat.opened', ['name' => Html::e($partner->profile->display_name)]), Keyboard::inline([
            [[$ctx->t('buttons.leave_chat'), 'chat:exit']],
        ]));
    }

    public function callback(Context $ctx, array $args): void
    {
        $action = $args[0] ?? '';

        if ($action === 'exit') {
            $ctx->clearState();
            $ctx->removeButtons();
            app(MenuHandler::class)->show($ctx, $ctx->t('chat.left'));

            return;
        }

        if ($action === 'open') {
            $match = $this->matches->findFor($ctx->user, (string) ($args[1] ?? ''));
            $partner = $match ? $this->chat->partner($ctx->user, $match) : null;
            if ($partner === null) {
                $ctx->answer($ctx->t('matches.unavailable'), true);

                return;
            }
            $this->open($ctx, $match, $partner);
        }
    }

    public function message(Context $ctx): void
    {
        $state = $ctx->state();
        $match = $this->matches->findFor($ctx->user, (string) ($state->data['match'] ?? ''));

        if ($match === null) {
            $ctx->clearState();
            app(MenuHandler::class)->show($ctx, $ctx->t('matches.unavailable'));

            return;
        }

        $partner = $this->chat->partner($ctx->user, $match);
        if ($partner === null) {
            $ctx->clearState();
            app(MenuHandler::class)->show($ctx, $ctx->t('matches.unavailable'));

            return;
        }
        $name = Html::e($partner->profile->display_name);

        if ($state->updated_at !== null && $state->updated_at->lt(now()->subMinutes(self::IDLE_MINUTES))) {
            $ctx->clearState();
            $ctx->send($ctx->t('chat.expired', ['name' => $name]), Keyboard::inline([
                [[$ctx->t('buttons.chat_with', ['name' => $partner->profile->display_name]), 'chat:open:'.$match->public_id]],
                [[$ctx->t('buttons.menu'), 'menu:main']],
            ]));

            return;
        }

        $text = $ctx->text();
        if ($text === null) {
            $ctx->send($ctx->t('chat.text_only'));

            return;
        }

        $result = $this->chat->send($ctx->user, $match, $text);
        $state->touch();

        if ($result === ChatService::NOT_ALLOWED) {
            $ctx->clearState();
            app(MenuHandler::class)->show($ctx, $ctx->t('matches.unavailable'));

            return;
        }

        $ctx->send(match ($result) {
            ChatService::SENT => $ctx->t('chat.sent', ['name' => $name]),
            ChatService::RATE_LIMITED => $ctx->t('chat.rate_limited'),
            default => $ctx->t('validation.'.$result, ['max' => config('lovmi.chat.message_max')]),
        });
    }
}
