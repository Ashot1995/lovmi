<?php

namespace App\Services;

use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\DatingMatch;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/** Bot-mediated text chat. Only the two members of an active match can ever exchange messages. */
class ChatService
{
    public const SENT = 'sent';
    public const NOT_ALLOWED = 'not_allowed';
    public const RATE_LIMITED = 'rate_limited';

    public function __construct(
        private readonly MatchService $matches,
        private readonly BlockService $blocks,
        private readonly Eligibility $eligibility,
        private readonly ContentFilter $filter,
        private readonly NotificationService $notifications,
        private readonly Metrics $metrics,
    ) {}

    /** The partner, if the sender may talk to them right now. */
    public function partner(User $sender, DatingMatch $match): ?User
    {
        if (! $sender->isMember() || $match->status !== 'active' || ! $match->involves($sender)) {
            return null;
        }
        $partner = User::query()->with('profile')->find($match->otherUserId($sender));
        if ($partner === null || ! $this->eligibility->isReachable($partner) || $this->blocks->existsBetween($sender->id, $partner->id)) {
            return null;
        }

        return $partner;
    }

    /** @return string one of the class constants, or a ContentFilter error key */
    public function send(User $sender, DatingMatch $match, string $text): string
    {
        $match = DatingMatch::query()->find($match->id);
        if ($match === null || ($partner = $this->partner($sender, $match)) === null) {
            return self::NOT_ALLOWED;
        }

        $text = trim($text);
        if ($error = $this->filter->message($text)) {
            return $error;
        }

        $limit = config('lovmi.chat.rate_limit');
        $key = 'chat:'.$sender->id;
        if (RateLimiter::tooManyAttempts($key, (int) $limit['max'])) {
            $this->metrics->increment('chat_rate_limited');

            return self::RATE_LIMITED;
        }
        RateLimiter::hit($key, (int) $limit['per_seconds']);

        $sent = DB::transaction(function () use ($sender, $match, $text, $partner) {
            // Re-checked under a lock on the match: a concurrent unmatch or block wins.
            $locked = DatingMatch::query()->sharedLock()->find($match->id);
            if ($locked === null || $locked->status !== 'active') {
                return false;
            }
            $conversation = Conversation::query()->firstOrCreate(['match_id' => $match->id]);
            $message = ConversationMessage::query()->create([
                'conversation_id' => $conversation->id,
                'sender_id' => $sender->id,
                'body' => $text,
                'created_at' => now(),
            ]);
            $conversation->update(['last_message_at' => now(), 'status' => 'open']);
            $this->notifications->messageReceived($partner->id, $match, $message);

            return true;
        });
        if (! $sent) {
            return self::NOT_ALLOWED;
        }
        $this->metrics->increment('chat_messages');

        return self::SENT;
    }

    /** Reveals the sharer's @username to the match. Called only after an explicit confirmation. */
    public function shareContact(User $sharer, DatingMatch $match): string
    {
        $match = DatingMatch::query()->find($match->id);
        if ($match === null || ($partner = $this->partner($sharer, $match)) === null) {
            return self::NOT_ALLOWED;
        }
        if (blank($sharer->telegram_username)) {
            return 'no_username';
        }

        $shared = DB::transaction(function () use ($sharer, $match, $partner) {
            $locked = DatingMatch::query()->sharedLock()->find($match->id);
            if ($locked === null || $locked->status !== 'active') {
                return false;
            }
            DB::table('contact_shares')->insertOrIgnore(['match_id' => $match->id, 'user_id' => $sharer->id, 'shared_at' => now()]);
            $this->notifications->contactShared($partner->id, $match, $sharer);

            return true;
        });

        return $shared ? self::SENT : self::NOT_ALLOWED;
    }
}
