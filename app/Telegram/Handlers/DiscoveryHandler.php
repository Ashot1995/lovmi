<?php

namespace App\Telegram\Handlers;

use App\Enums\UserStatus;
use App\Models\Profile;
use App\Models\User;
use App\Monetization\AdService;
use App\Monetization\Balances;
use App\Monetization\Features;
use App\Monetization\Membership;
use App\Monetization\UndoService;
use App\Services\BlockService;
use App\Services\DailyLikeAllowance;
use App\Services\DiscoveryService;
use App\Services\Eligibility;
use App\Services\LikeResult;
use App\Services\LikeService;
use App\Services\Metrics;
use App\Telegram\Context;
use App\Telegram\Keyboard;
use App\Telegram\PhotoBrowser;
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

        if (app(ContactHandler::class)->gate($ctx)) {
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

        $this->renderCard($ctx, $user, $next['profile'], $next['distance_km']);
    }

    /** Sends one discovery card (also used to bring back a profile after "undo"). */
    private function renderCard(Context $ctx, User $user, Profile $profile, ?float $distanceKm): void
    {
        $id = $profile->user->public_id;
        $limit = $this->allowance->limit();
        $premium = app(Membership::class)->isPremium($user);
        $footer = $premium
            ? $ctx->t('likes.unlimited')
            : $ctx->t('likes.remaining', ['remaining' => $this->allowance->remaining($user), 'limit' => $limit]);

        $features = app(Features::class);
        $rows = [
            // ⬅️ Previous · 1/3 · Next ➡️ (only with two or more photos): changes the photo on this card.
            PhotoBrowser::row($ctx, "d:pv:{$id}", $profile->photos->count()),
            [[$ctx->t('buttons.like'), "d:like:{$id}"], [$ctx->t('buttons.skip'), "d:skip:{$id}"]],
            array_values(array_filter([
                // Also when the feature is off: Super Likes already bought stay usable.
                $features->isOn('super_like') || app(Balances::class)->get($user->identity_hash, 'super_likes') > 0
                    ? [$ctx->t('buttons.super_like'), "d:super:{$id}"] : null,
                app(UndoService::class)->available($user) ? [$ctx->t('buttons.undo'), 'd:undo'] : null,
            ])),
            [[$ctx->t('buttons.report'), "d:report:{$id}"]],
            [[$ctx->t('buttons.menu'), 'menu:main']],
        ];

        $sent = $ctx->sendCard(
            $this->card->mainPhoto($profile),
            $this->card->caption($profile, $ctx->locale(), $distanceKm, $footer),
            Keyboard::inline($rows),
            ['protect_content' => true],
        );

        $this->discovery->recordImpression($profile);
        $this->metrics->increment('discovery_views');
        $ctx->setState('discovery', 'card', ['candidate' => $id, 'message_id' => $sent['message_id'] ?? null]);

        // Sponsored placement after every N viewed profiles (never for Premium).
        if ($ad = app(AdService::class)->afterProfileView($user)) {
            app(AdHandler::class)->render($ctx, $ad['campaign'], $ad['impression']);
        }
    }

    public function callback(Context $ctx, array $args): void
    {
        $action = $args[0] ?? '';
        $publicId = $args[1] ?? '';
        $user = $ctx->user;

        // Reporting is always possible, even when the member's own profile is hidden or under review.
        if ($action === 'report') {
            $target = User::query()->where('public_id', $publicId)->where('status', '!=', 'deleted')->first();
            $target ? app(SafetyHandler::class)->begin($ctx, $target, 'discovery') : $ctx->answer($ctx->t('errors.profile_unavailable'), true);

            return;
        }

        if ($user->status !== UserStatus::Active) {
            $ctx->answer($ctx->t('discovery.hidden'), true);

            return;
        }
        if (! $this->eligibility->isDiscoverable($user->load('profile'))) {
            // Missing consent or contact: show the contact step instead of a "under review" alert.
            if ($user->isActive() && app(ContactHandler::class)->gate($ctx)) {
                $ctx->answer();
                $ctx->removeButtons();
                $ctx->clearState();

                return;
            }
            $ctx->answer($ctx->t('discovery.under_review'), true);
            $ctx->removeButtons();
            $ctx->clearState();

            return;
        }

        if ($action === 'undo') {
            $this->undo($ctx);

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

                if ($result->status === LikeResult::SAFETY_LIMIT) {
                    $ctx->answer($ctx->t('likes.safety_limit'), true);

                    return;
                }

                $ctx->answer($this->likeAnswer($ctx, $result));
                $ctx->removeButtons();
                if ($isCurrent) {
                    $this->showNext($ctx);
                }

                return;

            case 'super':
                $result = $this->likes->superLike($user, $target);
                if ($result->status === LikeResult::NO_SUPER_LIKES) {
                    $ctx->answer($ctx->t('likes.no_super'), true);
                    $ctx->send($ctx->t('likes.no_super_long'), Keyboard::inline([[[$ctx->t('buttons.premium'), 'pm:main']]]));

                    return; // The card stays.
                }
                $ctx->answer($result->created() ? $ctx->t('likes.super_sent') : $this->likeAnswer($ctx, $result));
                $ctx->removeButtons();
                if ($isCurrent) {
                    $this->showNext($ctx);
                }

                return;

            case 'skip':
                $this->discovery->skip($user, $target, undoable: true);
                $ctx->answer();
                $ctx->removeButtons();
                if ($isCurrent) {
                    $this->showNext($ctx);
                }

                return;

            case 'pv':
                if (! $this->eligibility->isDiscoverable($target) || $this->blocks->existsBetween($user->id, $target->id)) {
                    $ctx->answer($ctx->t('errors.profile_unavailable'), true);

                    return;
                }
                app(PhotoBrowser::class)->navigate($ctx, $target->profile, (int) ($args[2] ?? 0), "d:pv:{$publicId}");

                return;

            case 'photos': // buttons on cards sent before in-card browsing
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

    private function likeAnswer(Context $ctx, LikeResult $result): string
    {
        return match (true) {
            $result->status === LikeResult::DUPLICATE => $ctx->t('likes.already'),
            ! $result->created() => $ctx->t('errors.profile_unavailable'),
            $result->unlimited => $ctx->t('likes.sent_unlimited'),
            $result->source === 'extra' => $ctx->t('likes.sent_extra', ['balance' => app(Balances::class)->get($ctx->user->identity_hash, 'extra_likes')]),
            default => $ctx->t('likes.sent', ['remaining' => $result->remaining, 'limit' => $result->limit]),
        };
    }

    private function undo(Context $ctx): void
    {
        [$status, $target] = app(UndoService::class)->undo($ctx->user);
        if ($status !== 'ok') {
            $ctx->answer($ctx->t('undo.'.$status), true);
            if ($status === 'not_allowed') {
                $ctx->send($ctx->t('undo.premium_only'), Keyboard::inline([[[$ctx->t('buttons.premium'), 'pm:main']]]));
            }

            return;
        }
        $ctx->answer($ctx->t('undo.ok'));
        $ctx->removeButtons();
        $target->load(['profile.photos', 'profile.city', 'preferences']);
        $distance = null; // the distance is recomputed on the next regular card; not shown for a restored one
        $this->renderCard($ctx, $ctx->user->fresh(['profile', 'preferences']), $target->profile, $distance);
    }
}
