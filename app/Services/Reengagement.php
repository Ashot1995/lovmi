<?php

namespace App\Services;

use App\Enums\NotificationType;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Automatic re-engagement messages. Each is based on what is really there for the member — someone to
 * discover, a profile published since they were last here, a real like, their own unfinished registration —
 * never invented. At most one automatic message per run and member, a minimum gap between two of them, each
 * kind once per period of inactivity, members' "Reminders" switch and quiet hours respected.
 *
 * Tracking (admin panel → Re-engagement): daily counters per kind (sent, clicked, returned, registrations
 * completed). The counters hold no member identifiers; the notification row keeps the moments for 30 days.
 */
class Reengagement
{
    public const INACTIVE_5 = 'inactive_5';

    public const LIKE = 'like';

    public const NEW_PROFILES = 'new_profiles';

    public const REGISTRATION = 'registration';

    public const INACTIVE_10 = 'inactive_10';

    /**
     * key => [threshold unit, default threshold, button translation key, where the button leads]. Order is the
     * admin panel's order; the daily run tries the day-based kinds by DAY_PRIORITY.
     */
    public const KINDS = [
        self::INACTIVE_5 => ['days', 5, 'buttons.keep_browsing', 'search'],
        self::LIKE => [null, null, 'buttons.see_likes', 'likes'],
        self::NEW_PROFILES => ['days', 3, 'buttons.see_new_people', 'search'],
        self::REGISTRATION => ['hours', 24, 'buttons.complete_registration', 'start'],
        self::INACTIVE_10 => ['days', 10, 'buttons.keep_browsing', 'search'],
    ];

    /** The longest silence first: one message per run, the most fitting one. */
    private const DAY_PRIORITY = [self::INACTIVE_10, self::INACTIVE_5, self::NEW_PROFILES];

    /** A registration nudge is sent only within this many hours after its threshold (no sudden old ones). */
    public const REGISTRATION_CATCH_UP_HOURS = 72;

    /** "Returned": the member was active within this many days after the message. */
    public const RETURN_WINDOW_DAYS = 7;

    private const CACHE_KEY = 'lovmi:reengagement';

    public function __construct(
        private readonly NotificationService $notifications,
        private readonly DiscoveryService $discovery,
        private readonly Settings $settings,
        private readonly Metrics $metrics,
    ) {}

    /** @return array<string, array{enabled: bool, threshold: int|null, texts: array<string, string>}> */
    public function campaigns(): array
    {
        try {
            $rows = Cache::remember(self::CACHE_KEY, 30, fn () => DB::table('reengagement_campaigns')->get()->keyBy('key')->map(fn ($row) => (array) $row)->all());
        } catch (Throwable) {
            // Code deployed before its migration: the like notification keeps working with the built-in text;
            // the daily run sends nothing until the table exists.
            $rows = null;
        }

        $campaigns = [];
        foreach (self::KINDS as $key => [$unit, $default]) {
            $row = $rows === null ? null : ($rows[$key] ?? null);
            $texts = $row ? (array) json_decode((string) $row['texts'], true) : [];
            $campaigns[$key] = [
                'enabled' => $rows === null ? $key === self::LIKE : $row !== null && (bool) $row['enabled'],
                'threshold' => $unit === null ? null : max(1, (int) ($row['threshold'] ?? $default)),
                'texts' => array_filter(array_map(fn ($t) => is_string($t) ? trim($t) : '', $texts), fn (string $t) => $t !== ''),
            ];
            ksort($campaigns[$key]['texts']);
        }

        return $campaigns;
    }

    public function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    public function enabled(string $kind): bool
    {
        return $this->campaigns()[$kind]['enabled'] ?? false;
    }

    public function threshold(string $kind): int
    {
        return (int) ($this->campaigns()[$kind]['threshold'] ?? self::KINDS[$kind][1] ?? 1);
    }

    /** The admin's text for this language, or the built-in translation. Plain text (escaped when sent). */
    public function text(string $kind, string $locale): string
    {
        return $this->campaigns()[$kind]['texts'][$locale] ?? (string) __('bot.reengage.'.$kind, [], $locale);
    }

    public function buttonLabel(string $kind, string $locale): string
    {
        return (string) __('bot.'.self::KINDS[$kind][2], [], $locale);
    }

