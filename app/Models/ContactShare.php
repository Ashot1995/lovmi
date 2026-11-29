<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ContactShare extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'shared_at' => 'datetime',
        ];
    }
}
