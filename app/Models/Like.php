<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $liker_id
 * @property int $liked_id
 * @property Carbon $usage_date
 * @property Carbon|null $dismissed_at
 * @property Carbon $created_at
 * @property bool $is_super
 * @property string|null $message the personal message sent with a 💌 like
 */
class Like extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'is_super' => 'boolean',
            'created_at' => 'datetime',
            'dismissed_at' => 'datetime',
            'usage_date' => 'date',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function liker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'liker_id');
    }
}
