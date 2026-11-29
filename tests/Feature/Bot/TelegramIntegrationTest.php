<?php

namespace Tests\Feature\Bot;

use App\Jobs\ProcessTelegramUpdate;
use App\Jobs\SendNotification;
use App\Logging\RedactSecrets;
use App\Models\Notification;
use App\Models\TelegramUpdate;
use App\Models\User;
use App\Services\LikeService;
use App\Telegram\TelegramApiException;
use App\Telegram\TelegramClient;
use App\Telegram\UpdateProcessor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class TelegramIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private const TG = 7_100_000_001;

    private function update(int $id, string $text = '/start'): array
    {
        return ['update_id' => $id, 'message' => [
            'message_id' => 1, 'date' => time(), 'text' => $text,
            'from' => ['id' => self::TG, 'is_bot' => false, 'first_name' => 'T'], 'chat' => ['id' => self::TG, 'type' => 'private'],
        ]];
    }

    private function webhook(array $payload, ?string $secret = 'test-secret')
    {
        return $this->postJson('/telegram/webhook', $payload, $secret === null ? [] : ['X-Telegram-Bot-Api-Secret-Token' => $secret]);
    }

    public function test_valid_update_is_processed_and_recorded(): void
    {
        $this->fakeTelegram();
        $this->assertSame('processed', app(UpdateProcessor::class)->ingest($this->update(1)));

        $row = TelegramUpdate::query()->findOrFail(1);
        $this->assertSame('processed', $row->status);
        $this->assertSame('message', $row->type);
        $this->assertNull(\DB::table('telegram_updates')->value('payload')); // content is not kept
        $this->assertSent('Welcome to Lovmi');
    }

    public function test_duplicate_update_ids_are_processed_once(): void
    {
        $this->fakeTelegram();
        $processor = app(UpdateProcessor::class);

        $this->assertSame('processed', $processor->ingest($this->update(5)));
        $this->assertSame('duplicate', $processor->ingest($this->update(5)));
        $this->assertSame('duplicate', $processor->ingest($this->update(5, '/help')));

        $this->assertCount(1, $this->telegramCalls('sendMessage'));
        $this->assertSame(1, TelegramUpdate::query()->count());
    }

    public function test_invalid_and_unsupported_updates_are_handled_gracefully(): void
    {
        $this->fakeTelegram();
        $processor = app(UpdateProcessor::class);

        foreach ([null, 'text', [], ['update_id' => 'abc'], ['update_id' => -1], ['message' => []]] as $garbage) {
            $this->assertSame('invalid', $processor->ingest($garbage));
        }

        $ignored = [
            ['update_id' => 10, 'poll' => ['id' => 'x']],                                             // unsupported type
            ['update_id' => 11, 'edited_message' => $this->update(0)['message']],                     // edits are not applied
            ['update_id' => 12, 'message' => ['from' => ['id' => self::TG], 'chat' => ['id' => -100123, 'type' => 'group'], 'text' => '/start']],
            ['update_id' => 13, 'message' => ['from' => ['id' => 55, 'is_bot' => true], 'chat' => ['id' => 55, 'type' => 'private'], 'text' => '/start']],
            ['update_id' => 14, 'message' => ['from' => ['id' => 'x'], 'chat' => ['id' => 1, 'type' => 'private']]],
            ['update_id' => 15, 'message' => ['from' => ['id' => self::TG], 'chat' => ['id' => self::TG + 1, 'type' => 'private'], 'text' => '/start']],
            ['update_id' => 16, 'callback_query' => ['id' => 'c', 'from' => ['id' => self::TG], 'data' => str_repeat('x', 65), 'message' => ['message_id' => 1, 'chat' => ['id' => self::TG, 'type' => 'private']]]],
        ];
        foreach ($ignored as $update) {
            $this->assertSame('ignored', $processor->ingest($update), 'update '.$update['update_id']);
        }

        $this->assertSame(0, User::query()->count());
        $this->assertSame([], $this->telegramCalls('sendMessage'));
    }

    public function test_unknown_commands_and_unexpected_messages_get_a_helpful_reply(): void
    {
        $this->fakeTelegram();
        $member = User::factory()->member()->create();

        $this->sendText($member, '/doesnotexist');
        $this->assertSent('I do not know that command', $member);
        $this->sendText($member, 'random words');
        $this->assertSent('I did not understand that', $member);
        $this->sendMessagePayload($member, ['sticker' => ['file_id' => 's']]);
        $this->tap($member, 'zz:unknown:callback');
        $this->tap($member, 'bad data with spaces');
        $this->sendText($member, '/cancel');
        $this->assertSent('nothing to cancel', $member);
        $this->sendText($member, '/help@Lovmi_bot');
        $this->assertSent('Lovmi help', $member);
        $this->sendText($member, '/help@SomeOtherBot');

        $this->assertSame(0, TelegramUpdate::query()->where('status', 'failed')->count());
    }

    public function test_all_fourteen_commands_respond_for_a_member(): void
    {
        $this->fakeTelegram();
        $member = User::factory()->member()->create();

        foreach (\App\Telegram\Router::COMMANDS as $command) {
            $before = count($this->telegramCalls());
            $this->assertSame('processed', $this->sendText($member, '/'.$command), $command);
            $this->assertGreaterThan($before, count($this->telegramCalls()), "/{$command} sent nothing");
        }
        $this->assertCount(14, \App\Telegram\Router::COMMANDS);
    }

    public function test_webhook_rejects_missing_or_wrong_secret(): void
    {
        $this->fakeTelegram();

        $this->webhook($this->update(20), null)->assertForbidden();
        $this->webhook($this->update(20), 'wrong-secret')->assertForbidden();
        $this->webhook($this->update(20), '')->assertForbidden();

        config(['telegram.webhook_secret' => '']); // fails closed when unconfigured
        $this->webhook($this->update(20), '')->assertForbidden();

        $this->assertSame(0, TelegramUpdate::query()->count());
        $this->get('/telegram/webhook')->assertStatus(405);
    }

    public function test_webhook_acknowledges_quickly_and_queues_processing(): void
    {
        $this->fakeTelegram();
        Queue::fake();

        $this->webhook($this->update(30))->assertOk()->assertJson(['ok' => true, 'status' => 'queued']);
        $this->webhook($this->update(30))->assertOk()->assertJson(['status' => 'duplicate']); // replayed request

        Queue::assertPushed(ProcessTelegramUpdate::class, 1);
        $this->assertSame([], $this->telegramCalls());
        $this->assertSame('received', TelegramUpdate::query()->find(30)->status);
        // Stored payload is encrypted while it waits.
        $this->assertStringNotContainsString('/start', (string) \DB::table('telegram_updates')->value('payload'));
    }

    public function test_queued_update_is_processed_exactly_once(): void
    {
        $this->fakeTelegram();
        Queue::fake();
        $this->webhook($this->update(31))->assertOk();

        $processor = app(UpdateProcessor::class);
        $this->assertSame('processed', $processor->processStored(31));
        $this->assertSame('duplicate', $processor->processStored(31));

        $this->assertCount(1, $this->telegramCalls('sendMessage'));
        $this->assertNull(\DB::table('telegram_updates')->value('payload'));
    }

    public function test_webhook_tolerates_malformed_bodies(): void
    {
        $this->fakeTelegram();
        $this->webhook(['nonsense' => true])->assertOk()->assertJson(['status' => 'invalid']);
        $this->call('POST', '/telegram/webhook', [], [], [], ['HTTP_X-Telegram-Bot-Api-Secret-Token' => 'test-secret', 'CONTENT_TYPE' => 'application/json'], '{not json')
            ->assertOk();
    }

    public function test_handler_failure_is_recorded_without_leaking_content(): void
    {
        Http::fake(['telegram.test/*' => Http::response(['ok' => false, 'error_code' => 500, 'description' => 'Internal Server Error'], 500)]);

        $this->assertSame('failed', app(UpdateProcessor::class)->ingest($this->update(40, 'my secret words')));

        $row = TelegramUpdate::query()->find(40);
        $this->assertSame('failed', $row->status);
        $this->assertStringNotContainsString('secret words', json_encode(\DB::table('telegram_updates')->first()));
        // The next update from the same member still works.
        $this->fakeTelegram();
    }

    public function test_api_errors_are_parsed_and_the_token_is_never_exposed(): void
    {
        $token = config('telegram.bot_token');
        Http::fake(['telegram.test/*' => Http::response(['ok' => false, 'error_code' => 400, 'description' => "Bad Request: wrong url /bot{$token}/x"], 400)]);

        try {
            app(TelegramClient::class)->sendMessage(1, 'hi');
            $this->fail('Expected an exception.');
        } catch (TelegramApiException $e) {
            $this->assertSame(400, $e->errorCode);
            $this->assertStringNotContainsString($token, $e->getMessage());
            $this->assertStringNotContainsString($token, $e->description);
        }
    }

    public function test_network_failure_becomes_a_retryable_redacted_error(): void
    {
        $token = config('telegram.bot_token');
        Http::fake(fn () => throw new ConnectionException("cURL error 28: timeout for https://telegram.test/bot{$token}/sendMessage"));

        try {
            app(TelegramClient::class)->sendMessage(1, 'hi');
            $this->fail('Expected an exception.');
        } catch (TelegramApiException $e) {
            $this->assertTrue($e->network);
            $this->assertTrue($e->isRetryable());
            $this->assertStringNotContainsString($token, $e->getMessage());
        }
    }

    public function test_log_redaction_removes_tokens_and_message_content(): void
    {
        $this->assertSame('call /bot[redacted-token]/getMe', RedactSecrets::scrub('call /bot123456789:AAHdqTcvCH1vGWJxfSeofSAs0K5PALDsaw-x/getMe'));
        $this->assertStringNotContainsString('000000:TEST-TOKEN', RedactSecrets::scrub('token is 000000:TEST-TOKEN here'));
        $this->assertSame(['text' => '[redacted]', 'nested' => ['password' => '[redacted]', 'ok' => 'fine']], RedactSecrets::scrubArray(['text' => 'hello', 'nested' => ['password' => 'p', 'ok' => 'fine']]));
    }

    public function test_rate_limited_notification_is_released_with_retry_after(): void
    {
        $this->fakeTelegram();
        [$a, $b] = [User::factory()->member(['gender' => 'man'])->create(), User::factory()->member()->create()];
        Queue::fake();
        app(LikeService::class)->like($a, $b);
        $notification = Notification::query()->firstOrFail();

        $this->telegramFails(429, 'Too Many Requests: retry after 17', ['retry_after' => 17]);
        $job = (new SendNotification($notification->id))->withFakeQueueInteractions();
        app()->call([$job, 'handle']);

        $job->assertReleased(delay: 18);
        $this->assertSame('pending', $notification->fresh()->status);
        // While it waits, no other copy can claim it.
        app()->call([(new SendNotification($notification->id))->withFakeQueueInteractions(), 'handle']);
        $this->assertCount(1, $this->telegramCalls('sendMessage'));

        // When Telegram accepts it later, it is delivered once.
        $this->travel(19)->seconds();
        $this->fakeTelegram();
        $retry = (new SendNotification($notification->id))->withFakeQueueInteractions();
        app()->call([$retry, 'handle']);
        $this->assertSame('sent', $notification->fresh()->status);
        app()->call([(new SendNotification($notification->id))->withFakeQueueInteractions(), 'handle']);
        $this->assertCount(1, $this->telegramCalls('sendMessage'));
    }

    public function test_server_errors_are_retried_and_blocked_bot_is_not(): void
    {
        $this->fakeTelegram();
        [$a, $b] = [User::factory()->member(['gender' => 'man'])->create(), User::factory()->member()->create()];
        Queue::fake();
        app(LikeService::class)->like($a, $b);
        $notification = Notification::query()->firstOrFail();

        $this->telegramFails(502, 'Bad Gateway');
        $job = (new SendNotification($notification->id))->withFakeQueueInteractions();
        app()->call([$job, 'handle']);
        $job->assertReleased();
        $this->assertSame('pending', $notification->fresh()->status);

        $this->travel(10)->seconds();
        $this->telegramFails(403, 'Forbidden: bot was blocked by the user');
        $job = (new SendNotification($notification->id))->withFakeQueueInteractions();
        app()->call([$job, 'handle']);
        $job->assertNotReleased();
        $this->assertSame('skipped', $notification->fresh()->status);
        $this->assertNotNull($b->fresh()->bot_blocked_at);
    }

    public function test_member_blocking_the_bot_mid_conversation_is_handled(): void
    {
        $member = User::factory()->member()->create();
        Http::fake(['telegram.test/*' => Http::response(['ok' => false, 'error_code' => 403, 'description' => 'Forbidden: bot was blocked by the user'], 403)]);

        $this->assertSame('processed', $this->sendText($member, '/profile'));
        $this->assertNotNull($member->fresh()->bot_blocked_at);
    }

    public function test_update_flood_from_one_member_is_rate_limited(): void
    {
        $this->fakeTelegram();
        config(['lovmi.rate_limits.updates' => ['max' => 5, 'per_seconds' => 30]]);
        $member = User::factory()->member()->create();

        $statuses = array_map(fn ($i) => $this->sendText($member, '/help'), range(1, 8));

        $this->assertSame(5, count(array_keys($statuses, 'processed')));
        $this->assertSame(3, count(array_keys($statuses, 'ignored')));
    }

    public function test_health_endpoint_reports_status_without_sensitive_details(): void
    {
        $response = $this->getJson('/health');

        $response->assertOk()->assertJsonStructure(['status', 'checks' => ['database', 'redis', 'queue', 'updates']]);
        $body = $response->getContent();
        foreach ([config('telegram.bot_token'), 'test-secret', 'lovmi_test', '127.0.0.1', config('app.key')] as $secret) {
            $this->assertStringNotContainsString($secret, $body);
        }
    }

    public function test_poll_command_refuses_to_run_against_a_configured_webhook(): void
    {
        Http::fake([
            'telegram.test/*/getMe' => Http::response(['ok' => true, 'result' => ['id' => 1, 'username' => 'Lovmi_bot']]),
            'telegram.test/*/getWebhookInfo' => Http::response(['ok' => true, 'result' => ['url' => 'https://live.example.com/telegram/webhook']]),
        ]);

        $this->artisan('telegram:poll --once')->assertFailed();
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'deleteWebhook') || str_contains($request->url(), 'getUpdates'));
    }

    public function test_poll_command_refuses_a_token_for_a_different_bot(): void
    {
        Http::fake([
            'telegram.test/*/getMe' => Http::response(['ok' => true, 'result' => ['id' => 1, 'username' => 'SomeOther_bot']]),
            'telegram.test/*/getWebhookInfo' => Http::response(['ok' => true, 'result' => ['url' => '']]),
        ]);

        $this->artisan('telegram:poll --once')->assertFailed();
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'getUpdates'));
    }

    public function test_poll_command_processes_a_batch_and_confirms_the_offset(): void
    {
        Http::fake([
            'telegram.test/*/getMe' => Http::response(['ok' => true, 'result' => ['id' => 1, 'username' => 'Lovmi_bot']]),
            'telegram.test/*/getWebhookInfo' => Http::response(['ok' => true, 'result' => ['url' => '']]),
            'telegram.test/*/getUpdates' => Http::sequence()
                ->push(['ok' => true, 'result' => [$this->update(900), $this->update(900), $this->update(901, '/help')]])
                ->push(['ok' => true, 'result' => []]),
            'telegram.test/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]]),
        ]);

        $this->artisan('telegram:poll --once')->assertSuccessful();

        $this->assertSame(2, TelegramUpdate::query()->where('status', 'processed')->count());
        $this->assertCount(2, $this->telegramCalls('sendMessage'));
        $confirm = collect($this->telegramCalls('getUpdates'))->last()[1];
        $this->assertSame(902, $confirm['offset']);
    }

    public function test_setup_command_registers_commands_in_all_languages(): void
    {
        $this->fakeTelegram(['telegram.test/*/getMe' => Http::response(['ok' => true, 'result' => ['id' => 1, 'username' => 'Lovmi_bot']])]);

        $this->artisan('telegram:setup')->assertSuccessful();

        $calls = $this->telegramCalls('setMyCommands');
        $this->assertCount(4, $calls);
        $this->assertEqualsCanonicalizing([null, 'hy', 'ru', 'en'], array_map(fn ($c) => $c[1]['language_code'] ?? null, $calls));
        $this->assertCount(14, $calls[0][1]['commands']);
    }
}
