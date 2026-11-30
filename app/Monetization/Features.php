<?php

namespace App\Monetization;

use App\Models\FeatureFlag;
use App\Models\Product;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;

/**
 * Runtime feature switches, stored in feature_flags and editable in the admin panel (no deploy).
 *
 * Access modes:
 *   disabled          nobody
 *   everyone          every member, free
 *   premium           Premium members only
 *   purchase          anyone, by individual purchase
 *   premium_purchase  included for Premium, purchasable for everyone else
 *   enabled           on (for switches without an audience, e.g. ads, payments)
 */
class Features
{
    /** key => [allowed modes, label] */
    public const CATALOG = [
        'payments' => [['disabled', 'enabled'], 'Master switch: new purchases'],
        'emergency_stop' => [['disabled', 'enabled'], 'Emergency stop: refuse all payment checkouts'],
        'premium' => [['disabled', 'enabled'], 'Premium subscription can be bought'],
        'who_liked_me' => [['disabled', 'everyone', 'premium'], 'See who liked you'],
        // No "disabled": match notifications always reach everyone; this governs the "My matches" list.
        'my_matches' => [['everyone', 'premium'], 'My matches list'],
        'undo_skip' => [['disabled', 'everyone', 'premium'], 'Undo last skip'],
        'priority_visibility' => [['disabled', 'premium'], 'Priority visibility for Premium'],
        'boost' => [['disabled', 'purchase'], 'Profile Boost'],
        'super_like' => [['disabled', 'premium', 'purchase', 'premium_purchase'], 'Super Like'],
        'extra_likes' => [['disabled', 'purchase'], 'Additional likes packs'],
        'ads' => [['disabled', 'enabled'], 'Sponsored placements (never shown to Premium)'],
        'filter_city' => [['disabled', 'everyone', 'premium'], 'Filter: specific city'],
        'filter_recently_active' => [['disabled', 'everyone', 'premium'], 'Filter: recently active'],
        'filter_intention' => [['disabled', 'everyone', 'premium'], 'Filter: relationship intention'],
        'filter_languages' => [['disabled', 'everyone', 'premium'], 'Filter: languages'],
        'filter_interests' => [['disabled', 'everyone', 'premium'], 'Filter: interests'],
        'filter_height' => [['disabled', 'everyone', 'premium'], 'Filter: height'],
        'filter_has_bio' => [['disabled', 'everyone', 'premium'], 'Filter: has a biography'],
        'filter_min_photos' => [['disabled', 'everyone', 'premium'], 'Filter: minimum photos'],
    ];

    public const FILTERS = ['filter_city', 'filter_recently_active', 'filter_intention', 'filter_languages', 'filter_interests', 'filter_height', 'filter_has_bio', 'filter_min_photos'];

    private const CACHE = 'lovmi:feature_flags';

    public function __construct(private readonly Membership $membership) {}

    public function mode(string $key): string
    {
        if (! isset(self::CATALOG[$key])) {
            throw new InvalidArgumentException("Unknown feature {$key}");
        }
        $modes = Cache::remember(self::CACHE, 30, fn () => FeatureFlag::query()->pluck('mode', 'key')->all());
        $allowed = self::CATALOG[$key][0];
        // A missing row or an unknown stored value fails safe: "disabled" where the feature has that mode,
        // otherwise its first (least restrictive) mode, e.g. "everyone" for the matches list — never a dead end.
        $safe = in_array('disabled', $allowed, true) ? 'disabled' : $allowed[0];
        $mode = $modes[$key] ?? $safe;

        return in_array($mode, $allowed, true) ? $mode : $safe;
    }

    public function isOn(string $key): bool
    {
        return $this->mode($key) !== 'disabled';
    }

    /** New purchases may be started (master switch on, no emergency stop). */
    public function paymentsOpen(): bool
    {
        return $this->mode('payments') === 'enabled' && $this->mode('emergency_stop') === 'disabled';
    }

    /** Checkout of an already-created order may proceed (only the emergency stop refuses). */
    public function checkoutAllowed(): bool
    {
        return $this->mode('emergency_stop') === 'disabled';
    }

    /** Can this member use the feature without buying anything? */
    /** Sections that are Premium-only, but open to everyone while Premium cannot be bought at all. */
    public const PREMIUM_SECTIONS = ['my_matches', 'who_liked_me'];

    public function includedFor(string $key, User $user): bool
    {
        return match ($this->mode($key)) {
            'everyone', 'enabled' => true,
            // A Premium-only section is never a dead end: while Premium is not on sale, everyone may open it.
            'premium', 'premium_purchase' => $this->membership->isPremium($user)
                || (in_array($key, self::PREMIUM_SECTIONS, true) && ! $this->premiumOnSale()),
            default => false,
        };
    }

    /** Premium can be bought right now: Premium switched on, payments open, an active Premium product. */
    public function premiumOnSale(): bool
    {
        return $this->mode('premium') === 'enabled' && $this->paymentsOpen()
            && Product::query()->where('kind', 'subscription')->where('is_active', true)->exists();
    }

    /** Is the feature sold individually right now? */
    public function purchasable(string $key): bool
    {
        return in_array($this->mode($key), ['purchase', 'premium_purchase'], true) && $this->paymentsOpen();
    }

    public function set(string $key, string $mode, ?int $adminId): void
    {
        if (! isset(self::CATALOG[$key]) || ! in_array($mode, self::CATALOG[$key][0], true)) {
            throw new InvalidArgumentException("Mode {$mode} is not allowed for {$key}");
        }
        $before = $this->mode($key);
        FeatureFlag::query()->updateOrCreate(['key' => $key], ['mode' => $mode, 'updated_by_id' => $adminId]);
        Cache::forget(self::CACHE);
        app(AuditLogger::class)->log('feature.set', null, ['key' => $key, 'from' => $before, 'to' => $mode], $adminId);
        app(FinancialAudit::class)->log('feature.set', null, ['key' => $key, 'from' => $before, 'to' => $mode], $adminId);
    }

    public function flush(): void
    {
        Cache::forget(self::CACHE);
    }
}
