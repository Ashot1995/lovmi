<?php

namespace App\Monetization;

use App\Models\FinancialAuditLog;
use Illuminate\Database\Eloquent\Model;

/** Append-only trail of every financial and monetisation-configuration action. Ids only, no personal data. */
class FinancialAudit
{
    public function log(string $action, ?Model $subject = null, array $metadata = [], ?int $adminId = null): void
    {
        FinancialAuditLog::query()->create([
            'action' => $action,
            'admin_user_id' => $adminId,
            'subject_type' => $subject ? class_basename($subject) : null,
            'subject_id' => $subject?->getKey(),
            'metadata' => $metadata,
            'created_at' => now(),
        ]);
    }
}
