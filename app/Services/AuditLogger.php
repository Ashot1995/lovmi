<?php

namespace App\Services;

use App\Models\AuditLog;
use Illuminate\Database\Eloquent\Model;

class AuditLogger
{
    /** Metadata must never contain message bodies, profile text, credentials or tokens. */
    public function log(string $action, ?Model $subject = null, array $metadata = [], ?int $adminId = null): void
    {
        AuditLog::query()->create([
            'admin_user_id' => $adminId ?? auth('admin')->id(),
            'action' => $action,
            'subject_type' => $subject ? class_basename($subject) : null,
            'subject_id' => $subject?->getKey(),
            'metadata' => $metadata,
            'ip_address' => app()->runningInConsole() ? null : request()->ip(),
            'created_at' => now(),
        ]);
    }
}
