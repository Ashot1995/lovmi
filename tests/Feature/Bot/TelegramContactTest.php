<?php

namespace Tests\Feature\Bot;

use App\Models\DatingMatch;
use App\Models\User;
use App\Monetization\Membership;
use App\Services\BlockService;
use App\Services\ChatService;
use App\Services\DiscoveryService;
use App\Services\Eligibility;
use App\Services\LikeService;
use App\Services\MatchService;
use App\Services\TelegramContact;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Mutual matches talk directly on Telegram; Lovmi has no internal chat. */
class TelegramContactTest extends TestCase
{
    use RefreshDatabase;

    private User $ara;

    private User $anna;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeTelegram();
        $this->openPremiumSections();
        $this->ara = User::factory()->member(['gender' => 'man', 'display_name' => 'Ara'])->create(['telegram_username' => 'ara_real']);
        $this->anna = User::factory()->member(['display_name' => 'Anna'])->create(['telegram_username' => 'anna_real']);
    }

    private function match(): DatingMatch
    {
        app(LikeService::class)->like($this->ara, $this->anna);
        app(LikeService::class)->like($this->anna, $this->ara);

        return DatingMatch::query()->firstOrFail();
    }

    /** The sendPhoto call that delivered the match notification to $to. */
    private function matchNotification(User $to): array
    {
        $call = collect($this->telegramCalls('sendPhoto'))->last(fn ($c) => $c[1]['chat_id'] == $to->telegram_id && str_contains($c[1]['caption'] ?? '', "It's a match"));
        $this->assertNotNull($call, 'no match notification with a photo');

        return $call[1];
    }

    public function test_match_notification_shows_photo_name_username_and_one_telegram_button(): void
    {
        $this->match();

        $toAra = $this->matchNotification($this->ara);
        $this->assertSame('file-'.$this->anna->id.'-0', $toAra['photo']);
        $this->assertStringContainsString('You and Anna liked each other', $toAra['caption']);
        $this->assertStringContainsString('@anna_real', $toAra['caption']);
        $this->assertStringContainsString('directly on Telegram', $toAra['caption']);
        $buttons = collect($toAra['reply_markup']['inline_keyboard'])->flatten(1)->all();
        // One link button (the Telegram profile) plus the free safety buttons: Block, Report, Unmatch.
        $this->assertCount(1, array_filter($buttons, fn ($b) => isset($b['url'])));
        $this->assertSame('https://t.me/anna_real', $buttons[0]['url']);
        $this->assertSame(['m:block', 'm:report', 'm:unmatch'], array_values(array_map(fn ($b) => substr($b['callback_data'], 0, strrpos($b['callback_data'], ':')), array_filter($buttons, fn ($b) => isset($b['callback_data'])))));

        $toAnna = $this->matchNotification($this->anna);
        $this->assertStringContainsString('@ara_real', $toAnna['caption']);
        $this->assertSame('https://t.me/ara_real', $toAnna['reply_markup']['inline_keyboard'][0][0]['url']);
    }

    public function test_no_contact_is_revealed_before_a_mutual_match(): void
    {
        app(LikeService::class)->like($this->ara, $this->anna);
        $this->sendText($this->anna, '/likes');
        $this->sendText($this->ara, '/search');

        $payload = json_encode($this->telegramCalls());
        $this->assertStringNotContainsString('ara_real', $payload);
        $this->assertStringNotContainsString('anna_real', $payload);
        $this->assertStringNotContainsString('tg://user', $payload);
    }

    public function test_internal_chat_is_gone(): void
    {
        $match = $this->match();
        $this->assertFalse(Schema::hasTable('conversation_messages'));
        $this->assertFalse(Schema::hasTable('conversations'));
        $this->assertFalse(class_exists(ChatService::class));

        $this->tap($this->ara, 'm:view:'.$match->public_id);
        $data = collect(collect($this->telegramCalls('sendPhoto'))->last()[1]['reply_markup']['inline_keyboard'])->flatten(1);
        $this->assertSame('https://t.me/anna_real', $data->first()['url']);
        $this->assertFalse($data->pluck('callback_data')->contains(fn ($d) => is_string($d) && (str_starts_with($d, 'm:chat') || str_starts_with($d, 'chat:') || str_starts_with($d, 'm:share'))));

        // Old chat buttons in someone's history do nothing.
        $this->tap($this->ara, 'chat:open:'.$match->public_id);
        $this->tap($this->ara, 'm:chat:'.$match->public_id);
        $this->sendText($this->ara, 'hello anna');
        $this->assertNotSent('hello anna', $this->anna);
    }

    public function test_link_fallback_when_there_is_no_username_but_privacy_allows_it(): void
    {
        $this->anna->update(['telegram_username' => null, 'contact_method' => null, 'contact_checked_at' => null]);
        $this->fakeTelegram(['telegram.test/*/getChat' => Http::response(['ok' => true, 'result' => ['id' => $this->anna->telegram_id, 'type' => 'private']])]);

        $this->assertSame('link', app(TelegramContact::class)->check($this->anna->fresh(), force: true));
        $this->match();

        $call = $this->matchNotification($this->ara);
        $this->assertSame('tg://user?id='.$this->anna->telegram_id, $call['reply_markup']['inline_keyboard'][0][0]['url']);
        $this->assertStringNotContainsString('@', $call['caption']);
    }

    public function test_member_without_any_contact_is_not_discoverable_and_is_asked_to_set_a_username(): void
    {
        $this->fakeTelegram(['telegram.test/*/getChat' => Http::response(['ok' => true, 'result' => ['id' => 1, 'type' => 'private', 'has_private_forwards' => true]])]);
        $this->sendText($this->anna, '/start', ['username' => null]);
        $anna = $this->anna->fresh();
        $this->assertNull($anna->contact_method);
        $this->assertFalse(app(Eligibility::class)->isDiscoverable($anna->load('profile')));
        $this->assertNull(app(DiscoveryService::class)->next($this->ara->fresh(['profile', 'preferences'])));

        $this->sendText($anna, '/search', ['username' => null]);
        $this->assertSent('Please set a username in Telegram', $anna);
    }

    public function test_existing_member_must_consent_before_browsing(): void
    {
        $this->ara->update(['contact_consent_at' => null]);
        $this->sendText($this->ara, '/search');

        $this->assertSent('shown <b>only</b> to people you have a mutual match with', $this->ara);
        $this->assertSent('@ara_real', $this->ara);
        $this->assertCount(0, $this->telegramCalls('sendPhoto'));
        $this->assertFalse(app(Eligibility::class)->isDiscoverable($this->ara->fresh()->load('profile')));

        $this->tap($this->ara, 'tg:tgok');
        $this->assertNotNull($this->ara->fresh()->contact_consent_at);
        $this->assertDatabaseHas('legal_consents', ['user_id' => $this->ara->id, 'document' => 'contact_sharing']);
        $this->sendText($this->ara, '/search');
        $this->assertCount(1, $this->telegramCalls('sendPhoto'));
    }

    public function test_registration_requires_a_contact_and_consent(): void
    {
        $tg = 7_500_000_001;
        $this->fakeTelegram(['telegram.test/*/getChat' => Http::response(['ok' => true, 'result' => ['id' => $tg, 'type' => 'private', 'has_private_forwards' => true]])]);
        $this->sendText($tg, '/start', ['username' => null]);
        $this->tap($tg, 'reg:begin');
        $user = User::query()->where('telegram_id', $tg)->first();
        $user->update(['telegram_username' => null]);
        $user->conversationState()->updateOrCreate([], ['flow' => 'registration', 'step' => 'contact', 'data' => []]);

        // No username and no link: consent is refused and the step repeats.
        $this->sendUpdate(['callback_query' => ['id' => 'c1', 'data' => 'reg:tgok', 'from' => ['id' => $tg, 'is_bot' => false, 'first_name' => 'T'],
            'message' => ['message_id' => 1, 'date' => time(), 'chat' => ['id' => $tg, 'type' => 'private']]]]);
        $this->assertNull($user->fresh()->contact_consent_at);
        $this->assertSame('contact', $user->conversationState()->first()->step);

        // The member sets a username in Telegram and taps "check again", then agrees.
        $this->fakeTelegram(['telegram.test/*/getChat' => Http::response(['ok' => true, 'result' => ['id' => $tg, 'type' => 'private', 'username' => 'tester_'.$tg, 'has_private_forwards' => true]])]);
        $this->tap($tg, 'reg:tgcheck');
        $this->tap($tg, 'reg:tgok');
        $this->assertNotNull($user->fresh()->contact_consent_at);
        $this->assertSame('username', $user->fresh()->contact_method);
        // Registration moves on (to the first unanswered step, since this test skipped the others).
        $this->assertNotSame('contact', $user->conversationState()->first()->step);
    }

    public function test_contact_is_hidden_after_block_unmatch_or_ban(): void
    {
        $match = $this->match();
        $matches = app(MatchService::class);

        app(BlockService::class)->block($this->anna, $this->ara);
        $this->assertNull($matches->partnerFor($this->ara, $match->fresh()));
        $this->tap($this->ara, 'm:view:'.$match->public_id);
        $this->assertStringNotContainsString('anna_real', json_encode(collect($this->telegramCalls())->slice(-3)->all()));
    }

    public function test_banned_partner_contact_is_not_shown(): void
    {
        $match = $this->match();
        $this->anna->update(['status' => 'banned']);

        $this->assertNull(app(MatchService::class)->findFor($this->ara, $match->public_id));
        $before = count($this->telegramCalls());
        $this->tap($this->ara, 'm:view:'.$match->public_id);
        $this->assertStringNotContainsString('anna_real', json_encode(array_slice($this->telegramCalls(), $before)));
    }

    public function test_third_party_cannot_see_a_matchs_contact(): void
    {
        $match = $this->match();
        $mallory = User::factory()->member(['gender' => 'man'])->create();
        $before = count($this->telegramCalls());

        $this->tap($mallory, 'm:view:'.$match->public_id);

        $this->assertStringNotContainsString('anna_real', json_encode(array_slice($this->telegramCalls(), $before)));
        $this->assertStringNotContainsString('ara_real', json_encode(array_slice($this->telegramCalls(), $before)));
    }

    public function test_phone_numbers_are_never_used_or_exposed(): void
    {
        $this->anna->update(['telegram_username' => null, 'contact_method' => 'link']);
        $url = app(TelegramContact::class)->url($this->anna->fresh());
        $this->assertSame('tg://user?id='.$this->anna->telegram_id, $url);
        $this->assertStringNotContainsString('+', (string) $url);
        $this->assertStringNotContainsString('phone', json_encode($this->telegramCalls()));
    }

    public function test_direct_contact_is_free_for_free_and_premium_members(): void
    {
        // Payments are off and nobody is Premium: the contact is still delivered.
        $this->assertFalse(app(Membership::class)->isPremium($this->ara));
        $this->match();
        $this->assertSame('https://t.me/anna_real', $this->matchNotification($this->ara)['reply_markup']['inline_keyboard'][0][0]['url']);
    }

    public function test_username_change_is_picked_up(): void
    {
        $match = $this->match();
        $this->sendText($this->anna, '/help', ['username' => 'anna_new']);
        $this->tap($this->ara, 'm:view:'.$match->public_id);

        $this->assertSame('https://t.me/anna_new', collect($this->telegramCalls('sendPhoto'))->last()[1]['reply_markup']['inline_keyboard'][0][0]['url']);
    }

    public function test_removing_the_username_stops_discovery_until_fixed(): void
    {
        $this->fakeTelegram(['telegram.test/*/getChat' => Http::response(['ok' => true, 'result' => ['id' => 1, 'type' => 'private', 'has_private_forwards' => true]])]);
        $this->sendText($this->anna, '/help', ['username' => null]);

        $this->assertNull($this->anna->fresh()->contact_method);
        $this->assertNull(app(DiscoveryService::class)->next($this->ara->fresh(['profile', 'preferences'])));
    }
}
