<?php

namespace Database\Factories;

use App\Enums\ReportCategory;
use App\Models\Report;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<Report> */
class ReportFactory extends Factory
{
    protected $model = Report::class;

    public function definition(): array
    {
        return [
            'public_id' => Str::lower(Str::random(12)),
            'category' => ReportCategory::Spam,
            'priority' => ReportCategory::Spam->priority(),
            'status' => 'pending',
            'context' => 'discovery',
        ];
    }
}
