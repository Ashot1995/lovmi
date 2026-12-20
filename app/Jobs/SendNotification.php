<?php

namespace App\Jobs;

use App\Enums\NotificationType;
use App\Enums\UserStatus;
use App\Models\Like;
use App\Models\Notification;
use App\Models\Profile;
use App\Models\User;
use App\Monetization\Features;
use App\Services\BlockService;
use App\Services\DiscoveryService;
use App\Services\MatchService;
use App\Services\Metrics;
use App\Services\Reengagement;
use App\Services\TelegramContact;
use App\Support\Html;
use App\Telegram\DefaultAvatar;
use App\Telegram\Handlers\MatchesHandler;
use App\Telegram\Keyboard;
use App\Telegram\ProfileCard;
use App\Telegram\TelegramApiException;
use App\Telegram\TelegramClient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

class SendNotification implements ShouldQueue
{
    /** One re-send per run when Telegram refuses a profile-link button for privacy reasons. */
    private bool $retriedWithoutLink = false;

    use Queueable;

    public int $tries = 6;

    public int $maxExceptions = 3;

    public function __construct(public readonly int $notificationId) {}

    public function backoff(): array
    {
        return [5, 15, 60, 300, 900];
    }

    public function handle(TelegramClient $telegram, BlockService $blocks, MatchService $matches, DiscoveryService $discovery, Metrics $metrics): void
    {
        // Exclusive claim in one statement: a second job for the same row (sweeper, retry, second
        // worker) finds nothing to do. A claim older than 10 minutes belongs to a dead worker.
        $claimed = DB::table('notifications')->where('id', $this->notificationId)
            ->where(fn ($query) => $query
                ->where(fn ($q) => $q->where('status', 'pending')->where(fn ($w) => $w->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now())))
                ->orWhere(fn ($q) => $q->where('status', 'sending')->where('claimed_at', '<', now()->subMinutes(10))))
            ->update(['status' => 'sending', 'claimed_at' => now(), 'next_attempt_at' => null, 'attempts' => DB::raw('attempts + 1'), 'updated_at' => now()]);

        if ($claimed !== 1) {
            return;
        }
        $notification = Notification::query()->findOrFail($this->notificationId);

