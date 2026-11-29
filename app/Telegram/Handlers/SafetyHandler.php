<?php

namespace App\Telegram\Handlers;

use App\Enums\ModerationStatus;
use App\Enums\ReportCategory;
use App\Enums\UserStatus;
use App\Models\Appeal;
use App\Models\User;
use App\Services\BlockService;
use App\Services\DiscoveryService;
use App\Services\Metrics;
use App\Services\ReportService;
use App\Support\Html;
use App\Telegram\Context;
use App\Telegram\Keyboard;
use Illuminate\Support\Facades\RateLimiter;

/** Reporting, blocking from a report, restriction notices and appeals. */
class SafetyHandler
{
    public function __construct(
        private readonly ReportService $reports,
        private readonly BlockService $blocks,
        private readonly DiscoveryService $discovery,
        private readonly Metrics $metrics,
    ) {}

    /** /report without a specific profile: a general safety issue. */
    public function general(Context $ctx, ?string $argument = null): void
    {
        $this->begin($ctx, null, 'general');
    }

    public function begin(Context $ctx, ?User $target, string $context): void
    {
        if ($this->reports->tooMany($ctx->user)) {
            $ctx->answer($ctx->t('safety.report_limit'), true);
            if ($ctx->callback === null) {
                $ctx->send($ctx->t('safety.report_limit'));
            }

            return;
        }

        $ctx->setState('report', 'category', ['target' => $target?->public_id, 'context' => $context]);
        $rows = collect(ReportCategory::cases())
            ->map(fn (ReportCategory $category) => [$ctx->t('report.'.$category->value), 'r:c:'.$category->value])
            ->chunk(2)->map->values()->map->all()->values()->all();
        $rows[] = [[$ctx->t('buttons.cancel'), 'r:x']];
        $ctx->send($ctx->t($target ? 'safety.report_prompt' : 'safety.report_prompt_general'), Keyboard::inline($rows));
    }

    public function callback(Context $ctx, array $args): void
    {
        $action = $args[0] ?? '';

        if ($action === 'start') { // ap:start
            $this->appealStart($ctx);

            return;
        }

        $state = $ctx->state();
        if ($state === null || $state->flow !== 'report') {
            $ctx->answer($ctx->t('errors.expired'), true);
            $ctx->removeButtons();

            return;
        }
        $data = $state->data ?? [];
        $target = isset($data['target']) ? User::query()->where('public_id', $data['target'])->where('status', '!=', 'deleted')->first() : null;

        switch ($action) {
            case 'c':
                $category = ReportCategory::tryFrom($args[1] ?? '');
                if ($category === null || $state->step !== 'category') {
                    return;
                }
                $report = $this->reports->create($ctx->user, $target, $category, null, (string) ($data['context'] ?? 'general'));
                $ctx->removeButtons();
                if ($report === null) {
                    $ctx->clearState();
                    $ctx->send($ctx->t('safety.report_limit'));

                    return;
                }
                // A reported profile is not offered to the reporter again.
                if ($target) {
                    $this->discovery->skip($ctx->user, $target);
                    $this->discovery->dismissLike($ctx->user, $target);
                }
                $ctx->setState('report', 'description', $data + ['report' => $report->public_id]);
                $ctx->send($ctx->t('safety.report_details'), Keyboard::inline(array_values(array_filter([
                    [[$ctx->t('buttons.skip_step'), 'r:done']],
                    $target ? [[$ctx->t('buttons.block_too'), 'r:block']] : null,
                ]))));

                return;

            case 'block':
                if ($target) {
                    $this->blocks->block($ctx->user, $target);
                }
                $this->finish($ctx, $ctx->t('safety.report_thanks_blocked'));

                return;

            case 'done':
                $this->finish($ctx, $ctx->t('safety.report_thanks'));

                return;

            default:
                $ctx->clearState();
                $ctx->removeButtons();
                $ctx->send($ctx->t('common.cancelled'));
        }
    }

    public function message(Context $ctx): void
    {
        $state = $ctx->state();
        $text = $ctx->text();

        if ($state->step !== 'description' || $text === null) {
            $ctx->send($ctx->t('validation.use_buttons'));

            return;
        }

        $this->reports->addDescription($ctx->user, (string) ($state->data['report'] ?? ''), $text);
        $this->finish($ctx, $ctx->t('safety.report_thanks'));
    }

    public function restrictionNotice(Context $ctx): void
    {
        $user = $ctx->user;
        $support = config('lovmi.support_contact');
        $supportLine = $support ? "\n\n".$ctx->t('moderation.support', ['contact' => Html::e($support)]) : '';

        if ($user->underage_locked_at !== null && ! $user->isRestricted()) {
            $ctx->send($ctx->t('registration.underage_locked').$supportLine, Keyboard::remove());

            return;
        }

        $text = $user->status === UserStatus::Banned
            ? $ctx->t('moderation.notice_banned')
            : $ctx->t('moderation.notice_suspended', ['until' => $user->suspended_until?->utc()->format('Y-m-d H:i').' UTC']);

        if ($ctx->state()?->flow !== 'appeal') {
            $ctx->send($ctx->t('moderation.menu_unavailable'), Keyboard::remove());
        }
        $ctx->send($text.$supportLine, Keyboard::inline([[[$ctx->t('buttons.appeal'), 'ap:start']]]));
    }

    private function appealStart(Context $ctx): void
    {
        $user = $ctx->user;
        $status = $user->profile()->first()?->moderation_status;
        $appealable = $user->isRestricted() || in_array($status, [ModerationStatus::Rejected, ModerationStatus::Held, ModerationStatus::Resubmitted], true);

        if (! $appealable) {
            $ctx->answer($ctx->t('moderation.nothing_to_appeal'), true);

            return;
        }
        if (Appeal::query()->where('user_id', $user->id)->where('status', 'pending')->exists()) {
            $ctx->answer($ctx->t('moderation.appeal_pending'), true);

            return;
        }
        if (RateLimiter::tooManyAttempts('appeals:'.$user->id, (int) config('lovmi.rate_limits.appeals.max'))) {
            $ctx->answer($ctx->t('moderation.appeal_limit'), true);

            return;
        }

        $ctx->setState('appeal', 'text');
        // The main-menu keyboard is removed so a tap on it cannot be sent as the appeal.
        $ctx->send($ctx->t('moderation.appeal_prompt'), $user->isRestricted() ? Keyboard::remove() : null);
    }

    public function appealMessage(Context $ctx): void
    {
        $text = $ctx->text();
        if ($text === null || mb_strlen($text) < 10 || mb_strlen($text) > 1500) {
            $ctx->send($ctx->t('moderation.appeal_length'));

            return;
        }

        $user = $ctx->user;
        if (! Appeal::query()->where('user_id', $user->id)->where('status', 'pending')->exists()) {
            RateLimiter::hit('appeals:'.$user->id, (int) config('lovmi.rate_limits.appeals.per_seconds'));
            Appeal::query()->create(['user_id' => $user->id, 'message' => $text, 'status' => 'pending']);
            $this->metrics->increment('appeals');
        }

        $ctx->clearState();
        $ctx->send($ctx->t('moderation.appeal_received'));
    }

    private function finish(Context $ctx, string $text): void
    {
        $ctx->clearState();
        $ctx->removeButtons();
        $ctx->send($text, Keyboard::inline([[[$ctx->t('buttons.keep_browsing'), 'menu:search'], [$ctx->t('buttons.menu'), 'menu:main']]]));
    }
}
