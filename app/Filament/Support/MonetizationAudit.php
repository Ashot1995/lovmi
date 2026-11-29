<?php

namespace App\Filament\Support;

use App\Monetization\FinancialAudit;
use App\Services\AuditLogger;
use Illuminate\Database\Eloquent\Model;

/**
 * Panel-side audit for monetisation changes. Writes the general audit log and, unless the called
 * service already wrote it, the financial audit log. Metadata holds ids and values only.
 */
class MonetizationAudit
{
    /** Both trails (for changes made directly by the panel, where no service logs anything). */
    public static function both(string $action, ?Model $subject, array $metadata, int $adminId): void
    {
        app(AuditLogger::class)->log($action, $subject, $metadata, $adminId);
        app(FinancialAudit::class)->log($action, $subject, $metadata, $adminId);
        MonetizationStats::forget();
    }

    /** General audit log only (the service called already wrote the financial trail). */
    public static function general(string $action, ?Model $subject, array $metadata, int $adminId): void
    {
        app(AuditLogger::class)->log($action, $subject, $metadata, $adminId);
        MonetizationStats::forget();
    }
}
