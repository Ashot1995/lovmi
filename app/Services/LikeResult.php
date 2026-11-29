<?php

namespace App\Services;

use App\Models\DatingMatch;

final class LikeResult
{
    public const CREATED = 'created';

    public const DUPLICATE = 'duplicate';

    public const LIMIT_REACHED = 'limit_reached';

    public const UNAVAILABLE = 'unavailable';

    /** Premium's anti-spam ceiling on "unlimited" likes was reached for today. */
    public const SAFETY_LIMIT = 'safety_limit';

    /** No Super Like available (none included today and no purchased balance). */
    public const NO_SUPER_LIKES = 'no_super_likes';

    public function __construct(
        public readonly string $status,
        public readonly int $remaining,
        public readonly int $limit,
        public readonly ?DatingMatch $match = null,
        public readonly bool $matchCreated = false,
        /** Premium: the free counter does not apply. */
        public readonly bool $unlimited = false,
        /** Where the like came from: free, premium, extra (purchased), super. */
        public readonly ?string $source = null,
    ) {}

    public function created(): bool
    {
        return $this->status === self::CREATED;
    }
}
