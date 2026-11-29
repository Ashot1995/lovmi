<?php

namespace App\Filament\Resources\ProfileReviews\Pages;

use App\Filament\Resources\ProfileReviews\ProfileReviewResource;
use Filament\Resources\Pages\ListRecords;

class ListProfileReviews extends ListRecords
{
    protected static string $resource = ProfileReviewResource::class;

    protected static ?string $title = 'Profile review';
}
