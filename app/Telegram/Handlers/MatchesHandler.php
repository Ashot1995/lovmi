<?php

namespace App\Telegram\Handlers;

use App\Models\DatingMatch;
use App\Models\User;
use App\Services\BlockService;
use App\Services\ChatService;
use App\Services\MatchService;
use App\Support\Html;
use App\Telegram\Context;
use App\Telegram\Keyboard;
use App\Telegram\ProfileCard;

class MatchesHandler
{
    private const PER_PAGE = 8;

    public function __construct(
        private readonly MatchService $matches,
        private readonly ChatService $chat,
        private readonly BlockService $blocks,
        private readonly ProfileCard $card,
    ) {}

    public function list(Context $ctx, mixed $page = 0): void
    {
        $page = max(0, (int) $page);
        $user = $ctx->user;

        $matches = $this->matches->activeFor($user)->orderByDesc('id')
            ->offset($page * self::PER_PAGE)->limit(self::PER_PAGE + 1)->get();
        $hasMore = $matches->count() > self::PER_PAGE;
        $matches = $matches->take(self::PER_PAGE);

        if ($matches->isEmpty() && $page === 0) {
            $ctx->send($ctx->t('matches.empty'), Keyboard::inline([[[$ctx->t('buttons.keep_browsing'), 'menu:search']]]));

            return;
        }

        // One query for all partners on the page.
        $partners = User::query()->with('profile')
            ->whereIn('id', $matches->map(fn (DatingMatch $match) => $match->otherUserId($user)))->get()->keyBy('id');

        $rows = [];
        foreach ($matches as $match) {
            $profile = $partners->get($match->otherUserId($user))?->profile;
            if ($profile) {
                $rows[] = [[$profile->display_name.', '.$profile->age(), 'm:view:'.$match->public_id]];
            }
        }
        $nav = [];
        if ($page > 0) {
            $nav[] = ['◀️', 'm:list:'.($page - 1)];
        }
        if ($hasMore) {
            $nav[] = ['▶️', 'm:list:'.($page + 1)];
        }
        $rows[] = $nav;
        $rows[] = [[$ctx->t('buttons.menu'), 'menu:main']];

        $ctx->send($ctx->t('matches.title'), Keyboard::inline($rows));
    }

    public function callback(Context $ctx, array $args): void
    {
        $action = $args[0] ?? '';
        $user = $ctx->user;

        if ($action === 'list') {
            $ctx->clearState();
            $this->list($ctx, $args[1] ?? 0);

            return;
        }

        // Ownership check: the match must be active and the member must be one of its two sides.
        $match = $this->matches->findFor($user, (string) ($args[1] ?? ''));
        $partner = $match ? $this->chat->partner($user, $match) : null;
        if ($match === null || $partner === null) {
            $ctx->answer($ctx->t('matches.unavailable'), true);
            $ctx->removeButtons();

            return;
        }

        $id = $match->public_id;
        $name = Html::e($partner->profile->display_name);
        $confirm = fn (string $text, string $yes) => $ctx->send($text, Keyboard::inline([
            [[$ctx->t('buttons.yes'), "m:{$yes}:{$id}"], [$ctx->t('buttons.no'), "m:view:{$id}"]],
        ]));

        switch ($action) {
            case 'view':
                $ctx->clearState();
                $profile = $partner->profile->load(['photos', 'city']);
                $ctx->sendPhoto($this->card->mainPhoto($profile), $this->card->caption($profile, $ctx->locale(), null, $ctx->t('matches.card_footer')), Keyboard::inline([
                    [[$ctx->t('buttons.chat'), "m:chat:{$id}"]],
                    array_values(array_filter([
                        $profile->photos->count() > 1 ? [$ctx->t('buttons.more_photos'), "m:photos:{$id}"] : null,
                        [$ctx->t('buttons.share_contact'), "m:share:{$id}"],
                    ])),
                    [[$ctx->t('buttons.unmatch'), "m:unmatch:{$id}"], [$ctx->t('buttons.block'), "m:block:{$id}"]],
                    [[$ctx->t('buttons.report'), "m:report:{$id}"], [$ctx->t('buttons.back'), 'm:list:0']],
                ]), ['protect_content' => true]);

                return;

            case 'photos':
                $extra = $partner->profile->photos()->get()->skip(1)->pluck('telegram_file_id')->values()->all();
                if ($extra !== []) {
                    $ctx->sendAlbum($extra, ['protect_content' => true]);
                }

                return;

            case 'chat':
                app(ChatHandler::class)->open($ctx, $match, $partner);

                return;

            case 'share':
                if (blank($user->telegram_username)) {
                    $ctx->send($ctx->t('chat.no_username'));

                    return;
                }
                $confirm($ctx->t('chat.share_confirm', ['name' => $name, 'username' => Html::e($user->telegram_username)]), 'share_yes');

                return;

            case 'share_yes':
                $ctx->removeButtons();
                $result = $this->chat->shareContact($user, $match);
                $ctx->send($ctx->t($result === ChatService::SENT ? 'chat.shared' : ($result === 'no_username' ? 'chat.no_username' : 'matches.unavailable'), ['name' => $name]));

                return;

            case 'unmatch':
                $confirm($ctx->t('matches.unmatch_confirm', ['name' => $name]), 'unmatch_yes');

                return;

            case 'unmatch_yes':
                $ctx->removeButtons();
                $this->matches->end($match, $user, 'unmatch');
                $ctx->clearState();
                $ctx->send($ctx->t('matches.unmatched', ['name' => $name]));

                return;

            case 'block':
                $confirm($ctx->t('safety.block_confirm', ['name' => $name]), 'block_yes');

                return;

            case 'block_yes':
                $ctx->removeButtons();
                $this->blocks->block($user, $partner);
                $ctx->clearState();
                $ctx->send($ctx->t('safety.blocked'));

                return;

            case 'report':
                app(SafetyHandler::class)->begin($ctx, $partner, 'match');

                return;
        }
    }
}
