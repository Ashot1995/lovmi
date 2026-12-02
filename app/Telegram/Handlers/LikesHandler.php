<?php

namespace App\Telegram\Handlers;

use App\Enums\UserStatus;
use App\Models\User;
use App\Monetization\Balances;
use App\Monetization\Features;
use App\Monetization\Membership;
use App\Services\BlockService;
use App\Services\DailyLikeAllowance;
use App\Services\DiscoveryService;
use App\Services\Eligibility;
use App\Services\LikeResult;
use App\Services\LikeService;
use App\Support\Html;
use App\Telegram\Context;
use App\Telegram\Keyboard;
use App\Telegram\PhotoBrowser;
use App\Telegram\ProfileCard;

/** "Who liked me" — free for everyone. */
class LikesHandler
{
    public function __construct(
        private readonly DiscoveryService $discovery,
        private readonly LikeService $likes,
        private readonly DailyLikeAllowance $allowance,
        private readonly BlockService $blocks,
        private readonly ProfileCard $card,
    ) {}

    /** Who may open the list: everyone, Premium only, or nobody (Features "who_liked_me"). */
    private function access(Context $ctx): string
    {
        $features = app(Features::class);
        $mode = $features->mode('who_liked_me');

        return match (true) {
            $mode === 'disabled' => 'disabled',
            $features->includedFor('who_liked_me', $ctx->user) => 'full',
            default => 'count_only',
        };
    }

    public function start(Context $ctx, ?string $argument = null): void
    {
        $user = $ctx->user->load(['profile', 'preferences']);
        $access = $this->access($ctx);
        if ($access === 'disabled') {
            $ctx->send($ctx->t('received.disabled'));

            return;
        }
        // Before any offer (also Premium-only mode, so nobody is sold a list they cannot open), and also
        // for hidden members: hiding the profile must not open
        // the list while it is under review.
        if (! $this->mayBrowse($user)) {
            $ctx->clearState();
            if (app(ContactHandler::class)->gate($ctx)) {
                return;
            }
            app(ProfileHandler::class)->show($ctx, $ctx->t('discovery.under_review'));

            return;
        }
        if ($access === 'count_only') {
            // Free members in Premium-only mode: the real number, no profile data, an honest upgrade offer.
            $count = $this->discovery->receivedLikes($user)->count();
            $ctx->clearState();
            if ($count === 0) {
                $ctx->send($ctx->t('received.empty'), Keyboard::inline([[[$ctx->t('buttons.keep_browsing'), 'menu:search']]]));

                return;
            }
            app(PremiumHandler::class)->offer($ctx, $ctx->t('offer.likes', ['count' => $count]));

            return;
        }
        $query = $this->discovery->receivedLikes($user);
        $count = (clone $query)->count();
        $like = $query->with(['liker.profile.photos', 'liker.profile.city', 'liker.preferences'])->first();

        if ($like === null) {
            $ctx->clearState();
            $ctx->send($ctx->t('received.empty'), Keyboard::inline([[[$ctx->t('buttons.keep_browsing'), 'menu:search']]]));

            return;
        }

        $profile = $like->liker->profile;
        $id = $like->liker->public_id;
        $limit = $this->allowance->limit();
        $footer = ($like->is_super ? $ctx->t('received.super_badge')."\n" : '')
            .($like->message !== null ? $ctx->t('notify.they_wrote', ['message' => Html::e($like->message)])."\n" : '')
            .$ctx->t('received.footer', ['count' => $count])."\n"
            .(app(Membership::class)->isPremium($user)
                ? $ctx->t('likes.unlimited')
                : $ctx->t('likes.remaining', ['remaining' => $this->allowance->remaining($user), 'limit' => $limit]));

        $ctx->sendCard($this->card->mainPhoto($profile), $this->card->fittedCaption($profile, $ctx->locale(), null, $footer), Keyboard::inline([
            PhotoBrowser::row($ctx, "l:pv:{$id}", $profile->photos->count()),
            [[$ctx->t('buttons.like_back'), "l:like:{$id}"], [$ctx->t('buttons.skip'), "l:skip:{$id}"]],
            [[$ctx->t('buttons.block'), "l:block:{$id}"], [$ctx->t('buttons.report'), "l:report:{$id}"]],
            [[$ctx->t('buttons.menu'), 'menu:main']],
        ]), ['protect_content' => true]);

        $ctx->setState('likes', 'card', ['candidate' => $id]);
    }

