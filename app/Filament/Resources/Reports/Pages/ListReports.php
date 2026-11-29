<?php

namespace App\Filament\Resources\Reports\Pages;

use App\Enums\ReportStatus;
use App\Filament\Resources\Reports\ReportResource;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListReports extends ListRecords
{
    protected static string $resource = ReportResource::class;

    public function getTabs(): array
    {
        $status = fn (ReportStatus $status): Tab => Tab::make()
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('status', $status));

        return [
            'pending' => $status(ReportStatus::Pending),
            'in_review' => $status(ReportStatus::InReview)->label('In review'),
            'resolved' => $status(ReportStatus::Resolved),
            'dismissed' => $status(ReportStatus::Dismissed),
            'all' => Tab::make(),
        ];
    }

    public function getDefaultActiveTab(): string|int|null
    {
        return 'pending';
    }
}
