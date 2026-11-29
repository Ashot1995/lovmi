<?php

namespace Tests\Feature\Bot;

use App\Models\Block;
use App\Models\DailyLikeUsage;
use App\Models\DatingMatch;
use App\Models\Like;
use App\Models\Profile;
use App\Models\ProfileSkip;
use App\Models\Referral;
use App\Models\User;
use App\Monetization\Features;
use App\Services\AccountDeletionService;
use App\Services\DailyLikeAllowance;
use App\Services\LikeResult;
use App\Services\LikeService;
use App\Services\MatchService;
use App\Telegram\UpdateProcessor;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class LikeLimitTest extends TestCase
{
    use RefreshDatabase;

    private User $liker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeTelegram();
        $this->liker = User::factory()->member(['gender' => 'man'])->create();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function targets(int $count): array
    {
        return User::factory()->count($count)->member()->create()->all();
    }

    private function like(User $target, ?User $liker = null): LikeResult
    {
        return app(LikeService::class)->like($liker ?? $this->liker, $target);
    }

    private function used(?User $user = null): int
    {
        return app(DailyLikeAllowance::class)->used($user ?? $this->liker);
    }

    public function test_first_like_succeeds_and_consumes_one(): void
    {
        [$target] = $this->targets(1);
        $result = $this->like($target);

        $this->assertSame(LikeResult::CREATED, $result->status);
        $this->assertSame(19, $result->remaining);
        $this->assertSame(20, $result->limit);
        $this->assertSame(1, $this->used());
        $this->assertDatabaseHas('likes', ['liker_id' => $this->liker->id, 'liked_id' => $target->id]);
    }

    public function test_exactly_twenty_likes_succeed_and_the_twenty_first_is_rejected(): void
    {
        $targets = $this->targets(21);

        foreach (array_slice($targets, 0, 20) as $i => $target) {
            $result = $this->like($target);
            $this->assertSame(LikeResult::CREATED, $result->status, "like #{$i}");
            $this->assertSame(19 - $i, $result->remaining);
        }

        $result = $this->like($targets[20]);
        $this->assertSame(LikeResult::LIMIT_REACHED, $result->status);
        $this->assertSame(0, $result->remaining);
        $this->assertSame(20, Like::query()->where('liker_id', $this->liker->id)->count());
        $this->assertSame(20, $this->used());
        $this->assertDatabaseMissing('likes', ['liked_id' => $targets[20]->id]);
    }

    public function test_duplicate_like_does_not_consume_allowance(): void
    {
        [$target] = $this->targets(1);
        $this->like($target);
        $again = $this->like($target);

        $this->assertSame(LikeResult::DUPLICATE, $again->status);
        $this->assertSame(1, $this->used());
        $this->assertSame(1, Like::query()->count());
    }

    public function test_repeated_telegram_callbacks_consume_one_like_and_advance_once(): void
    {
        [$a, $b] = $this->targets(2);
        config(['lovmi.discovery.weights.jitter' => 0]);
        $this->sendText($this->liker, '/search');
        $first = User::query()->where('public_id', $this->liker->conversationState->data['candidate'])->first();

        foreach (range(1, 5) as $i) {
            $this->tap($this->liker, 'd:like:'.$first->public_id);
        }

        $this->assertSame(1, $this->used());
        $this->assertSame(1, Like::query()->count());
        // One card for /search and exactly one more after the first tap.
        $this->assertCount(2, $this->telegramCalls('sendPhoto'));
    }

    public function test_same_update_delivered_twice_is_processed_once(): void
    {
        [$target] = $this->targets(1);
        $update = ['update_id' => 424242, 'callback_query' => [
            'id' => 'cb-dup', 'from' => $this->tgFrom($this->liker), 'data' => 'd:like:'.$target->public_id,
            'message' => ['message_id' => 1, 'date' => time(), 'chat' => ['id' => $this->liker->telegram_id, 'type' => 'private']],
        ]];
        $processor = app(UpdateProcessor::class);

        $this->assertSame('processed', $processor->ingest($update));
        $this->assertSame('duplicate', $processor->ingest($update));
        $this->assertSame(1, $this->used());
    }

    public function test_skipping_and_viewing_photos_do_not_consume_likes(): void
    {
        [$a, $b] = $this->targets(2);
        $this->tap($this->liker, 'd:skip:'.$a->public_id);
        $this->tap($this->liker, 'd:photos:'.$b->public_id);

        $this->assertSame(0, $this->used());
        $this->assertSame(1, ProfileSkip::query()->count());
        $this->assertSame(0, DailyLikeUsage::query()->count());
    }

    public function test_receiving_likes_and_matches_does_not_consume_allowance(): void
    {
        [$other] = $this->targets(1);
        $this->like($this->liker, $other);            // received like
        $this->assertSame(0, $this->used());

        $result = $this->like($other);                 // like back -> match
        $this->assertTrue($result->matchCreated);
        $this->assertSame(1, $this->used());           // one for the like, nothing extra for the match
        $this->assertSame(1, $this->used($other));
    }

    public function test_like_to_unavailable_profile_fails_without_consuming(): void
    {
        [$banned, $blocked] = $this->targets(2);
        $banned->update(['status' => 'banned']);
        Block::query()->create(['blocker_id' => $blocked->id, 'blocked_id' => $this->liker->id, 'created_at' => now()]);

        $this->assertSame(LikeResult::UNAVAILABLE, $this->like($banned)->status);
        $this->assertSame(LikeResult::UNAVAILABLE, $this->like($blocked)->status);
        $this->assertSame(LikeResult::UNAVAILABLE, $this->like($this->liker)->status);
        $this->assertSame(0, $this->used());
        $this->assertSame(0, Like::query()->count());
    }

    public function test_failed_transaction_rolls_back_like_and_allowance(): void
    {
        [$target] = $this->targets(1);
        $this->like($this->liker, $target); // so the next like tries to create a match

        $this->app->bind(MatchService::class, fn () => new class extends MatchService
        {
            public function createForPair(int $a, int $b): DatingMatch
            {
                throw new RuntimeException('simulated failure after the like was written');
            }
        });
        $this->app->forgetInstance(LikeService::class);

        try {
            $this->like($target);
            $this->fail('Expected the simulated failure.');
        } catch (RuntimeException) {
        }

        $this->assertSame(0, $this->used());
        $this->assertDatabaseMissing('likes', ['liker_id' => $this->liker->id]);
        $this->assertSame(0, DatingMatch::query()->count());
    }

    public function test_allowance_resets_on_the_next_calendar_day_without_any_scheduler(): void
    {
        Carbon::setTestNow('2026-12-01 10:00:00 UTC');
        CarbonImmutable::setTestNow('2026-12-01 10:00:00 UTC');
        $targets = $this->targets(22);
        foreach (array_slice($targets, 0, 20) as $target) {
            $this->like($target);
        }
        $this->assertSame(LikeResult::LIMIT_REACHED, $this->like($targets[20])->status);

        // No command, job or scheduler runs here: only the clock moves.
        Carbon::setTestNow('2026-12-02 00:00:01 UTC');
        CarbonImmutable::setTestNow('2026-12-02 00:00:01 UTC');

        $this->assertSame(20, app(DailyLikeAllowance::class)->remaining($this->liker));
        $this->assertSame(LikeResult::CREATED, $this->like($targets[20])->status);
        $this->assertSame(1, $this->used());
        $this->assertSame(2, DailyLikeUsage::query()->count());
    }

    public function test_reset_happens_exactly_at_midnight_utc(): void
    {
        $targets = $this->targets(21);
        Carbon::setTestNow('2026-12-01 23:59:59 UTC');
        CarbonImmutable::setTestNow('2026-12-01 23:59:59 UTC');
        foreach (array_slice($targets, 0, 20) as $target) {
            $this->like($target);
        }
        $this->assertSame(0, app(DailyLikeAllowance::class)->remaining($this->liker));

        Carbon::setTestNow('2026-12-02 00:00:00 UTC');
        CarbonImmutable::setTestNow('2026-12-02 00:00:00 UTC');
        $this->assertSame(20, app(DailyLikeAllowance::class)->remaining($this->liker));
    }

    public function test_reset_timezone_is_configurable(): void
    {
        config(['lovmi.likes.reset_timezone' => 'Asia/Yerevan']); // UTC+4
        $allowance = app(DailyLikeAllowance::class);

        CarbonImmutable::setTestNow('2026-12-01 19:59:59 UTC');
        $this->assertSame('2026-12-01', $allowance->today());
        CarbonImmutable::setTestNow('2026-12-01 20:00:00 UTC');
        $this->assertSame('2026-12-02', $allowance->today());

        config(['lovmi.likes.reset_timezone' => 'UTC']);
        $this->assertSame('2026-12-01', $allowance->today());
    }

    public function test_browsing_continues_after_the_limit_is_reached(): void
    {
        $targets = $this->targets(23);
        foreach (array_slice($targets, 0, 20) as $target) {
            $this->like($target);
        }

        $this->sendText($this->liker, '/search');
        $shown = $this->liker->conversationState->data['candidate'];
        $this->assertStringContainsString('Likes remaining today: 0/20', $this->telegramCalls('sendPhoto')[0][1]['caption']);

        $this->tap($this->liker, 'd:like:'.$shown);
        $this->assertSent('You have used all 20 likes for today.');
        $this->assertSent('You can continue browsing profiles. Your likes will become available again tomorrow.');
        $this->assertSame(20, Like::query()->count());

        // Skipping still works and shows the next profile.
        $this->tap($this->liker, 'd:skip:'.$shown);
        $this->assertCount(2, $this->telegramCalls('sendPhoto'));
        $this->assertNotSame($shown, $this->liker->conversationState->fresh()->data['candidate']);
    }

    public function test_removing_a_like_does_not_restore_allowance(): void
    {
        [$target] = $this->targets(1);
        $this->like($target);
        Like::query()->delete();

        $this->assertSame(1, $this->used());
        $this->assertSame(19, app(DailyLikeAllowance::class)->remaining($this->liker));
    }

    public function test_recreating_the_profile_does_not_reset_allowance(): void
    {
        $targets = $this->targets(21);
        foreach (array_slice($targets, 0, 20) as $target) {
            $this->like($target);
        }
        $telegramId = $this->liker->telegram_id;

        app(AccountDeletionService::class)->delete($this->liker);
        $this->assertSame(0, Like::query()->where('liker_id', $this->liker->id)->count());

        // The same Telegram account comes back and registers again.
        $this->sendText($telegramId, '/start');
        $reborn = User::query()->where('telegram_id', $telegramId)->firstOrFail();
        $this->assertNotSame($this->liker->id, $reborn->id);
        $reborn->update(['status' => 'active', 'contact_consent_at' => now(), 'contact_method' => 'username']);
        Profile::query()->create([
            'user_id' => $reborn->id, 'display_name' => 'Again', 'birth_date' => now()->subYears(30)->toDateString(), 'gender' => 'man',
            'country_code' => 'AM', 'photos_count' => 1, 'is_complete' => true, 'moderation_status' => 'approved',
        ]);

        $this->assertSame(0, app(DailyLikeAllowance::class)->remaining($reborn));
        $this->assertSame(LikeResult::LIMIT_REACHED, $this->like($targets[20], $reborn->fresh())->status);
    }

    public function test_referrals_do_not_increase_the_limit(): void
    {
        foreach (range(1, 3) as $i) {
            $friend = User::factory()->create();
            Referral::query()->create(['referrer_id' => $this->liker->id, 'referred_user_id' => $friend->id, 'link_used_at' => now(), 'profile_completed_at' => now(), 'activated_at' => now()]);
        }

        $this->assertSame(20, app(DailyLikeAllowance::class)->limit());
        $this->assertSame(20, app(DailyLikeAllowance::class)->remaining($this->liker));
    }

    public function test_database_constraint_refuses_a_counter_above_quota(): void
    {
        [$target] = $this->targets(1);
        $this->like($target);

        $this->expectException(QueryException::class);
        DailyLikeUsage::query()->update(['used' => 21]);
    }

    public function test_database_constraint_refuses_a_duplicate_like_row(): void
    {
        [$target] = $this->targets(1);
        $this->like($target);

        $this->expectException(UniqueConstraintViolationException::class);
        Like::query()->create(['liker_id' => $this->liker->id, 'liked_id' => $target->id, 'usage_date' => now()->toDateString(), 'created_at' => now()]);
    }

    public function test_limit_is_the_same_for_every_member(): void
    {
        $other = User::factory()->member()->create();

        $this->assertSame(20, app(DailyLikeAllowance::class)->remaining($this->liker));
        $this->assertSame(20, app(DailyLikeAllowance::class)->remaining($other));
        // Purchases are off by default: nobody can buy their way past the free limit.
        $this->assertFalse(app(Features::class)->paymentsOpen());
        $this->assertFalse(app(Features::class)->purchasable('extra_likes'));
    }
}
