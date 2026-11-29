<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $public_id
 * @property int $user_low_id
 * @property int $user_high_id
 * @property string $status
 * @property int|null $ended_by_id
 * @property string|null $ended_reason
 * @property Carbon|null $ended_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class DatingMatch extends Model
{
    protected $table = 'matches';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'ended_at' => 'datetime',
        ];
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    public function involves(User $user): bool
    {
        return $this->user_low_id === $user->id || $this->user_high_id === $user->id;
    }

    public function otherUserId(User $user): int
    {
        return $this->user_low_id === $user->id ? $this->user_high_id : $this->user_low_id;
    }
}
