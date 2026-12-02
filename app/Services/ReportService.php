<?php

namespace App\Services;

use App\Enums\ModerationActionType;
use App\Enums\ModerationStatus;
use App\Enums\ReportCategory;
use App\Models\Like;
use App\Models\ModerationAction;
use App\Models\Report;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

class ReportService
{
    public function __construct(
        private readonly Settings $settings,
        private readonly Metrics $metrics,
        private readonly NotificationService $notifications,
        private readonly AuditLogger $audit,
    ) {}

    public function tooMany(User $reporter): bool
    {
        return RateLimiter::tooManyAttempts('reports:'.$reporter->id, (int) config('lovmi.rate_limits.reports.max'));
    }

    /**
     * Files a report. A second report by the same person about the same member while the first is
     * still open updates that report instead of creating a new one.
     */
    public function create(User $reporter, ?User $target, ReportCategory $category, ?string $description, string $context = 'general'): ?Report
    {
        if ($this->tooMany($reporter) || ($target !== null && $target->id === $reporter->id)) {
            return null;
        }
        RateLimiter::hit('reports:'.$reporter->id, (int) config('lovmi.rate_limits.reports.per_seconds'));

        $description = $description === null ? null : mb_substr(trim($description), 0, 1000);
        $description = $description === '' ? null : $description;
        // 💌 A personal message the reported person sent the reporter with a like is kept with the report, so
        // moderators see what was written (the like itself may disappear, e.g. after a block).
        $note = $target === null ? null : Like::query()->where('liker_id', $target->id)->where('liked_id', $reporter->id)->value('message');
        if ($note !== null) {
            $description = mb_substr('💌 «'.$note.'»'.($description !== null ? "\n\n".$description : ''), 0, 1000);
        }

        $report = DB::transaction(function () use ($reporter, $target, $category, $description, $context) {
            if ($target !== null) {
                $open = Report::query()->where('reporter_id', $reporter->id)->where('reported_user_id', $target->id)
                    ->whereIn('status', ['pending', 'in_review'])->lockForUpdate()->first();
                if ($open) {
                    $open->update([
                        'category' => $category,
                        'priority' => max($open->priority, $category->priority()),
                        'description' => $description ?? $open->description,
                    ]);

                    return $open;
                }
            }

            $report = Report::query()->create([
                'public_id' => Str::lower(Str::random(12)),
                'reporter_id' => $reporter->id,
                'reported_user_id' => $target?->id,
                'category' => $category,
                'description' => $description,
                'context' => $context,
                'priority' => $category->priority(),
                'status' => 'pending',
            ]);

            if ($target !== null) {
                $this->holdIfHeavilyReported($target);
            }

            return $report;
        });

        $this->metrics->increment('reports');

        return $report;
    }

    public function addDescription(User $reporter, string $publicId, string $description): bool
    {
        return Report::query()->where('public_id', $publicId)->where('reporter_id', $reporter->id)
            ->whereIn('status', ['pending', 'in_review'])
            ->update(['description' => mb_substr(trim($description), 0, 1000)]) === 1;
    }

    /** Several independent open reports take a profile out of discovery until a human looks at it. */
    /** Also run when a profile is published: reports carried over from a deleted account still count. */
    public function holdIfHeavilyReported(User $target): void
    {
        // Lock first, then count: a report filed at the same moment has committed by the time the
        // lock is granted, so simultaneous reports cannot both miss the threshold. A moderator
        // decision committed meanwhile also wins over the automatic hold.
        $profile = $target->profile()->lockForUpdate()->first();
        $reporters = Report::query()->where('reported_user_id', $target->id)
            ->whereIn('status', ['pending', 'in_review'])->distinct()->count('reporter_id');
        if ($profile === null || $reporters < $this->settings->int('moderation.auto_hide_reports')
            || ! in_array($profile->moderation_status, [ModerationStatus::Pending, ModerationStatus::Approved], true)) {
            return;
        }

        $profile->update(['moderation_status' => ModerationStatus::Held, 'review_requested_at' => now()]);
        $action = ModerationAction::query()->create([
            'user_id' => $target->id,
            'action' => ModerationActionType::AutoHide,
            'reason' => "Automatically held after {$reporters} open reports.",
            'created_at' => now(),
        ]);
        $this->audit->log('moderation.auto_hide', $target, ['action_id' => $action->id, 'reports' => $reporters, 'system' => true], null);
        // No silent restrictions: the member is told and can appeal.
        $this->notifications->moderation($target, 'profile_held', (string) $action->id);
    }
}
