<?php

namespace Tests\Feature;

use App\Enums\ReportCategory;
use App\Models\AdminUser;
use App\Models\DailyLikeUsage;
use App\Models\DatingMatch;
use App\Models\Like;
use App\Models\Notification;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Subscription;
use App\Models\User;
use App\Monetization\Balances;
use App\Monetization\Features;
use App\Monetization\InvoicePayload;
use App\Monetization\OrderService;
use App\Monetization\PaymentProcessor;
use App\Services\AccountDeletionService;
use App\Services\BlockService;
use App\Services\IdentityHasher;
use App\Services\LikeService;
use App\Services\ModerationService;
use App\Services\ReportService;
use App\Services\UserResolver;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Real concurrency: every like runs in its own OS process with its own PostgreSQL connection,
 * all released at the same instant. Data is committed (no wrapping test transaction), so the
 * row lock, advisory lock and constraints are exercised exactly as in production.
 */
class ConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    /**
     * Each test starts from migrate:fresh (committed data is needed across forked processes). No rollback
     * afterwards: the next test rebuilds the schema anyway, and rolling back the age migration is refused
     * on purpose while profiles registered with an age exist (no birth dates are invented).
     */
    public function runDatabaseMigrations(): void
    {
        $this->beforeRefreshingDatabase();
        $this->refreshTestDatabase();
        $this->afterRefreshingDatabase();
        $this->beforeApplicationDestroyed(fn () => RefreshDatabaseState::$migrated = false);
    }

    protected function setUp(): void
    {
        parent::setUp();
        if (! function_exists('pcntl_fork')) {
            $this->markTestSkipped('pcntl is required for multi-process tests.');
        }
        $this->fakeTelegram();
    }

    /**
     * Runs each job in a forked child and returns the like status each child reported.
     *
     * @param  list<array{0: int, 1: int}>  $jobs  [liker id, target id]
     * @return list<string>
     */
    private function race(array $jobs): array
    {
        $startAt = microtime(true) + 0.6;
        $dir = sys_get_temp_dir().'/lovmi-race-'.bin2hex(random_bytes(4));
        mkdir($dir);
        DB::disconnect();
        $pids = [];

        foreach ($jobs as $index => [$likerId, $targetId]) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                // Child: fresh connection, wait for the starting gun, like, report, exit hard.
                $status = 'error';
                try {
                    DB::purge();
                    DB::reconnect();
                    usleep(max(0, (int) (($startAt - microtime(true)) * 1_000_000)));
                    $status = app(LikeService::class)->like(User::query()->findOrFail($likerId), User::query()->findOrFail($targetId))->status;
                } catch (\Throwable $e) {
                    $status = 'error:'.$e::class;
                }
                file_put_contents("{$dir}/{$index}", $status);
                posix_kill(getmypid(), SIGKILL);
            }
            $pids[] = $pid;
        }

        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $unused);
        }
        DB::reconnect();

        $results = [];
        foreach (array_keys($jobs) as $index) {
            $results[] = is_file("{$dir}/{$index}") ? file_get_contents("{$dir}/{$index}") : 'no-result';
            @unlink("{$dir}/{$index}");
        }
        @rmdir($dir);

        return $results;
    }

    public function test_forty_simultaneous_likes_create_exactly_twenty(): void
    {
        $liker = User::factory()->member(['gender' => 'man'])->create();
        $targets = User::factory()->count(40)->member()->create();

        $results = $this->race($targets->map(fn (User $target) => [$liker->id, $target->id])->all());

        $counts = array_count_values($results);
        $this->assertSame(20, $counts['created'] ?? 0, json_encode($counts));
        $this->assertSame(20, $counts['limit_reached'] ?? 0, json_encode($counts));
        $this->assertSame(20, Like::query()->where('liker_id', $liker->id)->count());
        $this->assertSame(20, (int) DailyLikeUsage::query()->where('identity_hash', $liker->identity_hash)->value('used'));
        $this->assertSame(1, DailyLikeUsage::query()->count());
    }

    public function test_limit_holds_when_the_member_starts_near_the_limit(): void
    {
        $liker = User::factory()->member(['gender' => 'man'])->create();
        $warmup = User::factory()->count(18)->member()->create();
        foreach ($warmup as $target) {
            app(LikeService::class)->like($liker, $target);
        }
        $targets = User::factory()->count(15)->member()->create();

        $results = $this->race($targets->map(fn (User $target) => [$liker->id, $target->id])->all());

        $this->assertSame(2, array_count_values($results)['created'] ?? 0);
        $this->assertSame(20, Like::query()->where('liker_id', $liker->id)->count());
        $this->assertSame(20, (int) DailyLikeUsage::query()->value('used'));
    }

    public function test_simultaneous_identical_likes_create_one_like_and_consume_one(): void
    {
        $liker = User::factory()->member(['gender' => 'man'])->create();
        $target = User::factory()->member()->create();

        $results = $this->race(array_fill(0, 12, [$liker->id, $target->id]));

        $counts = array_count_values($results);
        $this->assertSame(1, $counts['created'] ?? 0, json_encode($counts));
        $this->assertSame(11, $counts['duplicate'] ?? 0, json_encode($counts));
        $this->assertSame(1, Like::query()->count());
        $this->assertSame(1, (int) DailyLikeUsage::query()->value('used'));
    }

    public function test_simultaneous_mutual_likes_create_exactly_one_match(): void
    {
        // Repeated to give a race every chance to show up.
        foreach (range(1, 6) as $round) {
            $a = User::factory()->member(['gender' => 'man'])->create();
            $b = User::factory()->member()->create();

            $results = $this->race([[$a->id, $b->id], [$b->id, $a->id]]);

            $this->assertSame(['created', 'created'], $results, "round {$round}");
            $this->assertSame(1, DatingMatch::query()->where('user_low_id', min($a->id, $b->id))->where('user_high_id', max($a->id, $b->id))->count(), "round {$round}");
            $this->assertSame(2, Like::query()->whereIn('liker_id', [$a->id, $b->id])->count());
            // One match notification per member, never two.
            $this->assertSame(2, Notification::query()->where('type', 'match_created')->whereIn('user_id', [$a->id, $b->id])->count(), "round {$round}");
        }
    }

    public function test_many_members_liking_one_profile_do_not_block_each_other(): void
    {
        $target = User::factory()->member()->create();
        $likers = User::factory()->count(25)->member(['gender' => 'man'])->create();

        $results = $this->race($likers->map(fn (User $liker) => [$liker->id, $target->id])->all());

        $this->assertSame(['created' => 25], array_count_values($results));
        $this->assertSame(25, Like::query()->where('liked_id', $target->id)->count());
        $this->assertSame(25, DailyLikeUsage::query()->where('used', 1)->count());
    }

    /**
     * Runs arbitrary closures in forked children released at the same instant.
     *
     * @param  list<callable(): string>  $jobs
     * @return list<string>
     */
    private function raceCallables(array $jobs): array
    {
        $startAt = microtime(true) + 0.6;
        $dir = sys_get_temp_dir().'/lovmi-race-'.bin2hex(random_bytes(4));
        mkdir($dir);
        DB::disconnect();
        $pids = [];
        foreach ($jobs as $index => $job) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                try {
                    DB::purge();
                    DB::reconnect();
                    usleep(max(0, (int) (($startAt - microtime(true)) * 1_000_000)));
                    $status = $job();
                } catch (\Throwable $e) {
                    $status = 'error:'.$e::class.':'.substr($e->getMessage(), 0, 80);
                }
                file_put_contents("{$dir}/{$index}", $status);
                posix_kill(getmypid(), SIGKILL);
            }
            $pids[] = $pid;
        }
        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $unused);
        }
        DB::reconnect();
        $results = [];
        foreach (array_keys($jobs) as $index) {
            $results[] = is_file("{$dir}/{$index}") ? file_get_contents("{$dir}/{$index}") : 'no-result';
            @unlink("{$dir}/{$index}");
        }
        @rmdir($dir);

        return $results;
    }

    public function test_account_deletion_racing_block_and_report_never_deadlocks(): void
    {
        config(['lovmi.moderation.auto_hide_reports' => 2]);

        foreach (range(1, 8) as $round) {
            $leaver = User::factory()->member()->create();
            $x = User::factory()->member(['gender' => 'man'])->create();
            $y = User::factory()->member(['gender' => 'man'])->create();
            $z = User::factory()->member(['gender' => 'man'])->create();
            // A match with x (block path ends it), a pending like from y, an earlier report from z.
            app(LikeService::class)->like($x, $leaver);
            app(LikeService::class)->like($leaver, $x);
            app(LikeService::class)->like($y, $leaver);
            app(ReportService::class)->create($z, $leaver, ReportCategory::Spam, null);
            $match = DatingMatch::query()->where('user_low_id', min($x->id, $leaver->id))->where('user_high_id', max($x->id, $leaver->id))->firstOrFail();
            $ids = [$leaver->id, $x->id, $y->id, $match->id];

            $results = $this->raceCallables([
                fn () => app(AccountDeletionService::class)->delete(User::query()->findOrFail($ids[0])) ? 'deleted' : 'not-deleted',
                fn () => app(BlockService::class)->block(User::query()->findOrFail($ids[1]), User::query()->findOrFail($ids[0])) ? 'blocked' : 'noop',
                fn () => (app(ReportService::class)->create(User::query()->findOrFail($ids[2]), User::query()->findOrFail($ids[0]), ReportCategory::Fake, null) ? 'reported' : 'noop'),
            ]);

            $context = "round {$round}: ".implode(' | ', $results);
            // Each child must report a real outcome: a crash ("no-result") or an error fails the test.
            $this->assertSame('deleted', $results[0], $context);
            $this->assertContains($results[1], ['blocked', 'noop'], $context);
            $this->assertContains($results[2], ['reported', 'noop'], $context);
            $this->assertSame('deleted', User::query()->find($ids[0])->status->value, "round {$round}");
        }
    }

    public function test_reregistration_racing_a_ban_of_the_old_account_always_ends_banned(): void
    {
        $admin = AdminUser::factory()->role('moderator')->create();

        foreach (range(1, 8) as $round) {
            $telegramId = 7_400_000_000 + $round;
            $old = User::factory()->member()->create(['telegram_id' => $telegramId, 'identity_hash' => app(IdentityHasher::class)->hash($telegramId)]);
            app(AccountDeletionService::class)->delete($old);
            [$oldId, $adminId] = [$old->id, $admin->id];

            $results = $this->raceCallables([
                fn () => app(ModerationService::class)->ban(User::query()->findOrFail($oldId), AdminUser::query()->findOrFail($adminId), 'Scam') ? 'banned' : 'noop',
                fn () => app(UserResolver::class)->resolve(['id' => $telegramId, 'is_bot' => false, 'first_name' => 'T'])[0]->status->value,
            ]);

            $this->assertSame('banned', $results[0], "round {$round}: ".implode(' | ', $results));
            $new = User::query()->where('telegram_id', $telegramId)->firstOrFail();
            $this->assertSame('banned', $new->status->value, "round {$round}: ".implode(' | ', $results));
        }
    }

    public function test_simultaneous_reports_at_the_threshold_hold_the_profile(): void
    {
        config(['lovmi.moderation.auto_hide_reports' => 5]);

        foreach (range(1, 5) as $round) {
            $target = User::factory()->member()->create();
            foreach (User::factory()->count(3)->member(['gender' => 'man'])->create() as $reporter) {
                app(ReportService::class)->create($reporter, $target, ReportCategory::Fake, null);
            }
            $late = User::factory()->count(2)->member(['gender' => 'man'])->create()->modelKeys();
            $targetId = $target->id;

            $results = $this->raceCallables(array_map(fn (int $id) => fn () => app(ReportService::class)
                ->create(User::query()->findOrFail($id), User::query()->findOrFail($targetId), ReportCategory::Fake, null) ? 'reported' : 'noop', $late));

            $this->assertSame(['reported', 'reported'], $results, "round {$round}");
            $this->assertSame('held', $target->profile->fresh()->moderation_status->value, "round {$round}");
        }
    }

    // --- monetisation -----------------------------------------------------------------------------

    public function test_simultaneous_likes_cannot_overspend_purchased_likes(): void
    {
        $liker = User::factory()->member(['gender' => 'man'])->create();
        foreach (User::factory()->count(20)->member()->create() as $t) {
            app(LikeService::class)->like($liker, $t);
        }
        app(Balances::class)->credit($liker->identity_hash, 'extra_likes', 5, 'grant');
        $targets = User::factory()->count(12)->member()->create();

        $results = $this->race($targets->map(fn (User $t) => [$liker->id, $t->id])->all());

        $this->assertSame(5, array_count_values($results)['created'] ?? 0, json_encode(array_count_values($results)));
        $this->assertSame(0, app(Balances::class)->get($liker->identity_hash, 'extra_likes'));
        $this->assertSame(25, Like::query()->where('liker_id', $liker->id)->count());
        $this->assertSame(20, (int) DailyLikeUsage::query()->value('used'), 'the free counter never exceeds 20');
    }

    public function test_simultaneous_super_likes_cannot_overspend(): void
    {
        $liker = User::factory()->member(['gender' => 'man'])->create();
        app(Balances::class)->credit($liker->identity_hash, 'super_likes', 2, 'grant');
        $ids = User::factory()->count(6)->member()->create()->modelKeys();
        $likerId = $liker->id;

        $results = $this->raceCallables(array_map(fn (int $id) => fn () => app(LikeService::class)
            ->superLike(User::query()->findOrFail($likerId), User::query()->findOrFail($id))->status, $ids));

        $this->assertSame(2, array_count_values($results)['created'] ?? 0, json_encode($results));
        $this->assertSame(4, array_count_values($results)['no_super_likes'] ?? 0, json_encode($results));
        $this->assertSame(0, app(Balances::class)->get($liker->identity_hash, 'super_likes'));
    }

    public function test_simultaneous_premium_likes_are_all_accepted_and_never_touch_the_free_counter(): void
    {
        $liker = User::factory()->member(['gender' => 'man'])->create();
        Subscription::query()->create(['user_id' => $liker->id, 'identity_hash' => $liker->identity_hash, 'source' => 'complimentary',
            'status' => 'active', 'started_at' => now(), 'current_period_end' => now()->addDays(30)]);
        $targets = User::factory()->count(30)->member()->create();

        $results = $this->race($targets->map(fn (User $t) => [$liker->id, $t->id])->all());

        $this->assertSame(['created' => 30], array_count_values($results));
        $this->assertSame(0, (int) DailyLikeUsage::query()->value('used'));
        $this->assertSame(30, (int) DailyLikeUsage::query()->value('premium_used'));
    }

    public function test_the_same_payment_processed_by_parallel_workers_is_granted_once(): void
    {
        $member = User::factory()->member()->create();
        app(Features::class)->set('payments', 'enabled', null);
        Product::query()->update(['is_active' => true]);
        [, $order] = app(OrderService::class)->create($member, Product::query()->where('code', 'extra_likes_10')->firstOrFail());
        $payment = ['currency' => 'XTR', 'total_amount' => $order->stars, 'invoice_payload' => InvoicePayload::make($order->public_id), 'telegram_payment_charge_id' => 'parallel-charge-1'];
        $tgId = $member->telegram_id;

        $results = $this->raceCallables(array_fill(0, 8, fn () => app(PaymentProcessor::class)->receivePayment($payment, $tgId)?->status ?? 'none'));

        foreach ($results as $r) {
            $this->assertSame('processed', $r, json_encode($results));
        }
        $this->assertSame(1, Payment::query()->count());
        $this->assertSame(10, app(Balances::class)->get($member->identity_hash, 'extra_likes'));
        $this->assertSame(1, DB::table('balance_ledger')->where('reason', 'purchase')->count());
    }
}
