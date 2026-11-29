<?php

namespace App\Filament\Support;

use App\Enums\AppealStatus;
use App\Enums\ModerationActionType;
use App\Enums\ModerationStatus;
use App\Enums\ReportStatus;
use App\Enums\UserStatus;
use BackedEnum;
use Illuminate\Support\Str;

/** Human labels and badge colours for the enums shown in the panel. */
class Labels
{
    public static function of(BackedEnum|string|null $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return Str::headline($value instanceof BackedEnum ? (string) $value->value : $value);
    }

    /**
     * @param  class-string<BackedEnum>  $enum
     * @return array<string, string>
     */
    public static function options(string $enum): array
    {
        return collect($enum::cases())->mapWithKeys(fn (BackedEnum $case): array => [$case->value => static::of($case)])->all();
    }

    public static function color(mixed $value): string
    {
        return match ($value) {
            UserStatus::Active, ModerationStatus::Approved, ReportStatus::Resolved, AppealStatus::Accepted,
            ModerationActionType::Restore, ModerationActionType::ProfileApprove => 'success',
            UserStatus::Suspended, ModerationStatus::Pending, ModerationStatus::Held, ModerationStatus::Resubmitted, ReportStatus::Pending, AppealStatus::Pending,
            ModerationActionType::Warning, ModerationActionType::Suspend, ModerationActionType::AutoHide => 'warning',
            UserStatus::Banned, ModerationStatus::Rejected, AppealStatus::Rejected,
            ModerationActionType::Ban, ModerationActionType::ProfileReject, ModerationActionType::PhotoRemove => 'danger',
            ReportStatus::InReview => 'info',
            default => 'gray',
        };
    }

    public static function priorityColor(int $priority): string
    {
        return match (true) {
            $priority >= 90 => 'danger',
            $priority >= 50 => 'warning',
            default => 'gray',
        };
    }
}
