<?php

namespace App\Filament\Resources\Monetization\AdCampaigns\Pages;

use App\Filament\Resources\Monetization\AdCampaigns\AdCampaignResource;
use App\Filament\Resources\Monetization\AdCampaigns\AdCampaignSaver;
use App\Filament\Support\Access;
use App\Filament\Support\MonetizationAudit;
use App\Models\AdCampaign;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateAdCampaign extends CreateRecord
{
    protected static string $resource = AdCampaignResource::class;

    protected static bool $canCreateAnother = false;

    /** A new campaign is always a draft by the signed-in administrator; status and counters are never taken from the form. */
    protected function handleRecordCreation(array $data): Model
    {
        $admin = Access::require('ads.manage');
        $attributes = AdCampaignSaver::attributes($data);

        $campaign = AdCampaign::query()->create($attributes + [
            'status' => 'draft', 'created_by_id' => $admin->id, 'content_edited_by_id' => $admin->id, 'content_version' => 1, 'impressions_count' => 0, 'clicks_count' => 0,
        ]);
        MonetizationAudit::both('ad.create', $campaign, ['name' => $campaign->name, 'kind' => $campaign->kind], $admin->id);

        return $campaign;
    }

    protected function getRedirectUrl(): string
    {
        return AdCampaignResource::getUrl('view', ['record' => $this->getRecord()]);
    }
}
