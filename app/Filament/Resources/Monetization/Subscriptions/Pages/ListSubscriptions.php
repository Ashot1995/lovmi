<?php

namespace App\Filament\Resources\Monetization\Subscriptions\Pages;

use App\Filament\Resources\Monetization\Subscriptions\SubscriptionResource;
use Filament\Resources\Pages\ListRecords;

class ListSubscriptions extends ListRecords
{
    protected static string $resource = SubscriptionResource::class;
}
