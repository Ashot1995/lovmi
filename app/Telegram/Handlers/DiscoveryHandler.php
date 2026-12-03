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
use App\Services\ContentFilter;
use App\Services\DailyLikeAllowance;
use App\Services\DiscoveryService;
use App\Services\Eligibility;
use App\Services\LikeResult;
use App\Services\LikeService;
use App\Services\Metrics;
use App\Support\Html;
use App\Telegram\Context;
use App\Telegram\Keyboard;
use App\Telegram\PhotoBrowser;
use App\Telegram\ProfileCard;
use Illuminate\Support\Facades\RateLimiter;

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

    /** The browsing keyboard: a persistent reply keyboard, one row, emoji only (the same in every language). */
    public const BROWSE = ['like' => '❤️', 'message' => '💌', 'skip' => '👎', 'stop' => '💤'];

    public static function browseAction(?string $text): ?string
    {
        $action = $text === null ? false : array_search($text, self::BROWSE, true);

        return $action === false ? null : $action;
    }

    public static function browseKeyboard(): array
    {
        return [
            'keyboard' => [array_map(fn (string $label) => ['text' => $label], array_values(self::BROWSE))],
            'resize_keyboard' => true,
            'is_persistent' => true,
        ];
    }

    public function start(Context $ctx, ?string $argument = null, bool $fromKeyboard = false): void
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

        // The browsing keyboard stays visible while profiles are shown (💤 brings the main menu back). Pressing a
        // browsing button with no profile on screen continues without repeating this introduction.
        if (! $fromKeyboard) {
            $ctx->send($ctx->t('browse.started'), self::browseKeyboard());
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

    /**
     * Sends one discovery card (also used to bring back a profile after "undo"): the photos together as a native
     * Telegram album (full screen and swipe by Telegram) whose caption — name, age, city and description — Telegram
     * shows under the photos in the same bubble. Like, message, skip and stop are on the persistent browsing
     * keyboard; the less frequent actions (Super Like, Undo, Report) are small buttons under a short line with
     * the likes left (an album cannot carry buttons). With one photo, or none (default avatar), it is a single
     * photo with the text and likes left as caption and those buttons under it.
     */
    private function renderCard(Context $ctx, User $user, Profile $profile, ?float $distanceKm): void
    {
        $id = $profile->user->public_id;
        $limit = $this->allowance->limit();
        $premium = app(Membership::class)->isPremium($user);
        $footer = $premium
            ? $ctx->t('likes.unlimited')
            : $ctx->t('likes.remaining', ['remaining' => $this->allowance->remaining($user), 'limit' => $limit]);

        $extras = Keyboard::inline([array_values(array_filter([
            // Also when the feature is off: Super Likes already bought stay usable.
            app(Features::class)->isOn('super_like') || app(Balances::class)->get($user->identity_hash, 'super_likes') > 0
                ? [$ctx->t('buttons.super_like'), "d:super:{$id}"] : null,
            app(UndoService::class)->available($user) ? [$ctx->t('buttons.undo'), 'd:undo'] : null,
            [$ctx->t('buttons.report'), "d:report:{$id}"],
        ]))]);
        $photos = $this->card->cardPhotos($profile);
        // Until the whole card is in the chat, no profile is current: if a send fails half way (album sent, text
        // refused), a keyboard press must not act on the previous profile while this one's photos are on screen.
        $ctx->setState('discovery', 'sending');

        if (count($photos) >= 2) {
            // As in a photo post: the profile text is the album's caption, under the photos in the same bubble
            // (tap → full screen, swipe). An album cannot carry buttons, so the like counter and the extra
            // buttons follow in one short line.
            $ctx->sendAlbum($photos, ['protect_content' => true], $this->card->fittedCaption($profile, $ctx->locale(), $distanceKm));
            $sent = $ctx->send($footer, $extras, ['protect_content' => true]);
        } else {
            $caption = $this->card->fittedCaption($profile, $ctx->locale(), $distanceKm, $footer);
            $sent = $ctx->sendCard($photos[0] ?? null, $caption, $extras, ['protect_content' => true]);
        }

        $this->discovery->recordImpression($profile);
        $this->metrics->increment('discovery_views');
        // message_id: a keyboard press sent before this card was in the chat (a double tap meant for the previous
        // card) has a lower message id — the member's and the bot's messages share one sequence in a private chat.
        $ctx->setState('discovery', 'card', ['candidate' => $id, 'shown_at' => now()->getTimestamp(), 'message_id' => $sent['message_id'] ?? null]);

        // Sponsored placement after every N viewed profiles (never for Premium).
        if ($ad = app(AdService::class)->afterProfileView($user)) {
            app(AdHandler::class)->render($ctx, $ad['campaign'], $ad['impression']);
        }
    }

    /**
     * A browsing keyboard button. It acts on the card currently shown (the state), never on an older one: a
     * press sent before the current card appeared is ignored.
     *
     * @param  'like'|'message'|'skip'|'stop'  $action
     */
    public function browse(Context $ctx, string $action): void
    {
        if ($action === 'stop') {
            $ctx->clearState();
            app(MenuHandler::class)->show($ctx, $ctx->t('browse.stopped'));

            return;
        }

        $state = $ctx->state();
        $publicId = $state?->flow === 'discovery' ? ($state->data['candidate'] ?? null) : null;
        if ($publicId === null) {
            $this->start($ctx, null, fromKeyboard: true);

            return;
        }
        if (self::pressedBeforeCard($ctx, $state->data)) {
            return;
        }
        if (! $this->mayAct($ctx)) {
            return;
        }

        $user = $ctx->user;
        $target = User::query()->with('profile.photos')->where('public_id', $publicId)->where('status', '!=', 'deleted')->first();
        if ($target === null || $target->id === $user->id) {
            $this->showNext($ctx);

            return;
        }

        switch ($action) {
            case 'like':
                $result = $this->likes->like($user, $target);
                if ($result->status === LikeResult::LIMIT_REACHED) {
                    $ctx->send($ctx->t('likes.limit_reached', ['limit' => $result->limit]));

                    return; // The card stays: it can still be skipped.
                }
                if ($result->status === LikeResult::SAFETY_LIMIT) {
                    $ctx->send($ctx->t('likes.safety_limit'));

                    return;
                }
                $this->showNext($ctx);

                return;

            case 'skip':
                $this->discovery->skip($user, $target, undoable: true);
                $this->showNext($ctx);

                return;

            case 'message':
                if (! app(Membership::class)->isPremium($user) && $this->allowance->remaining($user) < 1
                    && app(Balances::class)->get($user->identity_hash, 'extra_likes') < 1) {
                    $ctx->send($ctx->t('likes.limit_reached', ['limit' => $this->allowance->limit()]));

                    return;
                }
                $ctx->setState('discovery', 'message', ['asked_at' => now()->getTimestamp()] + $state->data);
                $ctx->send($ctx->t('browse.write_message', [
                    'name' => Html::e($target->profile->display_name),
                    'max' => config('lovmi.likes.message_max'),
                ]));

                return;
        }
    }

    /** Text while browsing: the personal message for 💌, or a reminder of the buttons. */
    public function message(Context $ctx): void
    {
        $state = $ctx->state();
        if ($state?->step !== 'message') {
            $ctx->send($ctx->t('browse.started'), self::browseKeyboard());

            return;
        }
        // A 💌 is written right away: after 30 minutes the text is not sent to a profile seen long ago.
        if (now()->getTimestamp() - (int) ($state->data['asked_at'] ?? 0) > 1800) {
            $ctx->setState('discovery', 'card', array_diff_key($state->data, ['asked_at' => true]));
            $ctx->send($ctx->t('browse.message_expired'), self::browseKeyboard());

            return;
        }
        $text = $ctx->text();
        if ($text === null) {
            $ctx->send($ctx->t('browse.message_text_only'));

            return;
        }
        // Refused attempts are limited, so the filter cannot be probed endlessly.
        $key = 'like-message-refused:'.$ctx->user->id;
        if (RateLimiter::tooManyAttempts($key, 10)) {
            $ctx->send($ctx->t('browse.message_too_many'));

            return;
        }
        $error = app(ContentFilter::class)->likeMessage($text);
        if ($error !== null) {
            RateLimiter::hit($key, 3600);
            $ctx->send($ctx->t('browse.'.$error, ['max' => config('lovmi.likes.message_max')]));

            return;
        }
        if (! $this->mayAct($ctx)) {
            return;
        }

        $user = $ctx->user;
        $target = User::query()->where('public_id', (string) ($state->data['candidate'] ?? ''))->where('status', '!=', 'deleted')->first();
        if ($target === null || $target->id === $user->id) {
            $ctx->send($ctx->t('errors.profile_unavailable'));
            $this->showNext($ctx);

            return;
        }

        $result = $this->likes->like($user, $target, trim($text));
        switch ($result->status) {
            case LikeResult::LIMIT_REACHED:
                $ctx->setState('discovery', 'card', $state->data);
                $ctx->send($ctx->t('likes.limit_reached', ['limit' => $result->limit]));

                return;
            case LikeResult::SAFETY_LIMIT:
                $ctx->setState('discovery', 'card', $state->data);
                $ctx->send($ctx->t('likes.safety_limit'));

                return;
        }
        $ctx->send($ctx->t(match (true) {
            $result->created() => 'browse.message_sent',
            $result->status === LikeResult::DUPLICATE => 'likes.already',
            default => 'errors.profile_unavailable',
        }));
        $this->showNext($ctx);
    }

    /**
     * A press sent before the current card reached the chat (a double tap meant for the previous card). By
     * message id when the card's id is known (exact, no clocks); otherwise by Telegram's whole-second date,
     * where only an earlier second counts (a press within the same second is accepted).
     */
    private static function pressedBeforeCard(Context $ctx, array $data): bool
    {
        $pressId = $ctx->message['message_id'] ?? null;
        $cardId = $data['message_id'] ?? null;
        if (is_int($pressId) && is_int($cardId)) {
            return $pressId < $cardId;
        }
        $sentAt = (int) ($ctx->message['date'] ?? 0);

        return $sentAt > 0 && $sentAt < (int) ($data['shown_at'] ?? 0);
    }

    /** Same rules as the card buttons: an active, visible member with a contact. */
    private function mayAct(Context $ctx): bool
    {
        $user = $ctx->user;
        if ($user->status !== UserStatus::Active) {
            $ctx->clearState();
            $ctx->send($ctx->t('discovery.hidden'), Keyboard::inline([[[$ctx->t('buttons.show_profile'), 'acc:show']]]));

            return false;
        }
        if (! $this->eligibility->isDiscoverable($user->load('profile'))) {
            $ctx->clearState();
            if (! app(ContactHandler::class)->gate($ctx)) {
                app(ProfileHandler::class)->show($ctx, $ctx->t('discovery.under_review'));
            }

            return false;
        }

        return true;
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
                $extra = $target->profile->photos->take((int) config('lovmi.profile.max_photos'))->skip(1)->pluck('telegram_file_id')->values()->all();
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
