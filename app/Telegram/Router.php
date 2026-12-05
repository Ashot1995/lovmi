<?php

namespace App\Telegram;

use App\Services\ModerationService;
use App\Services\Reengagement;
use App\Telegram\Handlers\AccountHandler;
use App\Telegram\Handlers\AdHandler;
use App\Telegram\Handlers\ContactHandler;
use App\Telegram\Handlers\DiscoveryHandler;
use App\Telegram\Handlers\InfoHandler;
use App\Telegram\Handlers\LanguageHandler;
use App\Telegram\Handlers\LikesHandler;
use App\Telegram\Handlers\MatchesHandler;
use App\Telegram\Handlers\MenuHandler;
use App\Telegram\Handlers\PremiumHandler;
use App\Telegram\Handlers\ProfileHandler;
use App\Telegram\Handlers\RegistrationFlow;
use App\Telegram\Handlers\SafetyHandler;
use App\Telegram\Handlers\SettingsHandler;
use App\Telegram\Handlers\StartHandler;

class Router
{
    /** Commands registered with Telegram via setMyCommands, in menu order. */
    public const COMMANDS = ['start', 'search', 'likes', 'matches', 'profile', 'premium', 'settings', 'language', 'invite', 'help', 'privacy', 'terms', 'paysupport', 'report', 'delete', 'cancel'];

    /** command => [handler, method, members only] */
    private const COMMAND_MAP = [
        'start' => [StartHandler::class, 'start', false],
        'help' => [InfoHandler::class, 'help', false],
        'privacy' => [InfoHandler::class, 'privacy', false],
        'terms' => [InfoHandler::class, 'terms', false],
        'language' => [LanguageHandler::class, 'show', false],
        'delete' => [AccountHandler::class, 'confirmDelete', false],
        'profile' => [ProfileHandler::class, 'show', true],
        'search' => [DiscoveryHandler::class, 'start', true],
        'matches' => [MatchesHandler::class, 'list', true],
        'likes' => [LikesHandler::class, 'start', true],
        'settings' => [SettingsHandler::class, 'show', true],
        'invite' => [MenuHandler::class, 'invite', true],
        'report' => [SafetyHandler::class, 'general', true],
        'premium' => [PremiumHandler::class, 'show', true],
        // Required by Telegram for bots that accept Stars; also reachable for restricted members.
        'paysupport' => [PremiumHandler::class, 'support', false],
    ];

    /** callback prefix => [handler, members only] */
    private const CALLBACK_MAP = [
        'lang' => [LanguageHandler::class, false],
        'reg' => [RegistrationFlow::class, false],
        'info' => [InfoHandler::class, false],
        'acc' => [AccountHandler::class, false],
        'ap' => [SafetyHandler::class, false],
        'menu' => [MenuHandler::class, true],
        'd' => [DiscoveryHandler::class, true],
        'l' => [LikesHandler::class, true],
        'm' => [MatchesHandler::class, true],
        'p' => [ProfileHandler::class, true],
        's' => [SettingsHandler::class, true],
        'r' => [SafetyHandler::class, true],
        'pm' => [PremiumHandler::class, true],
        'tg' => [ContactHandler::class, true],
        'ad' => [AdHandler::class, true],
    ];

    /** Commands that never disturb an unfinished conversation. */
    private const NEUTRAL = ['help', 'privacy', 'terms', 'paysupport'];

    /** Still available to locked or restricted accounts. */
    private const ALWAYS_ALLOWED = ['help', 'privacy', 'terms', 'delete', 'paysupport'];

    public function __construct(private readonly ModerationService $moderation) {}

