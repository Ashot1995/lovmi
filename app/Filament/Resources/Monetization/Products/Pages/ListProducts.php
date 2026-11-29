<?php

namespace App\Filament\Resources\Monetization\Products\Pages;

use App\Filament\Resources\Monetization\Products\ProductResource;
use Filament\Resources\Pages\ListRecords;

class ListProducts extends ListRecords
{
    protected static string $resource = ProductResource::class;

    protected static ?string $title = 'Products & pricing';
}
