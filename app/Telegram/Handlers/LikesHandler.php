<?php

namespace App\Telegram\Handlers;

use App\Enums\UserStatus;
use App\Models\User;
use App\Services\BlockService;
use App\Services\DailyLikeAllowance;
use App\Services\DiscoveryService;
use App\Services\LikeResult;
use App\Services\LikeService;
use App\Telegram\Context;
use App\Telegram\Keyboard;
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
        $features = app(\App\Monetization\Features::class);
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
        if ($access === 'count_only') {
            // Free members in Premium-only mode: the real number, no profile data, an honest upgrade offer.
            $count = $this->discovery->receivedLikes($user)->count();
            $ctx->clearState();
            $ctx->send($ctx->t($count > 0 ? 'received.locked' : 'received.empty', ['count' => $count]),
                Keyboard::inline(array_values(array_filter([
                    $count > 0 ? [[$ctx->t('buttons.premium'), 'pm:main']] : null,
                    [[$ctx->t('buttons.keep_browsing'), 'menu:search']],
                ]))));

            return;
        }
        if ($user->status === UserStatus::Active && ! app(\App\Services\Eligibility::class)->isDiscoverable($user)) {
            $ctx->clearState();
            if (app(ContactHandler::class)->gate($ctx)) {
                return;
            }
            app(ProfileHandler::class)->show($ctx, $ctx->t('discovery.under_review'));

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
        $footer = ($like->is_super ? $ctx->t('received.super_badge')."\n" : '').$ctx->t('received.footer', ['count' => $count])."\n"
            .(app(\App\Monetization\Membership::class)->isPremium($user)
                ? $ctx->t('likes.unlimited')
                : $ctx->t('likes.remaining', ['remaining' => $this->allowance->remaining($user), 'limit' => $limit]));

        $ctx->sendPhoto($this->card->mainPhoto($profile), $this->card->caption($profile, $ctx->locale(), null, $footer), Keyboard::inline([
            [[$ctx->t('buttons.like_back'), "l:like:{$id}"], [$ctx->t('buttons.skip'), "l:skip:{$id}"]],
            array_values(array_filter([
                $profile->photos->count() > 1 ? [$ctx->t('buttons.more_photos'), "l:photos:{$id}"] : null,
                [$ctx->t('buttons.block'), "l:block:{$id}"],
                [$ctx->t('buttons.report'), "l:report:{$id}"],
            ])),
            [[$ctx->t('buttons.menu'), 'menu:main']],
        ]), ['protect_content' => true]);

        $ctx->setState('likes', 'card', ['candidate' => $id]);
    }

    public function callback(Context $ctx, array $args): void
    {
        $action = $args[0] ?? '';
        $publicId = $args[1] ?? '';
        $user = $ctx->user;

        // The list is the only way to reach these profiles: the same access rule applies to every button.
        if ($this->access($ctx) !== 'full') {
            $ctx->answer($ctx->t('received.premium_only'), true);
            $ctx->removeButtons();

            return;
        }

        // The person must really have a pending like for this member: no arbitrary profile access.
        $target = User::query()->with('profile.photos')->where('public_id', $publicId)->first();
        $pending = $target !== null && $this->discovery->receivedLikes($user)->where('liker_id', $target->id)->exists();
        $isCurrent = ($ctx->state()?->flow === 'likes') && ($ctx->state()->data['candidate'] ?? null) === $publicId;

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
                if ($result->status === \App\Services\LikeResult::SAFETY_LIMIT) {
                    $ctx->answer($ctx->t('likes.safety_limit'), true);

                    return;
                }
                $ctx->answer(match (true) {
                    ! $result->created() => $ctx->t('errors.profile_unavailable'),
                    $result->unlimited => $ctx->t('likes.sent_unlimited'),
                    $result->source === 'extra' => $ctx->t('likes.sent_extra', ['balance' => app(\App\Monetization\Balances::class)->get($user->identity_hash, 'extra_likes')]),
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

            case 'photos':
                $extra = $target->profile->photos->skip(1)->pluck('telegram_file_id')->values()->all();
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
}
