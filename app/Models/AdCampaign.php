<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $name
 * @property string|null $advertiser
 * @property string $status
 * @property string $kind
 * @property string $text
 * @property string|null $image_path
 * @property string|null $image_file_id
 * @property string|null $button_label
 * @property string|null $url
 * @property Carbon|null $starts_at
 * @property Carbon|null $ends_at
 * @property string|null $country_code
 * @property int|null $city_id
 * @property int|null $max_impressions
 * @property int $max_per_user_per_day
 * @property int $impressions_count
 * @property int $clicks_count
 * @property int|null $created_by_id
 * @property int|null $reviewed_by_id
 * @property Carbon|null $reviewed_at
 * @property string|null $review_note
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property int $content_version
 * @property int|null $content_edited_by_id
 */
class AdCampaign extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'ends_at' => 'datetime', 'reviewed_at' => 'datetime'];
    }

    /** @return BelongsTo<City, $this> */
    public function city(): BelongsTo
    {
        return $this->belongsTo(City::class);
    }
}