    /** The daily run. Returns how many messages were queued, per kind. @return array<string, int> */
    public function run(): array
    {
        $sent = array_fill_keys(array_keys(self::KINDS), 0);
        $this->forget();
        $this->runInactive($sent);
        $this->runRegistration($sent);

        return $sent;
    }

    /** @param  array<string, int>  $sent */
    private function runInactive(array &$sent): void
    {
        $kinds = array_values(array_filter(self::DAY_PRIORITY, fn (string $kind) => $this->enabled($kind)));
        if ($kinds === []) {
            return;
        }
        $catchUp = max(1, (int) config('lovmi.notifications.reengagement_catch_up_days'));
        $thresholds = array_map(fn (string $kind) => $this->threshold($kind), $kinds);
        $interval = $this->settings->int('reengagement.min_interval_days');
        $now = CarbonImmutable::now();
        // The run is daily at a fixed time, and a member is stamped a little after it starts: with slack, "2 days"
        // means the run two days later, not three.
        $lastAllowed = $now->subDays($interval)->addHours(6);

        User::query()->where('status', 'active')->whereNull('bot_blocked_at')->whereNotNull('telegram_id')
            ->where('last_active_at', '<=', $now->subDays(min($thresholds)))
            ->where('last_active_at', '>', $now->subDays(max($thresholds) + $catchUp))
            ->where(fn ($query) => $query->whereNull('last_reminded_at')->orWhere('last_reminded_at', '<=', $lastAllowed))
            ->whereHas('notificationPreferences', fn ($query) => $query->where('reminders', true))
            ->with(['profile', 'preferences', 'notificationPreferences'])
            ->chunkById(200, function ($users) use ($kinds, $catchUp, $now, $lastAllowed, &$sent) {
                foreach ($users as $user) {
                    // In quiet hours now: not this time (a later run within the window still can), turn not used.
                    if ($user->notificationPreferences?->isQuietNow()) {
                        continue;
                    }
                    $idle = $user->last_active_at->diffInSeconds($now, true) / 86400;
                    foreach ($kinds as $kind) {
                        $threshold = $this->threshold($kind);
                        if ($idle < $threshold || $idle >= $threshold + $catchUp) {
                            continue;
                        }
                        $key = $this->periodKey($kind, $user);
                        if (DB::table('notifications')->where('dedupe_key', $key)->exists() || ! $this->hasSomethingToShow($user, $kind)) {
                            continue;
                        }
                        // Claims the member's turn first (a second, overlapping run finds it taken).
                        $claimed = User::query()->whereKey($user->id)
                            ->where(fn ($query) => $query->whereNull('last_reminded_at')->orWhere('last_reminded_at', '<=', $lastAllowed))
                            ->update(['last_reminded_at' => now()]);
                        if ($claimed === 1 && $this->queue($user, $kind, $key)) {
                            $sent[$kind]++;
                        }
                        break; // one message per member and run
                    }
                }
            });
    }

    /** @param  array<string, int>  $sent */
    private function runRegistration(array &$sent): void
    {
        if (! $this->enabled(self::REGISTRATION)) {
            return;
        }
        $hours = $this->threshold(self::REGISTRATION);
        $now = CarbonImmutable::now();

        User::query()->where('status', 'registering')->whereNull('bot_blocked_at')->whereNotNull('telegram_id')
            ->whereNull('underage_locked_at')
            ->where('last_active_at', '<=', $now->subHours($hours))
            ->where('last_active_at', '>', $now->subHours($hours + self::REGISTRATION_CATCH_UP_HOURS))
            // Only a registration that really is under way (a registration conversation in progress).
            ->whereExists(fn ($query) => $query->selectRaw('1')->from('conversation_states')
                ->whereColumn('conversation_states.user_id', 'users.id')->where('conversation_states.flow', 'registration'))
            ->chunkById(200, function ($users) use (&$sent) {
                foreach ($users as $user) {
                    // Once per registration attempt (a new attempt is a new journey).
                    $journey = DB::table('registration_journeys')->where('user_id', $user->id)
                        ->whereNull('completed_at')->whereNull('ended_at')->value('id');
                    $key = 're:'.self::REGISTRATION.':'.($journey !== null ? 'j'.$journey : 'u'.$user->id.':'.$user->created_at?->getTimestamp());
                    if ($this->queue($user, self::REGISTRATION, $key)) {
                        $sent[self::REGISTRATION]++;
                    }
                }
            });
    }

