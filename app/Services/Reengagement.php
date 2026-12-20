<?php

namespace App\Services;

use App\Enums\NotificationType;
use App\Models\User;
use App\Monetization\Features;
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
 * After those, the ongoing reminders keep going for as long as the member stays away (see ongoingStep()):
 * one per step of the schedule, each for a reason that is true at that moment, the reasons and their texts
 * taking turns so that two messages in a row are never the same.
 *
 * Tracking (admin panel → Re-engagement): daily counters per kind (sent, failed, clicked, returned,
 * registrations completed). The counters hold no member identifiers; the notification row keeps the moments for 30 days.
 */
class Reengagement
{
    public const INACTIVE_5 = 'inactive_5';

    public const LIKE = 'like';

    public const NEW_PROFILES = 'new_profiles';

    public const REGISTRATION = 'registration';

    public const INACTIVE_10 = 'inactive_10';

    public const ONGOING_LIKES = 'ongoing_likes';

    public const ONGOING_NEW_PROFILES = 'ongoing_new_profiles';

    public const ONGOING_DISCOVER = 'ongoing_discover';

    /** The ongoing reminders' reasons, in the order they take turns. */
    public const ONGOING = [self::ONGOING_LIKES, self::ONGOING_NEW_PROFILES, self::ONGOING_DISCOVER];

