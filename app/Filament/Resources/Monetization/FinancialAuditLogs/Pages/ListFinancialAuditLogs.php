<?php

namespace App\Filament\Resources\Monetization\FinancialAuditLogs\Pages;

use App\Filament\Resources\Monetization\FinancialAuditLogs\FinancialAuditLogResource;
use Filament\Resources\Pages\ListRecords;

class ListFinancialAuditLogs extends ListRecords
{
    protected static string $resource = FinancialAuditLogResource::class;

    protected static ?string $title = 'Financial audit log';
}
