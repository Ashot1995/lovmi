<?php

namespace App\Jobs;

use App\Enums\NotificationType;
use App\Models\ConversationMessage;
use App\Models\Notification;
use App\Models\User;
use App\Services\BlockService;
use App\Services\DiscoveryService;
use App\Services\MatchService;
use App\Services\Metrics;
use App\Support\Html;
use App\Telegram\Keyboard;
use App\Telegram\TelegramApiException;
use App\Telegram\TelegramClient;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

class SendNotification implements ShouldQueue
{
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
        } catch (\Throwable $e) {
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
        $muted = ! $this->wanted($user, $notification->type);
        // A relayed chat message is content, not a nudge: with message notifications off it is still
        // delivered, silently. Everything else that is switched off is skipped.
        if ($muted && ! in_array($notification->type, [NotificationType::MessageReceived, NotificationType::ContactShared], true)) {
            $this->finish($notification, 'skipped', 'disabled_by_user');

            return;
        }
        // No interaction notifications across a block.
        if ($fromId !== null && $blocks->existsBetween($user->id, $fromId)) {
            $this->finish($notification, 'skipped', 'blocked');

            return;
        }

        $quiet = $this->inQuietHours($user);
        if ($quiet && $notification->type === NotificationType::Reminder) {
            $this->finish($notification, 'skipped', 'quiet_hours');

            return;
        }

        $locale = $user->locale ?? config('lovmi.fallback_locale');
        $message = $this->render($notification, $user, $locale, $matches, $discovery);
        if ($message === null) {
            $this->finish($notification, 'skipped', 'no_longer_relevant');

            return;
        }

        try {
            $telegram->sendMessage($user->telegram_id, $message[0], $message[1], [
                // Quiet hours: delivered silently instead of being dropped.
                'disable_notification' => ($quiet || $muted) ?: null,
                'protect_content' => $notification->type === NotificationType::MessageReceived ? true : null,
            ]);
        } catch (TelegramApiException $e) {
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

        // A relayed message is never kept: delivered or not, its body is deleted once the job ends.
        if ($notification->type === NotificationType::MessageReceived) {
            ConversationMessage::query()->whereKey($notification->payload['message'] ?? 0)->delete();
        }
    }

    private function wanted(User $user, NotificationType $type): bool
    {
        $prefs = $user->notificationPreferences;

        return match ($type) {
            NotificationType::LikeReceived => $prefs?->likes ?? true,
            NotificationType::MatchCreated => $prefs?->matches ?? true,
            NotificationType::MessageReceived, NotificationType::ContactShared => $prefs?->messages ?? true,
            NotificationType::Reminder => ($prefs?->reminders ?? true) && $user->isActive(),
            NotificationType::Moderation => true,
        };
    }

    private function inQuietHours(User $user): bool
    {
        $prefs = $user->notificationPreferences;
        if ($prefs === null || $prefs->quiet_start === null || $prefs->quiet_end === null) {
            return false;
        }

        try {
            $hour = CarbonImmutable::now($prefs->timezone)->hour;
        } catch (Throwable) {
            $hour = CarbonImmutable::now('UTC')->hour;
        }

        return $prefs->quiet_start < $prefs->quiet_end
            ? $hour >= $prefs->quiet_start && $hour < $prefs->quiet_end
            : $hour >= $prefs->quiet_start || $hour < $prefs->quiet_end;
    }

    /** @return array{0: string, 1: array|null}|null */
    private function render(Notification $notification, User $user, string $locale, MatchService $matches, DiscoveryService $discovery): ?array
    {
        $payload = $notification->payload ?? [];
        $t = fn (string $key, array $replace = []) => __('bot.'.$key, $replace, $locale);

        switch ($notification->type) {
            case NotificationType::LikeReceived:
                $count = $discovery->receivedLikes($user)->count();
                if ($count === 0 || ! $user->isActive()) {
                    return null;
                }

                return [trans_choice('bot.notify.like', $count, ['count' => $count], $locale), Keyboard::inline([[[$t('buttons.see_likes'), 'menu:likes']]])];

            case NotificationType::MatchCreated:
                $match = $matches->findFor($user, (string) ($payload['match'] ?? ''));
                $other = $match ? User::query()->with('profile')->find($match->otherUserId($user)) : null;
                if ($other?->profile === null) {
                    return null;
                }

                return [
                    $t('notify.match', ['name' => Html::e($other->profile->display_name)]),
                    Keyboard::inline([
                        [[$t('buttons.view_profile'), 'm:view:'.$match->public_id], [$t('buttons.chat'), 'm:chat:'.$match->public_id]],
                        [[$t('buttons.keep_browsing'), 'menu:search']],
                    ]),
                ];

            case NotificationType::MessageReceived:
                $match = $matches->findFor($user, (string) ($payload['match'] ?? ''));
                $message = ConversationMessage::query()->with('sender.profile')->find($payload['message'] ?? 0);
                if ($match === null || $message === null || $message->sender?->profile === null) {
                    return null;
                }

                return [
                    $t('notify.message', ['name' => Html::e($message->sender->profile->display_name), 'text' => Html::e($message->body)]),
                    Keyboard::inline([[[$t('buttons.reply'), 'chat:open:'.$match->public_id]]]),
                ];

            case NotificationType::ContactShared:
                $match = $matches->findFor($user, (string) ($payload['match'] ?? ''));
                $sharer = $match ? User::query()->with('profile')->find($match->otherUserId($user)) : null;
                // Shared only with explicit consent, and only a public @username.
                if ($sharer?->profile === null || blank($sharer->telegram_username)
                    || ! DB::table('contact_shares')->where('match_id', $match->id)->where('user_id', $sharer->id)->exists()) {
                    return null;
                }

                return [$t('notify.contact', ['name' => Html::e($sharer->profile->display_name), 'username' => Html::e($sharer->telegram_username)]), null];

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
        }

        return null;
    }
}