        try {
            $this->deliver($notification, $telegram, $blocks, $matches, $discovery, $metrics);
        } catch (Throwable $e) {
            // Unexpected failure: give the row back (or give up after many attempts) instead of
            // leaving it claimed, then let the queue record the exception.
            if ($notification->attempts >= 8) {
                $this->finish($notification, 'failed', 'too_many_attempts');
            } else {
                $notification->update(['status' => 'pending', 'claimed_at' => null, 'next_attempt_at' => now()->addMinutes(2)]);
            }
            throw $e;
        }
    }

    private function deliver(Notification $notification, TelegramClient $telegram, BlockService $blocks, MatchService $matches, DiscoveryService $discovery, Metrics $metrics): void
    {

        $user = User::query()->with(['notificationPreferences', 'profile'])->find($notification->user_id);
        $payload = $notification->payload ?? [];
        $fromId = isset($payload['from']) ? (int) $payload['from'] : null;

        if ($user === null || ! $user->canReceiveMessages()) {
            $this->finish($notification, 'skipped', 'recipient_unavailable');

            return;
        }
        // Rows of the removed internal chat (kept as enum cases only so stored rows still load).
        if (in_array($notification->type, [NotificationType::MessageReceived, NotificationType::ContactShared], true)) {
            $this->finish($notification, 'skipped', 'chat_removed');

            return;
        }
        $muted = ! $this->wanted($user, $notification->type, $payload);
        // A match is the only place a free member gets the other person's contact (the matches list is
        // Premium): with match notifications switched off it is still delivered, silently.
        // A 💌 message waits for an answer the same way: delivered silently too, never dropped.
        $silentMatch = $muted && in_array($notification->type, [NotificationType::MatchCreated, NotificationType::LikeMessage], true);
        // Other notifications the member switched off are skipped.
        if ($muted && ! $silentMatch) {
            $this->finish($notification, 'skipped', 'disabled_by_user');

            return;
        }
        // No interaction notifications across a block.
        if ($fromId !== null && $blocks->existsBetween($user->id, $fromId)) {
            $this->finish($notification, 'skipped', 'blocked');

            return;
        }

        // Automatic messages the admin switched off since they were queued are not sent.
        $kind = in_array($notification->type, [NotificationType::Reengagement, NotificationType::LikeReceived], true)
            ? Reengagement::kindOf($notification->type, $payload) : null;
        if ($kind !== null && ! app(Reengagement::class)->enabled($kind)) {
            $this->finish($notification, 'skipped', 'disabled_by_admin');

            return;
        }

        $quiet = $this->inQuietHours($user);
        if ($quiet && in_array($notification->type, [NotificationType::Reminder, NotificationType::Reengagement], true)) {
            // (The daily run already leaves out members in quiet hours; this covers a delayed delivery.)
            $this->finish($notification, 'skipped', 'quiet_hours');

            return;
        }

        $this->deliverRendered($notification, $user, $telegram, $matches, $discovery, $metrics, $quiet || $silentMatch);
    }

    private function deliverRendered(Notification $notification, User $user, TelegramClient $telegram, MatchService $matches, DiscoveryService $discovery, Metrics $metrics, bool $quiet): void
    {
        $payload = $notification->payload ?? [];
        $locale = $user->locale ?? config('lovmi.fallback_locale');
        $message = $this->render($notification, $user, $locale, $matches, $discovery);
        if ($message === null) {
            $this->finish($notification, 'skipped', 'no_longer_relevant');

            return;
        }

        try {
            // Quiet hours: delivered silently instead of being dropped.
            $extra = ['disable_notification' => $quiet ?: null];
            match (true) {
                // With a photo (the match notification shows the matched person).
                isset($message[2]) => $telegram->sendPhoto($user->telegram_id, $message[2], $message[0], $message[1], $extra + ['protect_content' => true]),
                // A profile card without a photo (photos are optional): the default avatar.
                ($message[3] ?? false) === true => app(DefaultAvatar::class)->send($telegram, $user->telegram_id, $message[0], $message[1], $extra + ['protect_content' => true]),
                default => $telegram->sendMessage($user->telegram_id, $message[0], $message[1], $extra),
            };
        } catch (TelegramApiException $e) {
            if ($notification->type === NotificationType::MatchCreated && TelegramContact::isPrivacyRefusal($e) && ! $this->retriedWithoutLink) {
                // The partner's privacy settings no longer allow the profile link: re-check their contact
                // and send the hand-over again (with a username, or with the "check contact again" button).
                $this->retriedWithoutLink = true;
                $match = $matches->findFor($user, (string) ($payload['match'] ?? ''));
                $other = $match ? $matches->partnerFor($user, $match) : null;
                if ($other !== null) {
                    app(TelegramContact::class)->check($other, true);
                }
                $this->deliverRendered($notification, $user, $telegram, $matches, $discovery, $metrics, $quiet);

                return;
            }
            if ($e->isRecipientUnavailable()) {
                // The member blocked the bot or is gone: stop trying.
                $user->forceFill(['bot_blocked_at' => now()])->save();
                $this->finish($notification, 'skipped', 'bot_blocked');

                return;
            }
            if ($e->isRetryable() && $this->attempts() < $this->tries) {
                $metrics->increment('notifications_retried');
                $delay = $e->isRateLimited() ? ($e->retryAfter ?? 5) + 1 : ($this->backoff()[$this->attempts() - 1] ?? 900);
                $notification->update(['status' => 'pending', 'claimed_at' => null, 'next_attempt_at' => now()->addSeconds($delay)]);
                $this->release($delay);

                return;
            }
            $this->finish($notification, 'failed', substr($e->description, 0, 190));
            $metrics->increment('notifications_failed');

            return;
        }

        $this->finish($notification, 'sent');
        $metrics->increment('notifications_sent');
        if (in_array($notification->type, [NotificationType::Reengagement, NotificationType::LikeReceived], true)) {
            app(Reengagement::class)->sent(Reengagement::kindOf($notification->type, $payload));
        }
    }

    public function failed(?Throwable $e): void
    {
        $notification = Notification::query()->find($this->notificationId);
        if ($notification !== null && in_array($notification->status, ['pending', 'sending'], true)) {
            $this->finish($notification, 'failed', 'job_failed');
        }
    }

    private function finish(Notification $notification, string $status, ?string $error = null): void
    {
        $notification->update(['status' => $status, 'error' => $error, 'claimed_at' => null, 'sent_at' => $status === 'sent' ? now() : null]);
        // Automatic messages that could not be delivered are counted (admin panel → Re-engagement).
        if (($status === 'failed' || $error === 'bot_blocked') && in_array($notification->type, [NotificationType::Reengagement, NotificationType::LikeReceived], true)) {
            app(Reengagement::class)->failed(Reengagement::kindOf($notification->type, $notification->payload ?? []));
        }
    }

    /** @param  array<string, mixed>  $payload */
    private function wanted(User $user, NotificationType $type, array $payload = []): bool
    {
        $prefs = $user->notificationPreferences;

        return match ($type) {
            NotificationType::LikeReceived => $prefs?->likes ?? true,
            NotificationType::MatchCreated => $prefs?->matches ?? true,
            // Lovmi no longer relays messages; old rows of these types are skipped.
            NotificationType::MessageReceived, NotificationType::ContactShared => false,
            // Re-engagement follows the "Reminders" switch too; the registration nudge only while still registering.
            NotificationType::Reminder, NotificationType::Reengagement => ($prefs?->reminders ?? true)
                && ($type === NotificationType::Reengagement && Reengagement::kindOf($type, $payload) === Reengagement::REGISTRATION
                    ? $user->status === UserStatus::Registering : $user->isActive()),
            NotificationType::Moderation, NotificationType::Premium => true,
            NotificationType::SuperLike, NotificationType::LikeMessage => $prefs?->likes ?? true,
        };
    }

    private function inQuietHours(User $user): bool
    {
        return (bool) $user->notificationPreferences?->isQuietNow();
    }

    /** @return array{0: string, 1: array|null, 2?: string|null, 3?: bool}|null [text, keyboard, optional photo file id, is a profile card (default avatar without a photo)] */
    private function render(Notification $notification, User $user, string $locale, MatchService $matches, DiscoveryService $discovery): ?array
    {
        $payload = $notification->payload ?? [];
        $t = fn (string $key, array $replace = []) => __('bot.'.$key, $replace, $locale);

        switch ($notification->type) {
            case NotificationType::LikeReceived:
                $count = $discovery->receivedLikes($user)->count();
                // With "who liked me" switched off there is nothing to open: no announcement.
                if ($count === 0 || ! $user->isActive() || app(Features::class)->mode('who_liked_me') === 'disabled') {
                    return null;
                }

                // Never says who (Premium decides who may see the list); the button opens "who liked me".
                $engage = app(Reengagement::class);

                return [Html::e($engage->text(Reengagement::LIKE, $locale)), Keyboard::inline([[[$engage->buttonLabel(Reengagement::LIKE, $locale), 're:'.$notification->id]]])];

            case NotificationType::Reengagement:
                $engage = app(Reengagement::class);
                $kind = Reengagement::kindOf($notification->type, $payload);
                // Still true at delivery time: the member has not come back meanwhile, the registration is still
                // unfinished, and there still is someone (new) to see.
                if ($user->last_active_at !== null && isset($payload['idle_since']) && $user->last_active_at->getTimestamp() > (int) $payload['idle_since']) {
                    return null;
                }
                if ($kind === Reengagement::REGISTRATION ? $user->status !== UserStatus::Registering || $user->underage_locked_at !== null
                    : (! $user->isActive() || ! $engage->hasSomethingToShow($user->loadMissing(['profile', 'preferences']), $kind))) {
                    return null;
                }

                return [Html::e($engage->text($kind, $locale, (int) ($payload['variant'] ?? 0))), Keyboard::inline([[[$engage->buttonLabel($kind, $locale), 're:'.$notification->id]]])];

            case NotificationType::MatchCreated:
                // The match notification is the hand-over to Telegram: photo, name, @username and one
                // button opening the person's Telegram profile. Only for an active match, without a
                // block, and only the other member's contact (never a phone number).
                $match = $matches->findFor($user, (string) ($payload['match'] ?? ''));
                $other = $match ? $matches->partnerFor($user, $match) : null;
                if ($other?->profile === null) {
                    return null;
                }
                // Nothing of the contact unless the partner consented to sharing it with matches.
                ['username' => $username, 'url' => $url] = app(TelegramContact::class)->forMatch($other);
                // After Telegram refused the profile link once, the hand-over is sent without it.
                if ($this->retriedWithoutLink && str_starts_with((string) $url, 'tg://')) {
                    $url = null;
                }
                $profile = $other->profile->loadMissing('city');
                // 💌 If the like that made this match carried a personal message to this member, it is shown here.
                $note = Like::query()->where('liker_id', $other->id)->where('liked_id', $user->id)->value('message');
                $line = match (true) {
                    $username !== null => $t('matches.contact_username', ['username' => Html::e($username)]),
                    $url !== null => $t('matches.contact_link'),
                    default => $t('matches.contact_unavailable'),
                };

                return [
                    self::matchCaption($t('notify.match', ['name' => Html::e($profile->display_name)])
                        .($note !== null ? "\n\n".$t('notify.they_wrote', ['message' => Html::e($note)]) : ''), $profile, $locale, $line),
                    // The other person's Telegram profile (or "check again"), plus Block / Report / Unmatch.
                    // Free for everyone: no Premium needed to reach or leave a match.
                    Keyboard::inline(MatchesHandler::safetyRows($t, $match->public_id, $url, $profile->display_name)),
                    $profile->photos()->value('telegram_file_id'),
                    true, // a profile card: the default avatar when there is no photo
                ];

            case NotificationType::LikeMessage:
                // 💌 Only while the like is still waiting for this member (not answered, dismissed, blocked or
                // reported away) and both profiles are visible; a match is announced by its own notification.
                $like = Like::query()->find((int) ($payload['like'] ?? 0));
                if ($like === null || $like->liked_id !== $user->id || $like->message === null || ! $user->isActive()
                    || ! $discovery->receivedLikes($user)->whereKey($like->id)->exists()
                    || $matches->between($user->id, $like->liker_id) !== null) {
                    return null;
                }
                $other = User::query()->with('profile.city')->find($like->liker_id);
                if ($other?->profile === null) {
                    return null;
                }
                $id = $other->public_id;

                return [
                    // Who it is from and what they wrote, then their profile. No contact details: those are
                    // exchanged only after a mutual match.
                    self::matchCaption($t('notify.like_message', ['name' => Html::e($other->profile->display_name)])
                        ."\n\n«".Html::e($like->message).'»', $other->profile, $locale, $t('notify.like_message_hint')),
                    Keyboard::inline([
                        [[$t('buttons.like_back'), "l:like:{$id}"], [$t('buttons.skip'), "l:skip:{$id}"]],
                        [[$t('buttons.block'), "l:block:{$id}"], [$t('buttons.report'), "l:report:{$id}"]],
                    ]),
                    $other->profile->photos()->value('telegram_file_id'),
                    true,
                ];

            case NotificationType::Moderation:
                $kind = (string) ($payload['kind'] ?? '');
                $text = $t('moderation.'.$kind, [
                    'reason' => Html::e((string) ($payload['reason'] ?? '')) ?: $t('moderation.no_reason'),
                    'until' => (string) ($payload['until'] ?? ''),
                ]);
                $appealable = in_array($kind, ['suspended', 'banned', 'profile_rejected', 'profile_held'], true);

                return [$text, $appealable ? Keyboard::inline([[[$t('buttons.appeal'), 'ap:start']]]) : null];

            case NotificationType::Reminder:
                return [$t('notify.reminder'), Keyboard::inline([[[$t('buttons.keep_browsing'), 'menu:search']]])];

            case NotificationType::SuperLike:
                // Never reveals who: the recipient finds the Super Like at the top of "who liked me".
                // Only while that Super Like is still waiting in the list (not reported, blocked or answered).
                $pending = isset($payload['from']) && $discovery->receivedLikes($user)->where('liker_id', (int) $payload['from'])->exists();

                $listOff = app(Features::class)->mode('who_liked_me') === 'disabled';

                return $user->isActive() && $pending ? [$t('notify.super_like'), Keyboard::inline([[$listOff
                    ? [$t('buttons.keep_browsing'), 'menu:search'] : [$t('buttons.see_likes'), 'menu:likes']]])] : null;

            case NotificationType::Premium:
                $kind = (string) ($payload['kind'] ?? '');
                // A banned or suspended member cannot open /premium: no "renew in /premium" nudges, and
                // other Premium messages (payment, refund) go out without the button.
                $restricted = $user->isRestricted();
                if ($restricted && in_array($kind, ['expired', 'renewed', 'granted'], true)) {
                    return null;
                }

                return [$t('premium.notify_'.$kind, [
                    'quantity' => (int) ($payload['quantity'] ?? 0),
                    'stars' => (int) ($payload['stars'] ?? 0),
                    'until' => (string) ($payload['until'] ?? ''),
                ]), $restricted ? null : Keyboard::inline([[[$t('buttons.premium'), 'pm:main']]])];
        }

        return null;
    }

    /**
     * The match hand-over: headline, then the other person's card (name, age, city, details, description)
     * and their contact line. Telegram photo captions are limited to 1024 characters: the description is
     * shortened when needed, never the headline or the contact.
     */
    public static function matchCaption(string $headline, Profile $profile, string $locale, string $contactLine): string
    {
        $card = app(ProfileCard::class);
        $build = fn (Profile $p) => $headline."\n\n".$card->caption($p, $locale)."\n\n".$contactLine;
        $caption = $build($profile);
        $visible = fn (string $html) => ProfileCard::telegramLength(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5));
        if ($visible($caption) <= 1024 || blank($profile->bio)) {
            return $caption;
        }
        // Telegram counts UTF-16 units: the description is cut until the whole caption fits.
        $copy = clone $profile;
        $bio = (string) $profile->bio;
        $chars = mb_str_split($bio);
        do {
            array_pop($chars);
            $copy->bio = $chars === [] ? null : implode('', $chars).'…';
        } while ($chars !== [] && $visible($build($copy)) > 1024);

        return $build($copy);
    }
}
