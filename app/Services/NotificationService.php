<?php

namespace App\Services;

use App\Enums\NotificationType;
use App\Jobs\SendNotification;
use App\Models\ConversationMessage;
use App\Models\DatingMatch;
use App\Models\Like;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Creates notification rows and queues their delivery. The unique dedupe key makes every logical
 * event produce at most one message per recipient, however often the caller is retried.
 */
class NotificationService
{
    public function notify(User|int $recipient, NotificationType $type, string $dedupeKey, array $payload = []): bool
    {
        $userId = $recipient instanceof User ? $recipient->id : $recipient;

        $inserted = DB::table('notifications')->insertOrIgnore([
            'user_id' => $userId,
            'type' => $type->value,
            'dedupe_key' => $dedupeKey,
            'payload' => json_encode($payload),
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if ($inserted !== 1) {
            return false;
        }

        $id = (int) DB::table('notifications')->where('dedupe_key', $dedupeKey)->value('id');
        // Never send before the surrounding transaction is durable.
        DB::afterCommit(function () use ($id) {
            try {
                SendNotification::dispatch($id);
            } catch (\Throwable $e) {
                // The row stays pending; lovmi:maintain notifications re-queues it.
                \Illuminate\Support\Facades\Log::warning('notification.dispatch_failed', ['notification_id' => $id, 'exception' => $e::class]);
            }
        });

        return true;
    }

    /** At most one "someone liked you" nudge per recipient per 30 minutes. */
    public function likeReceived(User $recipient, Like $like): void
    {
        $bucket = intdiv(now()->getTimestamp(), 1800);
        $this->notify($recipient, NotificationType::LikeReceived, "like:{$recipient->id}:{$bucket}", ['from' => $like->liker_id]);
    }

    public function matchCreated(DatingMatch $match): void
    {
        foreach ([[$match->user_low_id, $match->user_high_id], [$match->user_high_id, $match->user_low_id]] as [$to, $other]) {
            $this->notify($to, NotificationType::MatchCreated, "match:{$match->id}:{$to}", ['match' => $match->public_id, 'from' => $other]);
        }
    }

    public function messageReceived(int $recipientId, DatingMatch $match, ConversationMessage $message): void
    {
        $this->notify($recipientId, NotificationType::MessageReceived, "msg:{$message->id}", [
            'match' => $match->public_id, 'message' => $message->id, 'from' => $message->sender_id,
        ]);
    }

    public function contactShared(int $recipientId, DatingMatch $match, User $sharer): void
    {
        $this->notify($recipientId, NotificationType::ContactShared, "contact:{$match->id}:{$sharer->id}", [
            'match' => $match->public_id, 'from' => $sharer->id,
        ]);
    }

    /** Moderation decisions are always delivered, whatever the notification preferences say. */
    public function moderation(User $user, string $kind, string $key, array $payload = []): void
    {
        $this->notify($user, NotificationType::Moderation, "mod:{$kind}:{$key}", ['kind' => $kind] + $payload);
    }

    public function pendingCount(): int
    {
        return Notification::query()->where('status', 'pending')->count();
    }
}