    /** One message per kind per period of inactivity (the period starts at the member's last activity). */
    private function periodKey(string $kind, User $user): string
    {
        return 're:'.$kind.':'.$user->id.':'.$user->last_active_at?->getTimestamp();
    }

    private function queue(User $user, string $kind, string $key): bool
    {
        $queued = $this->notifications->notify($user, NotificationType::Reengagement, $key, [
            'kind' => $kind,
            // The activity this message refers to: if the member comes back before it is delivered, it is dropped.
            'idle_since' => $user->last_active_at?->getTimestamp(),
        ]);

        return $queued;
    }

    /**
     * Never an empty promise: "discover people" only when there is someone to discover now, "new connections"
     * only when a matching profile was published after the member's last visit.
     */
    public function hasSomethingToShow(User $user, string $kind): bool
    {
        return match ($kind) {
            self::NEW_PROFILES => $user->last_active_at !== null && $this->discovery->next($user, $user->last_active_at) !== null,
            self::INACTIVE_5, self::INACTIVE_10 => $this->discovery->next($user) !== null,
            default => true,
        };
    }

    /** A tap on a re-engagement button: recorded once; returns where it leads ('search', 'likes' or 'start'). */
    public function click(User $user, int $notificationId): string
    {
        $row = DB::table('notifications')->where('id', $notificationId)->where('user_id', $user->id)
            ->whereIn('type', [NotificationType::Reengagement->value, NotificationType::LikeReceived->value])
            ->first(['type', 'payload']);
        if ($row === null) {
            return 'search';
        }
        $kind = self::kindOf($row->type, (array) json_decode((string) $row->payload, true));
        $first = DB::table('notifications')->where('id', $notificationId)->whereNull('clicked_at')->update(['clicked_at' => now()]);
        if ($first === 1) {
            $this->metrics->increment('reengage_clicked:'.$kind);
        }

        return self::KINDS[$kind][3] ?? 'search';
    }

    /** Called on a member's first activity after a pause: counts them as returned for recent messages. */
    public function returned(User $user): void
    {
        try {
            // The application clock (not the database's), as everywhere else in Lovmi.
            $now = now();
            $rows = DB::select(
                "UPDATE notifications SET returned_at = ?
                 WHERE user_id = ? AND returned_at IS NULL AND status = 'sent' AND type IN ('reengagement','like_received')
                   AND sent_at > ? AND sent_at <= ?
                 RETURNING type, payload",
                [$now->toDateTimeString(), $user->id, $now->copy()->subDays(self::RETURN_WINDOW_DAYS)->toDateTimeString(), $now->toDateTimeString()],
            );
            foreach ($rows as $row) {
                $payload = (array) json_decode((string) $row->payload, true);
                // A like notification is re-engagement only for a member who had been away (a day or more) when
                // it arrived; for someone active it just closes the row.
                if ($row->type === NotificationType::LikeReceived->value && empty($payload['away'])) {
                    continue;
                }
                $this->metrics->increment('reengage_returned:'.self::kindOf($row->type, $payload));
            }
        } catch (Throwable) {
            // Analytics must never break handling a member's message.
        }
    }

    /** A registration completed after a "complete your registration" message (within the return window). */
    public function registered(User $user): void
    {
        try {
            $converted = DB::table('notifications')->where('user_id', $user->id)->where('type', NotificationType::Reengagement->value)
                ->where('status', 'sent')->whereNull('converted_at')->where('sent_at', '>', now()->subDays(self::RETURN_WINDOW_DAYS))
                ->whereRaw("payload->>'kind' = ?", [self::REGISTRATION])
                ->update(['converted_at' => now()]);
            if ($converted > 0) {
                $this->metrics->increment('reengage_registered:'.self::REGISTRATION);
            }
        } catch (Throwable) {
        }
    }

    public function sent(string $kind): void
    {
        $this->metrics->increment('reengage_sent:'.$kind);
    }

    /** @param  array<string, mixed>  $payload */
    public static function kindOf(NotificationType|string $type, array $payload): string
    {
        $type = $type instanceof NotificationType ? $type->value : $type;
        if ($type === NotificationType::LikeReceived->value) {
            return self::LIKE;
        }
        $kind = (string) ($payload['kind'] ?? '');

        return array_key_exists($kind, self::KINDS) ? $kind : self::INACTIVE_5;
    }
}
