<?php

namespace App\Filament\Resources\Monetization\Products\Pages;

use App\Filament\Resources\Monetization\Products\ProductActions;
use App\Filament\Resources\Monetization\Products\ProductResource;
use Filament\Resources\Pages\ViewRecord;

class ViewProduct extends ViewRecord
{
    protected static string $resource = ProductResource::class;

    public function getTitle(): string
    {
        return 'Product '.$this->getRecord()->code;
    }

    protected function getHeaderActions(): array
    {
        return ProductActions::all();
    }
}