    public function callback(Context $ctx, array $args): void
    {
        $action = $args[0] ?? '';
        $publicId = $args[1] ?? '';
        $user = $ctx->user;

        // Members whose own profile is not visible (under review, rejected, no contact) may still block
        // or report from an old card, but not browse likers' cards or photos.
        if (! in_array($action, ['block', 'report'], true) && ! $this->mayBrowse($user)) {
            $ctx->answer($ctx->t('discovery.under_review'), true);
            $ctx->removeButtons();

            return;
        }
        // The list is the only way to reach these profiles: the same access rule applies to every button
        // that shows or answers a liker. Block and Report stay possible on an old card (safety is never
        // behind a paywall); they still require a pending like below.
        $access = $this->access($ctx);
        // 💌 A like with a personal message was sent to be read and answered: the sender chose to show who they
        // are, so its own buttons work for everyone (plain likes keep the Premium rule).
        $messageLike = $publicId !== '' && $this->discovery->receivedLikes($user)->whereNotNull('message')
            ->whereHas('liker', fn ($q) => $q->where('public_id', $publicId))->exists();
        if ($access !== 'full' && ! $messageLike && ! in_array($action, ['block', 'report'], true)) {
            $ctx->answer($ctx->t($access === 'disabled' ? 'received.disabled' : 'received.premium_only'), true);
            $ctx->removeButtons();
            if ($access === 'count_only') {
                $count = $this->discovery->receivedLikes($user)->count();
                $count > 0
                    ? app(PremiumHandler::class)->offer($ctx, $ctx->t('offer.likes', ['count' => $count]))
                    : $ctx->send($ctx->t('received.empty'), Keyboard::inline([[[$ctx->t('buttons.keep_browsing'), 'menu:search']]]));
            }

            return;
        }

        // The person must really have a pending like for this member: no arbitrary profile access.
        $target = User::query()->with('profile.photos')->where('public_id', $publicId)->first();
        $pending = $target !== null && $this->discovery->receivedLikes($user)->where('liker_id', $target->id)->exists();
        $isCurrent = ($ctx->state()?->flow === 'likes') && ($ctx->state()->data['candidate'] ?? null) === $publicId;

        // Reporting someone who wrote to the member stays possible after the like is gone (e.g. blocked first):
        // a report needs no pending like, only a real account that liked this member.
        if (! $pending && $action === 'report' && $target !== null && $target->id !== $user->id
            && $target->status->value !== 'deleted') {
            app(SafetyHandler::class)->begin($ctx, $target, 'likes');

            return;
        }
        if (! $pending) {
            $ctx->answer($ctx->t('errors.profile_unavailable'), true);
            $ctx->removeButtons();
            if ($isCurrent) {
                $this->start($ctx);
            }

            return;
        }

        switch ($action) {
            case 'like':
                if ($user->status !== UserStatus::Active) {
                    $ctx->answer($ctx->t('discovery.hidden'), true);

                    return;
                }
                $result = $this->likes->like($user, $target);
                if ($result->status === LikeResult::LIMIT_REACHED) {
                    $ctx->answer($ctx->t('likes.limit_short', ['limit' => $result->limit]), true);
                    $ctx->send($ctx->t('likes.limit_reached', ['limit' => $result->limit]));

                    return;
                }
                if ($result->status === LikeResult::SAFETY_LIMIT) {
                    $ctx->answer($ctx->t('likes.safety_limit'), true);

                    return;
                }
                $ctx->answer(match (true) {
                    ! $result->created() => $ctx->t('errors.profile_unavailable'),
                    $result->unlimited => $ctx->t('likes.sent_unlimited'),
                    $result->source === 'extra' => $ctx->t('likes.sent_extra', ['balance' => app(Balances::class)->get($user->identity_hash, 'extra_likes')]),
                    default => $ctx->t('likes.sent', ['remaining' => $result->remaining, 'limit' => $result->limit]),
                });
                break;

            case 'skip':
                $this->discovery->dismissLike($user, $target);
                $ctx->answer();
                break;

            case 'block':
                $this->blocks->block($user, $target);
                $ctx->answer($ctx->t('safety.blocked'), true);
                break;

            case 'pv':
                app(PhotoBrowser::class)->navigate($ctx, $target->profile, (int) ($args[2] ?? 0), "l:pv:{$publicId}");

                return;

            case 'photos': // buttons on cards sent before in-card browsing
                $extra = $target->profile->photos->take((int) config('lovmi.profile.max_photos'))->skip(1)->pluck('telegram_file_id')->values()->all();
                $ctx->answer($extra === [] ? $ctx->t('discovery.no_more_photos') : null);
                if ($extra !== []) {
                    $ctx->sendAlbum($extra, ['protect_content' => true]);
                }

                return;

            case 'report':
                app(SafetyHandler::class)->begin($ctx, $target, 'likes');

                return;

            default:
                return;
        }

        $ctx->removeButtons();
        if ($isCurrent) {
            $this->start($ctx);
        }
    }

    /** Who may browse received likes: a member whose profile would be shown (hidden members: as if visible). */
    private function mayBrowse(User $user): bool
    {
        if ($user->status !== UserStatus::Active && $user->status !== UserStatus::Hidden) {
            return false;
        }
        $user->loadMissing('profile');
        $profile = $user->profile;

        return $profile !== null && $profile->is_complete && $user->contact_consent_at !== null && $user->contact_method !== null
            && in_array($profile->moderation_status?->value, app(Eligibility::class)->visibleModerationStatuses(), true);
    }
}
