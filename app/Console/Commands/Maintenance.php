<?php

namespace App\Console\Commands;

use App\Enums\NotificationType;
use App\Http\Controllers\Admin\ExportController;
use App\Jobs\SendNotification;
use App\Models\User;
use App\Monetization\PaymentProcessor;
use App\Monetization\Reconciliation;
use App\Monetization\SubscriptionService;
use App\Services\AccountDeletionService;
use App\Services\DiscoveryService;
use App\Services\ModerationService;
use App\Services\NotificationService;
use App\Telegram\TelegramClient;
use App\Telegram\UpdateProcessor;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class Maintenance extends Command
{
    protected $signature = 'lovmi:maintain {task : prune, suspensions, reminders, notifications, payments or reconcile}';

    protected $description = 'Scheduled housekeeping. None of these tasks is needed for the daily like limit.';

    public function handle(): int
    {
        return match ($this->argument('task')) {
            'prune' => $this->prune(),
            'suspensions' => $this->suspensions(),
            'reminders' => $this->reminders(),
            'notifications' => $this->notifications(),
            'payments' => $this->payments(),
            'reconcile' => $this->reconcile(),
            default => self::INVALID,
        };
    }

    /** Applies the retention periods from config/lovmi.php. */
    private function prune(): int
    {
        $retention = config('lovmi.retention');
        $counts = [
            'telegram_updates' => DB::table('telegram_updates')->where('received_at', '<', now()->subDays($retention['telegram_updates_days']))->delete(),
            'notifications' => DB::table('notifications')->where('created_at', '<', now()->subDays($retention['notifications_days']))->delete(),
            // Export files are fetched within minutes and deleted when sent; leftovers go after a day.
            'exports' => collect(Storage::disk('local')->allFiles(ExportController::DIR))
                ->filter(fn (string $file): bool => Storage::disk('local')->lastModified($file) < now()->subDay()->getTimestamp())
                ->each(fn (string $file) => Storage::disk('local')->delete($file))->count(),
            'payment_events' => DB::table('payment_events')->whereIn('status', ['processed', 'refunded'])
                ->where('created_at', '<', now()->subDays($retention['payment_events_days'] ?? 400))->delete(),
            'ad_impressions' => DB::table('ad_impressions')->where('created_at', '<', now()->subDays($retention['notifications_days']))->delete(),
            'audit_logs' => DB::table('audit_logs')->where('created_at', '<', now()->subDays($retention['audit_logs_days']))->delete(),
            'conversation_states' => DB::table('conversation_states')->where('flow', '!=', 'registration')->where('updated_at', '<', now()->subDays($retention['conversation_state_days']))->delete(),
            'daily_like_usage' => DB::table('daily_like_usage')->where('usage_date', '<', now()->subDays(90)->toDateString())->delete(),
            'abandoned_registrations' => app(AccountDeletionService::class)->pruneAbandonedRegistrations((int) $retention['abandoned_registration_days']),
            'deleted_accounts' => app(AccountDeletionService::class)->purgeExpired(),
        ];
        foreach ($counts as $what => $count) {
            $this->line("{$what}: {$count}");
        }

        return self::SUCCESS;
    }

    private function suspensions(): int
    {
        $moderation = app(ModerationService::class);

        User::query()->where('status', 'suspended')->where('suspended_until', '<=', now())->chunkById(200, function ($users) use ($moderation) {
            foreach ($users as $user) {
                $moderation->expireSuspension($user); // records, audits and notifies
            }
        });

        return self::SUCCESS;
    }

    /** Optional, honest reminders: only when there really is someone new to see, at most weekly. */
    private function reminders(): int
    {
        $after = (int) config('lovmi.notifications.reminder_after_days');
        $interval = (int) config('lovmi.notifications.reminder_min_interval_days');
        $discovery = app(DiscoveryService::class);
        $notifications = app(NotificationService::class);
        $sent = 0;

        User::query()->where('status', 'active')->whereNull('bot_blocked_at')->whereNotNull('telegram_id')
            ->where('last_active_at', '<', now()->subDays($after))
            ->where(fn ($query) => $query->whereNull('last_reminded_at')->orWhere('last_reminded_at', '<', now()->subDays($interval)))
            ->whereHas('notificationPreferences', fn ($query) => $query->where('reminders', true))
            ->with(['profile', 'preferences'])
            ->chunkById(200, function ($users) use ($discovery, $notifications, &$sent) {
                foreach ($users as $user) {
                    if ($discovery->next($user) === null) {
                        continue;
                    }
                    $user->forceFill(['last_reminded_at' => now()])->save();
                    $notifications->notify($user, NotificationType::Reminder, 'reminder:'.$user->id.':'.now()->format('o-W'));
                    $sent++;
                }
            });

        $this->line("reminders queued: {$sent}");

        return self::SUCCESS;
    }

    /** Re-queues notifications whose job was lost (for example after a Redis restart). */
    private function notifications(): int
    {
        // Only rows whose job is evidently lost: not waiting in a backoff, not freshly claimed.
        $ids = DB::table('notifications')->where('created_at', '>', now()->subDay())
            ->where(fn ($query) => $query
                ->where(fn ($q) => $q->where('status', 'pending')->where('created_at', '<', now()->subMinutes(10))
                    ->where(fn ($w) => $w->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<', now()->subMinutes(5))))
                ->orWhere(fn ($q) => $q->where('status', 'sending')->where('claimed_at', '<', now()->subMinutes(10))))
            ->limit(1000)->pluck('id');
        foreach ($ids as $id) {
            SendNotification::dispatch($id);
        }
        $updates = app(UpdateProcessor::class)->sweep();
        $this->line('notifications requeued: '.$ids->count().', updates requeued: '.$updates['requeued'].', abandoned: '.$updates['abandoned']);

        return self::SUCCESS;
    }

    /** Retries interrupted payment processing, expires subscriptions and old unpaid orders. */
    private function payments(): int
    {
        $retried = app(PaymentProcessor::class)->retryPending();
        $renewalsStopped = app(AccountDeletionService::class)->retryStoppingRenewals();
        $expired = app(SubscriptionService::class)->expireDue();
        $orders = DB::table('payment_orders')->where('status', 'created')->where('expires_at', '<', now()->subDay())
            ->update(['status' => 'expired', 'updated_at' => now()]);
        $this->line("payment events retried: {$retried}, subscriptions expired: {$expired}, orders expired: {$orders}, deleted-account renewals retried: {$renewalsStopped}");

        return self::SUCCESS;
    }

    /** Compares Telegram's Star transactions with recorded payments and recovers missed ones. */
    private function reconcile(): int
    {
        if (! app(TelegramClient::class)->isConfigured()) {
            $this->warn('Telegram is not configured.');

            return self::SUCCESS;
        }
        $result = app(Reconciliation::class)->run();
        $this->line(json_encode(['checked' => $result['checked'], 'recovered' => $result['recovered'], 'refunds_seen' => $result['refunds_seen'], 'missing_at_telegram' => count($result['missing_at_telegram'])]));

        return self::SUCCESS;
    }
}
