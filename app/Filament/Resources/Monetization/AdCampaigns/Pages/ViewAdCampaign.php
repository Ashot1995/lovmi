<?php

namespace App\Filament\Resources\Monetization\AdCampaigns\Pages;

use App\Filament\Resources\Monetization\AdCampaigns\AdCampaignActions;
use App\Filament\Resources\Monetization\AdCampaigns\AdCampaignResource;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewAdCampaign extends ViewRecord
{
    protected static string $resource = AdCampaignResource::class;

    public function getTitle(): string
    {
        return 'Campaign: '.$this->getRecord()->name;
    }

    protected function getHeaderActions(): array
    {
        return [EditAction::make(), ...AdCampaignActions::all()];
    }
}
