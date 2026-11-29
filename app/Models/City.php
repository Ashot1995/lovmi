<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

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