    /** Texts per ongoing reason and language; they alternate from one step to the next. */
    public const ONGOING_VARIANTS = 2;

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
        self::ONGOING_LIKES => [null, null, 'buttons.see_likes', 'likes'],
        self::ONGOING_NEW_PROFILES => [null, null, 'buttons.see_new_people', 'search'],
        self::ONGOING_DISCOVER => [null, null, 'buttons.keep_browsing', 'search'],
    ];

    /** The longest silence first: one message per run, the most fitting one. */
    private const DAY_PRIORITY = [self::INACTIVE_10, self::INACTIVE_5, self::NEW_PROFILES];

    /** An unfinished registration is reminded again after this many hours, for as long as it stays unfinished. */
    public const REGISTRATION_REPEAT_HOURS = 24;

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

    /**
     * The admin's text for this language, or the built-in translation. Plain text (escaped when sent).
     * $variant picks one of an ongoing reason's texts (0 = the first).
     */
    public function text(string $kind, string $locale, int $variant = 0): string
    {
        $suffix = self::variantSuffix($kind, $variant);

        return $this->campaigns()[$kind]['texts'][$locale.$suffix] ?? (string) __('bot.reengage.'.$kind.$suffix, [], $locale);
    }

    /** '' for the first text of a kind, '_2' for an ongoing reason's second one. */
    public static function variantSuffix(string $kind, int $variant): string
    {
        $variant = in_array($kind, self::ONGOING, true) ? $variant % self::ONGOING_VARIANTS : 0;

        return $variant > 0 ? '_'.($variant + 1) : '';
    }

    /**
     * The ongoing schedule's step a member idle for $idle days is on: [step number from 0, its day], or null
     * before the first step. The days are the start, then the configured gaps, then one every "repeat" days
     * for as long as the member stays away.
     *
     * @return array{0: int, 1: int}|null
     */
    public function ongoingStep(float $idle): ?array
    {
        $day = $this->settings->int('reengagement.ongoing_start_days');
        if ($idle < $day) {
            return null;
        }
        $gaps = array_values(array_filter(array_map('intval', (array) config('lovmi.notifications.reengagement_ongoing_gaps_days')), fn (int $gap) => $gap > 0));
        $repeat = $this->settings->int('reengagement.ongoing_repeat_days');
        for ($step = 0; ; $step++) {
            $next = $day + ($gaps[$step] ?? $repeat);
            if ($idle < $next) {
                return [$step, $day];
            }
            $day = $next;
        }
    }

    /**
     * The reason and text for an ongoing step: the reasons take turns (the step decides which is tried first),
     * and only one that is true for this member now is used. Null when there is nothing true to say.
     *
     * @param  list<string>  $kinds  the enabled ongoing kinds
     * @return array{0: string, 1: int}|null [kind, text variant]
     */
    private function ongoingReason(User $user, int $step, array $kinds): ?array
    {
        $count = count(self::ONGOING);
        for ($i = 0; $i < $count; $i++) {
            $kind = self::ONGOING[($step + $i) % $count];
            if (in_array($kind, $kinds, true) && $this->hasSomethingToShow($user, $kind)) {
                return [$kind, $step % self::ONGOING_VARIANTS];
            }
        }

        return null;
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
        $ongoing = array_values(array_filter(self::ONGOING, fn (string $kind) => $this->enabled($kind)));
        if ($kinds === [] && $ongoing === []) {
            return;
        }
        $catchUp = max(1, (int) config('lovmi.notifications.reengagement_catch_up_days'));
        $thresholds = array_map(fn (string $kind) => $this->threshold($kind), $kinds);
        $shortest = $thresholds;
        if ($ongoing !== []) {
            $shortest[] = $this->settings->int('reengagement.ongoing_start_days');
        }
        $interval = $this->settings->int('reengagement.min_interval_days');
        $now = CarbonImmutable::now();
        // The run is daily at a fixed time, and a member is stamped a little after it starts: with slack, "2 days"
        // means the run two days later, not three.
        $lastAllowed = $now->subDays($interval)->addHours(6);

        User::query()->where('status', 'active')->whereNull('bot_blocked_at')->whereNotNull('telegram_id')
            ->where('last_active_at', '<=', $now->subDays(min($shortest)))
            // Without ongoing reminders nobody silent for longer than the last threshold is looked at.
            ->when($ongoing === [], fn ($query) => $query->where('last_active_at', '>', $now->subDays(max($thresholds) + $catchUp)))
            ->where(fn ($query) => $query->whereNull('last_reminded_at')->orWhere('last_reminded_at', '<=', $lastAllowed))
            ->whereHas('notificationPreferences', fn ($query) => $query->where('reminders', true))
            ->chunkById(200, function ($users) use ($kinds, $ongoing, $catchUp, $now, $lastAllowed, &$sent) {
                foreach ($users as $user) {
                    $idle = $user->last_active_at->diffInSeconds($now, true) / 86400;
                    // What is due for this long a silence: an ongoing step first (the longest silence), then the
                    // day-based kinds. Most long-silent members are between two steps: nothing more is read for them.
                    $step = $ongoing === [] ? null : $this->ongoingStep($idle);
                    if ($step !== null && $idle >= $step[1] + $catchUp) {
                        $step = null;
                    }
                    $due = array_values(array_filter($kinds, fn (string $kind) => $idle >= $this->threshold($kind) && $idle < $this->threshold($kind) + $catchUp));
                    if ($step === null && $due === []) {
                        continue;
                    }
                    $user->loadMissing(['profile', 'preferences', 'notificationPreferences']);
                    // In quiet hours now: not this time (a later run within the window still can), turn not used.
                    if ($user->notificationPreferences?->isQuietNow()) {
                        continue;
                    }
                    // [kind, dedupe key, payload extras] in the order they are tried; the first one possible is sent.
                    $candidates = [];
                    if ($step !== null) {
                        // One message per step, whichever reason it carries.
                        $key = 're:ongoing:'.$user->id.':'.$user->last_active_at->getTimestamp().':'.$step[0];
                        $reason = DB::table('notifications')->where('dedupe_key', $key)->exists() ? null : $this->ongoingReason($user, $step[0], $ongoing);
                        if ($reason !== null) {
                            $candidates[] = [$reason[0], $key, ['step' => $step[0], 'variant' => $reason[1]]];
                        }
                    }
                    foreach ($due as $kind) {
                        $candidates[] = [$kind, $this->periodKey($kind, $user), []];
                    }
                    foreach ($candidates as [$kind, $key, $extra]) {
                        if ($extra === [] && (DB::table('notifications')->where('dedupe_key', $key)->exists() || ! $this->hasSomethingToShow($user, $kind))) {
                            continue;
                        }
                        // Claims the member's turn first (a second, overlapping run finds it taken).
                        $claimed = User::query()->whereKey($user->id)
                            ->where(fn ($query) => $query->whereNull('last_reminded_at')->orWhere('last_reminded_at', '<=', $lastAllowed))
                            ->update(['last_reminded_at' => now()]);
                        if ($claimed === 1 && $this->queue($user, $kind, $key, $extra)) {
                            $sent[$kind]++;
                        }
                        break; // one message per member and run
                    }
                }
            });
    }

    /**
     * Unfinished registrations: a reminder once the member has been away for the threshold, then one every
     * REGISTRATION_REPEAT_HOURS for as long as the status stays "registering" (it ends with the registration
     * itself, a restriction, a blocked bot, the member's "Reminders" switch, or the prune of abandoned ones).
     *
     * @param  array<string, int>  $sent
     */
    private function runRegistration(array &$sent): void
    {
        if (! $this->enabled(self::REGISTRATION)) {
            return;
        }
        $now = CarbonImmutable::now();
        // An hour of slack: the run is daily at a fixed time and a member is stamped a little after it starts.
        $lastAllowed = $now->subHours(self::REGISTRATION_REPEAT_HOURS - 1);
        $due = fn ($query) => $query->whereNull('last_reminded_at')->orWhere('last_reminded_at', '<=', $lastAllowed);

        User::query()->where('status', 'registering')->whereNull('bot_blocked_at')->whereNotNull('telegram_id')
            ->whereNull('underage_locked_at')
            ->where('last_active_at', '<=', $now->subHours($this->threshold(self::REGISTRATION)))
            ->where($due)
            ->with('notificationPreferences')
            ->chunkById(200, function ($users) use ($now, $due, &$sent) {
                foreach ($users as $user) {
                    $prefs = $user->notificationPreferences;
                    // Switched off, or quiet hours now: not this time (the turn is not used).
                    if ($prefs !== null && (! $prefs->reminders || $prefs->isQuietNow())) {
                        continue;
                    }
                    // Never twice in the same period: the claim, and one row per member and day.
                    $claimed = User::query()->whereKey($user->id)->where('status', 'registering')->where($due)->update(['last_reminded_at' => now()]);
                    if ($claimed === 1 && $this->queue($user, self::REGISTRATION, 're:'.self::REGISTRATION.':'.$user->id.':'.$now->format('Ymd'))) {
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

    /** @param  array<string, int>  $extra  an ongoing reminder's step and text variant */
    private function queue(User $user, string $kind, string $key, array $extra = []): bool
    {
        $queued = $this->notifications->notify($user, NotificationType::Reengagement, $key, [
            'kind' => $kind,
            // The activity this message refers to: if the member comes back before it is delivered, it is dropped.
            'idle_since' => $user->last_active_at?->getTimestamp(),
        ] + $extra);

        return $queued;
    }

    /**
     * Never an empty promise: "discover people" only when there is someone to discover now, "new connections"
     * only when a matching profile was published after the member's last visit, "someone liked you" only while
     * a like really is waiting for the member and "who liked me" can be opened.
     */
    public function hasSomethingToShow(User $user, string $kind): bool
    {
        return match ($kind) {
            self::NEW_PROFILES, self::ONGOING_NEW_PROFILES => $user->last_active_at !== null && $this->discovery->next($user, $user->last_active_at) !== null,
            self::INACTIVE_5, self::INACTIVE_10, self::ONGOING_DISCOVER => $this->discovery->next($user) !== null,
            self::ONGOING_LIKES => $user->isActive() && app(Features::class)->mode('who_liked_me') !== 'disabled'
                && $this->discovery->receivedLikes($user)->exists(),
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

    /** A message that could not be delivered: Telegram refused it, or the member has blocked the bot. */
    public function failed(string $kind): void
    {
        $this->metrics->increment('reengage_failed:'.$kind);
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