    public function dispatch(Context $ctx): void
    {
        if ($this->moderation->expireSuspension($ctx->user)) {
            $ctx->user->refresh();
        }

        [$command, $argument] = $this->parseCommand($ctx->text());
        [$prefix, $args] = $this->parseCallback($ctx->callback['data'] ?? null);
        $user = $ctx->user;

        // A label button (the "1/3" photo counter): nothing to do, for everyone.
        if (($ctx->callback['data'] ?? null) === 'noop') {
            $ctx->answer();

            return;
        }

        if ($user->isRestricted() || $user->underage_locked_at !== null) {
            $this->limited($ctx, $command, $prefix, $args);

            return;
        }

        // A re-engagement or like-notification button: the tap is counted once, then it opens its target.
        if ($prefix === 're') {
            $target = app(Reengagement::class)->click($user, (int) ($args[0] ?? 0));
            $ctx->answer();
            if (! $user->isMember()) {
                app(StartHandler::class)->start($ctx, null);

                return;
            }
            $ctx->clearState();
            $target === 'likes' ? app(LikesHandler::class)->start($ctx) : app(DiscoveryHandler::class)->start($ctx);

            return;
        }

        if ($prefix !== null) {
            $route = self::CALLBACK_MAP[$prefix] ?? null;
            if ($route === null) {
                $ctx->answer();

                return;
            }
            if ($route[1] && ! $user->isMember()) {
                $ctx->answer($ctx->t('errors.finish_registration'), true);

                return;
            }
            app($route[0])->callback($ctx, $args);
            $ctx->answer();

            return;
        }

        if ($command === 'cancel') {
            $this->cancel($ctx);

            return;
        }

        // ❤️ 💌 👎 💤 on the browsing keyboard: act on the profile currently shown.
        if ($command === null && $user->isMember() && ($browse = DiscoveryHandler::browseAction($ctx->text())) !== null) {
            if ($ctx->state()?->flow !== 'discovery') {
                $ctx->clearState();
            }
            app(DiscoveryHandler::class)->browse($ctx, $browse);

            return;
        }

        $menuAction = $command === null && $user->isMember() && $ctx->text() !== null ? app(MenuHandler::class)->actionForLabel($ctx->text()) : null;
        $command ??= $menuAction;

        if ($command !== null) {
            $route = self::COMMAND_MAP[$command] ?? null;
            if ($route === null) {
                $ctx->send($ctx->t('errors.unknown_command'));

                return;
            }
            if ($route[2] && ! $user->isMember()) {
                app(StartHandler::class)->start($ctx, null);

                return;
            }
            // Leaving a member flow (edit, report, …) by choosing something else ends that flow.
            if ($user->isMember() && ! in_array($command, self::NEUTRAL, true)) {
                $ctx->clearState();
            }
            app($route[0])->{$route[1]}($ctx, $argument);

            return;
        }

        // The rest of an album that was closed (Done, Skip, or a replacement that takes one photo) is ignored
        // quietly, whatever step the member is at now.
        if (RegistrationFlow::isIgnoredAlbumPhoto($ctx)) {
            return;
        }

        $state = $ctx->state();
        if ($state !== null) {
            match ($state->flow) {
                'registration', 'edit' => app(RegistrationFlow::class)->message($ctx),
                'report' => app(SafetyHandler::class)->message($ctx),
                'appeal' => app(SafetyHandler::class)->appealMessage($ctx),
                'settings' => app(SettingsHandler::class)->message($ctx),
                'discovery' => $user->isMember() ? app(DiscoveryHandler::class)->message($ctx) : null,
                default => null,
            };
            if (in_array($state->flow, ['registration', 'edit', 'report', 'appeal', 'settings'], true)
                || ($state->flow === 'discovery' && $user->isMember())) {
                return;
            }
        }

        if ($user->isMember()) {
            app(MenuHandler::class)->show($ctx, $ctx->t('errors.not_understood'));
        } else {
            app(StartHandler::class)->start($ctx, null);
        }
    }

    /** Banned, suspended or age-locked accounts: legal texts, deletion and appeals only. */
    private function limited(Context $ctx, ?string $command, ?string $prefix, array $args): void
    {
        $user = $ctx->user;

        if ($command !== null && in_array($command, self::ALWAYS_ALLOWED, true)) {
            $route = self::COMMAND_MAP[$command];
            app($route[0])->{$route[1]}($ctx, null);

            return;
        }
        if (in_array($prefix, ['acc', 'info'], true) || ($prefix === 'ap' && $user->isRestricted())) {
            app(self::CALLBACK_MAP[$prefix][0])->callback($ctx, $args);
            $ctx->answer();

            return;
        }
        if ($command === 'cancel') {
            $ctx->clearState();
            app(SafetyHandler::class)->restrictionNotice($ctx);

            return;
        }
        // A leftover main-menu button is not an appeal text.
        if ($prefix === null && $command === null && $user->isRestricted() && $ctx->state()?->flow === 'appeal'
            && ($ctx->text() === null || app(MenuHandler::class)->actionForLabel($ctx->text()) === null)) {
            app(SafetyHandler::class)->appealMessage($ctx);

            return;
        }

        $ctx->answer();
        app(SafetyHandler::class)->restrictionNotice($ctx);
    }

    private function cancel(Context $ctx): void
    {
        $state = $ctx->state();

        if (! $ctx->user->isMember()) {
            // Registration progress is kept so it can be resumed.
            $ctx->send($ctx->t($state ? 'registration.paused' : 'errors.nothing_to_cancel'));

            return;
        }

        $ctx->clearState();
        app(MenuHandler::class)->show($ctx, $ctx->t($state ? 'common.cancelled' : 'errors.nothing_to_cancel'));
    }

    /** @return array{0: string|null, 1: string|null} */
    private function parseCommand(?string $text): array
    {
        if ($text === null || ! preg_match('~^/([A-Za-z0-9_]{1,32})(?:@([A-Za-z0-9_]+))?(?:\s+(.*))?$~su', $text, $m)) {
            return [null, null];
        }
        if (! empty($m[2]) && strcasecmp($m[2], (string) config('telegram.bot_username')) !== 0) {
            return [null, null];
        }

        return [strtolower($m[1]), isset($m[3]) ? trim($m[3]) : null];
    }

    /** @return array{0: string|null, 1: list<string>} */
    private function parseCallback(?string $data): array
    {
        if ($data === null || ! preg_match('~^[A-Za-z0-9_:.\-]{1,64}$~', $data)) {
            return [$data === null ? null : '', []];
        }
        $parts = explode(':', $data);

        return [array_shift($parts), $parts];
    }
}
