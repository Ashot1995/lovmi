<?php

namespace App\Filament\Resources\Monetization\Subscriptions\Pages;

use App\Filament\Resources\Monetization\Subscriptions\SubscriptionActions;
use App\Filament\Resources\Monetization\Subscriptions\SubscriptionResource;
use Filament\Resources\Pages\ViewRecord;

class ViewSubscription extends ViewRecord
{
    protected static string $resource = SubscriptionResource::class;

    public function getTitle(): string
    {
        return 'Subscription #'.$this->getRecord()->id;
    }

    protected function getHeaderActions(): array
    {
        return SubscriptionActions::all();
    }
}
