<?php

namespace App\Telegram\Handlers;

use App\Services\AccountDeletionService;
use App\Services\DataExportService;
use App\Services\ProfileService;
use App\Telegram\Context;
use App\Telegram\Keyboard;
use Illuminate\Support\Facades\RateLimiter;

class AccountHandler
{
    public function __construct(
        private readonly AccountDeletionService $deletion,
        private readonly DataExportService $exports,
        private readonly ProfileService $profiles,
    ) {}

    public function confirmDelete(Context $ctx, ?string $argument = null): void
    {
        // Remember an unfinished flow (e.g. registration) so "keep my account" can return to it.
        $previous = $ctx->state();
        $resume = $previous && $previous->flow !== 'account'
            ? ['flow' => $previous->flow, 'step' => $previous->step, 'data' => $previous->data]
            : ($previous?->data['resume'] ?? null);
        $ctx->setState('account', 'delete_confirm', array_filter(['at' => now()->timestamp, 'resume' => $resume]));
        $ctx->send($ctx->t('account.delete_confirm'), Keyboard::inline([
            [[$ctx->t('buttons.delete_yes'), 'acc:delete_yes']],
            [[$ctx->t('buttons.delete_no'), 'acc:keep']],
        ]));
    }

    public function callback(Context $ctx, array $args): void
    {
        $user = $ctx->user;

        switch ($args[0] ?? '') {
            case 'delete':
                $this->confirmDelete($ctx);

                return;

            case 'delete_yes':
                $ctx->removeButtons();
                // An old "Yes, delete" button in the chat history must not delete the account months later.
                $state = $ctx->state();
                if ($state?->flow !== 'account' || (int) ($state->data['at'] ?? 0) < now()->subMinutes(10)->timestamp) {
                    $ctx->send($ctx->t('account.delete_expired'));

                    return;
                }
                $locale = $ctx->locale();
                $this->deletion->delete($user);
                // The account row is anonymous now; answer with the locale captured beforehand.
                $ctx->tg->sendMessage($ctx->chatId, __('bot.account.deleted', [], $locale), Keyboard::remove());

                return;

            case 'keep':
                $resume = $ctx->state()?->flow === 'account' ? ($ctx->state()->data['resume'] ?? null) : null;
                is_array($resume) && isset($resume['flow'], $resume['step'])
                    ? $ctx->setState($resume['flow'], $resume['step'], (array) ($resume['data'] ?? []))
                    : $ctx->clearState();
                $ctx->removeButtons();
                $ctx->send($ctx->t('account.delete_cancelled'));

                return;
        }

        // Data export: also for suspended or banned members (it is their data).
        if (($args[0] ?? '') === 'export' && ($user->isMember() || $user->isRestricted())) {
            $this->export($ctx);

            return;
        }

        // Everything below is for registered members who are not restricted.
        if (! $user->isMember()) {
            $ctx->answer($ctx->t('errors.finish_registration'), true);

            return;
        }

        switch ($args[0] ?? '') {
            case 'hide':
                $this->profiles->hide($user);
                $ctx->removeButtons();
                app(MenuHandler::class)->show($ctx, $ctx->t('account.hidden'));

                return;

            case 'show':
                $this->profiles->show($user);
                $ctx->removeButtons();
                app(MenuHandler::class)->show($ctx, $ctx->t('account.shown'));

                return;

        }
    }

    private function export(Context $ctx): void
    {
        $user = $ctx->user;
        if (RateLimiter::tooManyAttempts('export:'.$user->id, 2)) {
            $ctx->answer($ctx->t('account.export_limit'), true);

            return;
        }
        RateLimiter::hit('export:'.$user->id, 3600);
        $json = json_encode($this->exports->export($user), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $ctx->tg->sendDocument($ctx->chatId, 'lovmi-data-'.now()->format('Y-m-d').'.json', $json, $ctx->t('account.export_caption'));
    }
}
