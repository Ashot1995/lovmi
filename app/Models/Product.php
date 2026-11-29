<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Product extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function prices(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(ProductPrice::class)->orderByDesc('id');
    }

    /** The price new orders use. Earlier prices stay attached to the orders created with them. */
    public function currentPrice(): ?ProductPrice
    {
        return $this->prices()->first();
    }
}
