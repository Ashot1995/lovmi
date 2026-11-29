<?php

namespace App\Services;

use App\Models\DatingMatch;

final class LikeResult
{
    public const CREATED = 'created';
    public const DUPLICATE = 'duplicate';
    public const LIMIT_REACHED = 'limit_reached';
    public const UNAVAILABLE = 'unavailable';

    public function __construct(
        public readonly string $status,
        public readonly int $remaining,
        public readonly int $limit,
        public readonly ?DatingMatch $match = null,
        public readonly bool $matchCreated = false,
    ) {}

    public function created(): bool
    {
        return $this->status === self::CREATED;
    }
}
