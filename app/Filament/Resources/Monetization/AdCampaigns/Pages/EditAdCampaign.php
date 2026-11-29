<?php

namespace App\Filament\Resources\Monetization\AdCampaigns\Pages;

use App\Filament\Resources\Monetization\AdCampaigns\AdCampaignResource;
use App\Filament\Resources\Monetization\AdCampaigns\AdCampaignSaver;
use App\Filament\Support\Access;
use App\Filament\Support\MonetizationAudit;
use App\Models\AdCampaign;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class EditAdCampaign extends EditRecord
{
    protected static string $resource = AdCampaignResource::class;

    /** @param  AdCampaign  $record */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $admin = Access::require('ads.manage');

        return DB::transaction(function () use ($record, $data, $admin): AdCampaign {
            $record = AdCampaign::query()->lockForUpdate()->findOrFail($record->getKey());
            abort_if($record->status === 'ended', 409);

            $record->fill(AdCampaignSaver::attributes($data));
            // A new image must be uploaded to Telegram again.
            if ($record->isDirty('image_path')) {
                $record->image_file_id = null;
            }

            $changed = array_keys($record->getDirty());
            $contentChanged = array_intersect($changed, AdCampaignResource::CONTENT_FIELDS) !== [];
            if ($contentChanged) {
                // A pending approval only applies to the version the reviewer saw, and the editor may not approve it.
                $record->forceFill(['content_version' => $record->content_version + 1, 'content_edited_by_id' => $admin->id]);
            }
            $backToReview = $contentChanged && in_array($record->status, ['approved', 'paused'], true);
            if ($backToReview) {
                $from = $record->status;
                $record->forceFill(['status' => 'pending', 'reviewed_by_id' => null, 'reviewed_at' => null, 'review_note' => null]);
            }
            $record->save();

            if ($changed !== []) {
                MonetizationAudit::both('ad.update', $record, ['changed' => array_values(array_diff($changed, ['image_file_id']))]
                    + ($backToReview ? ['status' => ['from' => $from, 'to' => 'pending']] : []), $admin->id);
            }

            return $record;
        });
    }

    protected function getRedirectUrl(): string
    {
        return AdCampaignResource::getUrl('view', ['record' => $this->getRecord()]);
    }
}
