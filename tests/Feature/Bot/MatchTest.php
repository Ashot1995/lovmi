<?php

namespace Tests\Feature\Bot;

use App\Enums\UserStatus;
use App\Jobs\SendNotification;
use App\Models\DatingMatch;
use App\Models\Like;
use App\Models\Notification;
use App\Models\User;
use App\Services\BlockService;
use App\Services\DailyLikeAllowance;
use App\Services\DiscoveryService;
use App\Services\LikeService;
use App\Services\MatchService;
use App\Services\NotificationService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MatchTest extends TestCase
{
    use RefreshDatabase;

    private User $ara;

    private User $anna;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeTelegram();
        $this->openPremiumSections();
        $this->ara = User::factory()->member(['gender' => 'man', 'display_name' => 'Ara'])->create();
        $this->anna = User::factory()->member(['display_name' => 'Anna'])->create();
    }

    private function match(): DatingMatch
    {
        app(LikeService::class)->like($this->ara, $this->anna);
        app(LikeService::class)->like($this->anna, $this->ara);

        return DatingMatch::query()->firstOrFail();
    }

    public function test_one_sided_like_creates_no_match_and_notifies_without_revealing_who(): void
    {
        $result = app(LikeService::class)->like($this->ara, $this->anna);

        $this->assertFalse($result->matchCreated);
        $this->assertSame(0, DatingMatch::query()->count());
        $this->assertSent('Someone liked you', $this->anna);
        $this->assertNotSent('Ara', $this->anna);
    }

    public function test_mutual_like_creates_one_match_and_notifies_both(): void
    {
        $match = $this->match();

        $this->assertSame('active', $match->status);
        $this->assertSame(min($this->ara->id, $this->anna->id), $match->user_low_id);
        $this->assertSent("It's a match", $this->ara);
        $this->assertSent('You and Anna liked each other', $this->ara);
        $this->assertSent('You and Ara liked each other', $this->anna);
        $this->assertSent('Conversations happen directly on Telegram', $this->anna);
        $this->assertSame(2, Notification::query()->where('type', 'match_created')->where('status', 'sent')->count());
    }

    public function test_duplicate_match_is_prevented(): void
    {
        $match = $this->match();
        $again = app(MatchService::class)->createForPair($this->anna->id, $this->ara->id);

        $this->assertSame($match->id, $again->id);
        $this->assertFalse($again->wasRecentlyCreated);
        $this->assertSame(1, DatingMatch::query()->count());

        $this->expectException(QueryException::class);
        DatingMatch::query()->create(['public_id' => 'x', 'user_low_id' => $match->user_high_id, 'user_high_id' => $match->user_low_id]);
    }

    public function test_match_notifications_are_deduplicated(): void
    {
        $match = $this->match();
        app(NotificationService::class)->matchCreated($match);
        app(NotificationService::class)->matchCreated($match);

        $this->assertSame(2, Notification::query()->where('type', 'match_created')->count());
        $this->assertCount(1, array_filter($this->sentTexts($this->ara), fn ($t) => str_contains($t, "It's a match")));

        // Re-running an already sent job sends nothing.
        $id = Notification::query()->where('type', 'match_created')->value('id');
        SendNotification::dispatchSync($id);
        $this->assertCount(1, array_filter($this->sentTexts($this->ara), fn ($t) => str_contains($t, "It's a match")));
    }

    public function test_matches_list_and_match_view(): void
    {
        $match = $this->match();
        $this->sendText($this->ara, '/matches');
        $buttons = collect($this->telegramCalls('sendMessage'))->last()[1]['reply_markup']['inline_keyboard'];
        $this->assertSame('m:view:'.$match->public_id, $buttons[0][0]['callback_data']);
        $this->assertSame('Anna, 25', $buttons[0][0]['text']);

        $this->tap($this->ara, 'm:view:'.$match->public_id);
        $data = collect(collect($this->telegramCalls('sendPhoto'))->last()[1]['reply_markup']['inline_keyboard'])->flatten(1)->pluck('callback_data')->all();
        foreach (['m:unmatch:', 'm:block:', 'm:report:'] as $prefix) {
            $this->assertContains($prefix.$match->public_id, $data);
        }
    }

    public function test_received_likes_section_lists_like_back_and_skip(): void
    {
        $karen = User::factory()->member(['gender' => 'man', 'display_name' => 'Karen'])->create();
        app(LikeService::class)->like($this->ara, $this->anna);
        app(LikeService::class)->like($karen, $this->anna);

        $this->sendText($this->anna, '/likes');
        $card = collect($this->telegramCalls('sendPhoto'))->last()[1];
        $this->assertStringContainsString('<b>Ara, 25</b>', $card['caption']);
        $this->assertStringContainsString('People waiting for your answer: 2', $card['caption']);

        $this->tap($this->anna, 'l:skip:'.$this->ara->public_id);     // skip Ara -> Karen shown
        $this->assertStringContainsString('Karen', collect($this->telegramCalls('sendPhoto'))->last()[1]['caption']);
        $this->assertSame(0, app(DailyLikeAllowance::class)->used($this->anna));

        $this->tap($this->anna, 'l:like:'.$karen->public_id);         // like back -> match, costs one
        $this->assertSame(1, app(DailyLikeAllowance::class)->used($this->anna));
        $this->assertSame(1, DatingMatch::query()->count());
        $this->assertSent('Nobody new has liked you yet', $this->anna);
    }

    public function test_received_likes_cannot_be_used_to_reach_arbitrary_profiles(): void
    {
        $stranger = User::factory()->member(['gender' => 'man'])->create();

        $this->tap($this->anna, 'l:like:'.$stranger->public_id);
        $this->tap($this->anna, 'l:photos:'.$stranger->public_id);
        $this->tap($this->anna, 'l:block:'.$stranger->public_id);

        $this->assertSame(0, Like::query()->count());
        $this->assertSame(0, \DB::table('blocks')->count());
    }

    public function test_unavailable_likers_are_removed_from_received_likes(): void
    {
        app(LikeService::class)->like($this->ara, $this->anna);
        $discovery = app(DiscoveryService::class);
        $this->assertSame(1, $discovery->receivedLikes($this->anna)->count());

        $this->ara->update(['status' => UserStatus::Banned]);
        $this->assertSame(0, $discovery->receivedLikes($this->anna)->count());

        $this->ara->update(['status' => UserStatus::Active]);
        app(BlockService::class)->block($this->anna, $this->ara);
        $this->assertSame(0, $discovery->receivedLikes($this->anna)->count());
    }
}
