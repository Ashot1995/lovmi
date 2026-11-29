<?php

namespace App\Filament\Resources\Reports\Pages;

use App\Filament\Resources\Reports\ReportActions;
use App\Filament\Resources\Reports\ReportResource;
use App\Services\AuditLogger;
use Filament\Resources\Pages\ViewRecord;

class ViewReport extends ViewRecord
{
    public function mount(int|string $record): void
    {
        parent::mount($record);

        // Shows member profile data and free text: recorded as sensitive access.
        app(AuditLogger::class)->log('report.view', $this->getRecord());
    }

    protected static string $resource = ReportResource::class;

    public function getTitle(): string
    {
        return 'Report '.$this->getRecord()->public_id;
    }

    protected function getHeaderActions(): array
    {
        return ReportActions::all();
    }
}
