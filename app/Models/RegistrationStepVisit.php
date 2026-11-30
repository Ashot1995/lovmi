<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One showing of a registration step's question.
 *
 * @property int $id
 * @property int $journey_id
 * @property string $step
 * @property int $step_index
 * @property Carbon $presented_at
 * @property Carbon|null $left_at
 * @property string|null $outcome
 */
class RegistrationStepVisit extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['presented_at' => 'datetime', 'left_at' => 'datetime', 'step_index' => 'integer'];
    }
}
