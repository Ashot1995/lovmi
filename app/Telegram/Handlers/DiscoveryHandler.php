<?php

namespace App\Telegram\Handlers;

use App\Enums\UserStatus;
use App\Models\User;
use App\Services\BlockService;
use App\Services\DailyLikeAllowance;
use App\Services\DiscoveryService;
use App\Services\Eligibility;
use App\Services\LikeResult;
use App\Services\LikeService;
use App\Services\Metrics;
use App\Telegram\Context;
use App\Telegram\Keyboard;
use App\Telegram\ProfileCard;

class DiscoveryHandler
{
    public function __construct(
        private readonly DiscoveryService $discovery,
        private readonly LikeService $likes,
        private readonly DailyLikeAllowance $allowance,
        private readonly Eligibility $eligibility,
        private readonly BlockService $blocks,
        private readonly ProfileCard $card,
        private readonly Metrics $metrics,
    ) {}

    public function start(Context $ctx, ?string $argument = null): void
    {
        if ($ctx->user->status === UserStatus::Hidden) {
            $ctx->send($ctx->t('discovery.hidden'), Keyboard::inline([[[$ctx->t('buttons.show_profile'), 'acc:show']]]));

            return;
        }

        $moderation = $ctx->user->profile()->first()?->moderation_status?->value;
        if (! in_array($moderation, $this->eligibility->visibleModerationStatuses(), true)) {
            app(ProfileHandler::class)->show($ctx, $ctx->t('discovery.under_review'));

            return;
        }

        $this->showNext($ctx);
    }

    public function showNext(Context $ctx): void
    {
        $user = $ctx->user->load(['profile', 'preferences']);
        $next = $this->discovery->next($user);

        if ($next === null) {
            $ctx->clearState();
            $ctx->send($ctx->t('discovery.empty'), Keyboard::inline([
                [[$ctx->t('buttons.widen_distance'), 's:dist'], [$ctx->t('buttons.change_ages'), 's:age']],
                [[$ctx->t('buttons.edit_location'), 'p:e:location'], [$ctx->t('buttons.invite'), 'menu:invite']],
                [[$ctx->t('buttons.menu'), 'menu:main']],
            ]));

            return;
        }

        $profile = $next['profile'];
        $id = $profile->user->public_id;
        $limit = $this->allowance->limit();
        $footer = $ctx->t('likes.remaining', ['remaining' => $this->allowance->remaining($user), 'limit' => $limit]);

        $rows = [
            [[$ctx->t('buttons.like'), "d:like:{$id}"], [$ctx->t('buttons.skip'), "d:skip:{$id}"]],
            array_values(array_filter([
                $profile->photos->count() > 1 ? [$ctx->t('buttons.more_photos'), "d:photos:{$id}"] : null,
                [$ctx->t('buttons.report'), "d:report:{$id}"],
            ])),
            [[$ctx->t('buttons.menu'), 'menu:main']],
        ];

        $sent = $ctx->sendPhoto(
            $this->card->mainPhoto($profile),
            $this->card->caption($profile, $ctx->locale(), $next['distance_km'], $footer),
            Keyboard::inline($rows),
            ['protect_content' => true],
        );

        $this->discovery->recordImpression($profile);
        $this->metrics->increment('discovery_views');
        $ctx->setState('discovery', 'card', ['candidate' => $id, 'message_id' => $sent['message_id'] ?? null]);
    }

    public function callback(Context $ctx, array $args): void
    {
        $action = $args[0] ?? '';
        $publicId = $args[1] ?? '';
        $user = $ctx->user;

        if ($user->status !== UserStatus::Active) {
            $ctx->answer($ctx->t('discovery.hidden'), true);

            return;
        }
        if (! $this->eligibility->isDiscoverable($user->load('profile'))) {
            $ctx->answer($ctx->t('discovery.under_review'), true);
            $ctx->removeButtons();
            $ctx->clearState();

            return;
        }

        $target = $publicId !== '' ? User::query()->with('profile.photos')->where('public_id', $publicId)->where('status', '!=', 'deleted')->first() : null;
        // Only the card the member is looking at moves the queue forward; stale buttons never do.
        $isCurrent = ($ctx->state()?->flow === 'discovery') && ($ctx->state()->data['candidate'] ?? null) === $publicId;

        if ($target === null || $target->id === $user->id) {
            $ctx->answer($ctx->t('errors.profile_unavailable'), true);
            $ctx->removeButtons();
            if ($isCurrent) {
                $this->showNext($ctx);
            }

            return;
        }

        switch ($action) {
            case 'like':
                $result = $this->likes->like($user, $target);

                if ($result->status === LikeResult::LIMIT_REACHED) {
                    $ctx->answer($ctx->t('likes.limit_short', ['limit' => $result->limit]), true);
                    $ctx->send($ctx->t('likes.limit_reached', ['limit' => $result->limit]));

                    return; // The card stays so it can still be skipped.
                }

                $ctx->answer(match ($result->status) {
                    LikeResult::CREATED => $ctx->t('likes.sent', ['remaining' => $result->remaining, 'limit' => $result->limit]),
                    LikeResult::DUPLICATE => $ctx->t('likes.already'),
                    default => $ctx->t('errors.profile_unavailable'),
                });
                $ctx->removeButtons();
                if ($isCurrent) {
                    $this->showNext($ctx);
                }

                return;

            case 'skip':
                $this->discovery->skip($user, $target);
                $ctx->answer();
                $ctx->removeButtons();
                if ($isCurrent) {
                    $this->showNext($ctx);
                }

                return;

            case 'photos':
                if (! $this->eligibility->isDiscoverable($target) || $this->blocks->existsBetween($user->id, $target->id)) {
                    $ctx->answer($ctx->t('errors.profile_unavailable'), true);

                    return;
                }
                $extra = $target->profile->photos->skip(1)->pluck('telegram_file_id')->values()->all();
                if ($extra === []) {
                    $ctx->answer($ctx->t('discovery.no_more_photos'));

                    return;
                }
                $ctx->answer();
                $ctx->sendAlbum($extra, ['protect_content' => true]);

                return;

            case 'report':
                app(SafetyHandler::class)->begin($ctx, $target, 'discovery');

                return;
        }
    }
}
