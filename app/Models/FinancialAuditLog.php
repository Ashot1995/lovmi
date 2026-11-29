<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $action
 * @property int|null $admin_user_id
 * @property string|null $subject_type
 * @property int|null $subject_id
 * @property array<array-key, mixed> $metadata
 * @property Carbon $created_at
 */
class FinancialAuditLog extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['metadata' => 'array', 'created_at' => 'datetime'];
    }
}
