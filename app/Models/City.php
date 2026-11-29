<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $country_code
 * @property string $name_en
 * @property string $name_hy
 * @property string $name_ru
 * @property float $latitude
 * @property float $longitude
 * @property int $population
 */
class City extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['latitude' => 'float', 'longitude' => 'float'];
    }

    public function name(string $locale): string
    {
        return $this->{'name_'.(in_array($locale, ['hy', 'ru', 'en'], true) ? $locale : 'en')};
    }
}
