<?php

namespace Tests\Feature\Bot;

use App\Enums\UserStatus;
use App\Models\ConversationMessage;
use App\Models\DatingMatch;
use App\Models\Notification;
use App\Models\User;
use App\Services\BlockService;
use App\Services\ChatService;
use App\Services\LikeService;
use App\Services\MatchService;
use App\Services\NotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MatchAndChatTest extends TestCase
{
    use RefreshDatabase;

    private User $ara;

    private User $anna;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeTelegram();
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
        $this->assertSent('You can now start getting to know each other', $this->anna);
        $this->assertSame(2, Notification::query()->where('type', 'match_created')->where('status', 'sent')->count());
    }

    public function test_duplicate_match_is_prevented(): void
    {
        $match = $this->match();
        $again = app(MatchService::class)->createForPair($this->anna->id, $this->ara->id);

        $this->assertSame($match->id, $again->id);
        $this->assertFalse($again->wasRecentlyCreated);
        $this->assertSame(1, DatingMatch::query()->count());

        $this->expectException(\Illuminate\Database\QueryException::class);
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
        \App\Jobs\SendNotification::dispatchSync($id);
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
        foreach (['m:chat:', 'm:share:', 'm:unmatch:', 'm:block:', 'm:report:'] as $prefix) {
            $this->assertContains($prefix.$match->public_id, $data);
        }
    }

    public function test_communication_before_matching_is_rejected(): void
    {
        app(LikeService::class)->like($this->ara, $this->anna); // one-sided only
        $fake = new DatingMatch(['user_low_id' => min($this->ara->id, $this->anna->id), 'user_high_id' => max($this->ara->id, $this->anna->id), 'status' => 'active']);
        $fake->id = 999999;

        $this->assertSame(ChatService::NOT_ALLOWED, app(ChatService::class)->send($this->ara, $fake, 'hello'));
        $this->tap($this->ara, 'chat:open:nonexistent');
        $this->sendText($this->ara, 'hello there');

        $this->assertSame(0, ConversationMessage::query()->count());
        $this->assertNotSent('hello there', $this->anna);
    }

    public function test_communication_after_matching_is_relayed(): void
    {
        $match = $this->match();
        $this->tap($this->ara, 'm:chat:'.$match->public_id);
        $this->assertSent('You are chatting with Anna', $this->ara);

        $this->sendText($this->ara, 'Hi Anna <3 & welcome');

        $this->assertSent("<b>Ara:</b>\nHi Anna &lt;3 &amp; welcome", $this->anna);
        $this->assertSent('✓ Sent', $this->ara);
        // The recipient never receives the sender's Telegram identity.
        $payload = json_encode($this->telegramCalls());
        $this->assertStringNotContainsString($this->ara->telegram_username, $payload);
        // Delivered messages are not retained.
        $this->assertSame(0, ConversationMessage::query()->count());

        // The recipient can answer straight from the notification.
        $this->tap($this->anna, 'chat:open:'.$match->public_id);
        $this->sendText($this->anna, 'Hello Ara');
        $this->assertSent("<b>Anna:</b>\nHello Ara", $this->ara);
    }

    public function test_messages_are_encrypted_at_rest_while_queued(): void
    {
        $match = $this->match();
        \Illuminate\Support\Facades\Queue::fake(); // the message waits for delivery

        app(ChatService::class)->send($this->ara, $match, 'a private sentence');

        $raw = \DB::table('conversation_messages')->value('body');
        $this->assertStringNotContainsString('private sentence', $raw);
        $this->assertSame('a private sentence', ConversationMessage::query()->first()->body);
    }

    public function test_third_party_cannot_access_a_conversation(): void
    {
        $match = $this->match();
        $intruder = User::factory()->member(['gender' => 'man', 'display_name' => 'Mallory'])->create();

        $this->assertNull(app(MatchService::class)->findFor($intruder, $match->public_id));
        $this->assertSame(ChatService::NOT_ALLOWED, app(ChatService::class)->send($intruder, $match, 'let me in'));

        foreach (['m:view:', 'm:chat:', 'chat:open:', 'm:share_yes:', 'm:unmatch_yes:', 'm:block_yes:', 'm:photos:'] as $action) {
            $this->tap($intruder, $action.$match->public_id);
        }
        $this->sendText($intruder, 'let me in');

        $this->assertSame('active', $match->fresh()->status);
        $this->assertSame(0, ConversationMessage::query()->count());
        $this->assertNotSent('let me in');
        $this->assertSame(0, \DB::table('blocks')->count());
        $this->assertCount(0, array_filter($this->sentTexts($intruder), fn ($t) => str_contains($t, 'Anna') || str_contains($t, 'Ara')));
    }

    public function test_unmatching_ends_the_conversation_for_both(): void
    {
        $match = $this->match();
        $this->tap($this->anna, 'm:chat:'.$match->public_id);
        $this->tap($this->ara, 'm:unmatch:'.$match->public_id);
        $this->assertSame('active', $match->fresh()->status); // confirmation first
        $this->tap($this->ara, 'm:unmatch_yes:'.$match->public_id);

        $this->assertSame('ended', $match->fresh()->status);
        $this->assertSame($this->ara->id, $match->fresh()->ended_by_id);
        $this->assertNull($this->anna->conversationState()->first());

        $this->sendText($this->anna, 'are you there?');
        $this->assertNotSent('are you there?', $this->ara);
        $this->assertSame(ChatService::NOT_ALLOWED, app(ChatService::class)->send($this->anna, $match, 'hi'));

        // Unmatched people are not matched again and do not reappear in discovery.
        $this->assertSame(1, DatingMatch::query()->count());
        $this->assertNull(app(\App\Services\DiscoveryService::class)->next($this->ara->fresh(['profile', 'preferences'])));
    }

    public function test_blocking_after_matching_stops_everything(): void
    {
        $match = $this->match();
        $this->tap($this->anna, 'm:block:'.$match->public_id);
        $this->tap($this->anna, 'm:block_yes:'.$match->public_id);

        $this->assertSame('ended', $match->fresh()->status);
        $this->assertTrue(app(BlockService::class)->existsBetween($this->ara->id, $this->anna->id));
        $this->assertSame(ChatService::NOT_ALLOWED, app(ChatService::class)->send($this->ara, $match, 'hey'));
        $this->assertNull(app(\App\Services\DiscoveryService::class)->next($this->ara->fresh(['profile', 'preferences'])));

        $this->sendText($this->anna, '/matches');
        $this->assertSent('You have no matches yet', $this->anna);
    }

    public function test_spam_rate_limit_applies_to_chat(): void
    {
        $match = $this->match();
        config(['lovmi.chat.rate_limit' => ['max' => 3, 'per_seconds' => 60]]);
        $chat = app(ChatService::class);

        foreach (range(1, 3) as $i) {
            $this->assertSame(ChatService::SENT, $chat->send($this->ara, $match, "message {$i}"));
        }
        $this->assertSame(ChatService::RATE_LIMITED, $chat->send($this->ara, $match, 'one too many'));
        $this->assertNotSent('one too many', $this->anna);
    }

    public function test_links_handles_and_phone_numbers_are_not_relayed(): void
    {
        $match = $this->match();
        $chat = app(ChatService::class);

        $this->assertSame('message_links', $chat->send($this->ara, $match, 'join https://example.com/win'));
        $this->assertSame('message_links', $chat->send($this->ara, $match, 'write me @ara_real'));
        $this->assertSame('message_links', $chat->send($this->ara, $match, 'call +374 91 123 456'));
        $this->assertSame('message_length', $chat->send($this->ara, $match, str_repeat('a', 1001)));
        $this->assertSame(0, ConversationMessage::query()->count());
    }

    public function test_only_text_is_accepted_in_chat(): void
    {
        $match = $this->match();
        $this->tap($this->ara, 'm:chat:'.$match->public_id);
        $this->sendPhoto($this->ara, 'chatphoto');

        $this->assertSent('Only text messages', $this->ara);
        $this->assertCount(0, array_filter($this->telegramCalls('sendPhoto'), fn ($c) => $c[1]['chat_id'] == $this->anna->telegram_id));
    }

    public function test_contact_is_shared_only_after_explicit_consent(): void
    {
        $match = $this->match();

        $this->tap($this->ara, 'm:share:'.$match->public_id);
        $this->assertSent('Share your Telegram username', $this->ara);
        $this->assertNotSent('@'.$this->ara->telegram_username, $this->anna);
        $this->assertSame(0, \DB::table('contact_shares')->count());

        $this->tap($this->ara, 'm:share_yes:'.$match->public_id);
        $this->assertSent('Ara shared their Telegram with you: @'.$this->ara->telegram_username, $this->anna);
        $this->assertSame(1, \DB::table('contact_shares')->count());
        // Sharing is one-directional: Anna's username was not revealed.
        $this->assertNotSent('@'.$this->anna->telegram_username, $this->ara);
    }

    public function test_contact_cannot_be_shared_without_a_public_username(): void
    {
        $match = $this->match();
        $this->ara->update(['telegram_username' => null]);
        $this->sendText($this->ara, '/matches', ['username' => null]);
        $this->tap($this->ara, 'm:share_yes:'.$match->public_id);

        $this->assertSame('no_username', app(ChatService::class)->shareContact($this->ara->fresh(), $match));
        $this->assertSame(0, \DB::table('contact_shares')->count());
        $this->assertNotSent((string) $this->ara->telegram_id, $this->anna);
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
        $this->assertSame(0, app(\App\Services\DailyLikeAllowance::class)->used($this->anna));

        $this->tap($this->anna, 'l:like:'.$karen->public_id);         // like back -> match, costs one
        $this->assertSame(1, app(\App\Services\DailyLikeAllowance::class)->used($this->anna));
        $this->assertSame(1, DatingMatch::query()->count());
        $this->assertSent('Nobody new has liked you yet', $this->anna);
    }

    public function test_received_likes_cannot_be_used_to_reach_arbitrary_profiles(): void
    {
        $stranger = User::factory()->member(['gender' => 'man'])->create();

        $this->tap($this->anna, 'l:like:'.$stranger->public_id);
        $this->tap($this->anna, 'l:photos:'.$stranger->public_id);
        $this->tap($this->anna, 'l:block:'.$stranger->public_id);

        $this->assertSame(0, \App\Models\Like::query()->count());
        $this->assertSame(0, \DB::table('blocks')->count());
    }

    public function test_unavailable_likers_are_removed_from_received_likes(): void
    {
        app(LikeService::class)->like($this->ara, $this->anna);
        $discovery = app(\App\Services\DiscoveryService::class);
        $this->assertSame(1, $discovery->receivedLikes($this->anna)->count());

        $this->ara->update(['status' => UserStatus::Banned]);
        $this->assertSame(0, $discovery->receivedLikes($this->anna)->count());

        $this->ara->update(['status' => UserStatus::Active]);
        app(BlockService::class)->block($this->anna, $this->ara);
        $this->assertSame(0, $discovery->receivedLikes($this->anna)->count());
    }
}
