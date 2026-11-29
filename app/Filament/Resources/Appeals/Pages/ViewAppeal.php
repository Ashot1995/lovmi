<?php

namespace App\Filament\Resources\Appeals\Pages;

use App\Filament\Resources\Appeals\AppealResource;
use App\Services\AuditLogger;
use Filament\Resources\Pages\ViewRecord;

class ViewAppeal extends ViewRecord
{
    public function mount(int|string $record): void
    {
        parent::mount($record);

        // Shows member profile data and free text: recorded as sensitive access.
        app(AuditLogger::class)->log('appeal.view', $this->getRecord());
    }

    protected static string $resource = AppealResource::class;

    protected function getHeaderActions(): array
    {
        return AppealResource::decisionActions();
    }
}
