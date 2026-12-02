<?php

namespace Tests;

use App\Models\User;
use App\Monetization\Features;
use App\Telegram\UpdateProcessor;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    private static int $updateId = 1000;

    private static int $messageId = 500;

    /** Fakes the Bot API. No test ever talks to Telegram. */
    /**
     * "My matches" and "Who liked me" are Premium sections by default. Tests about what happens inside those
     * sections (rendering, contact privacy, link fallback) open them for everyone; the paywall itself is
     * tested in tests/Feature/Bot/PremiumSectionsTest.php.
     */
    protected function openPremiumSections(): void
    {
        $features = app(Features::class);
        $features->set('my_matches', 'everyone', null);
        $features->set('who_liked_me', 'everyone', null);
    }

    protected function fakeTelegram(array $overrides = []): void
    {
        // A fresh factory each time: stubs registered earlier would otherwise win.
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake($overrides + [
            // Like Telegram: getChat reports the member's current username; has_private_forwards is
            // omitted (forwards not restricted), so members without a username get a profile link.
            'telegram.test/*/getChat' => fn (Request $request) => Http::response(['ok' => true, 'result' => array_filter([
                'id' => (int) $request['chat_id'], 'type' => 'private',
                'username' => User::query()->where('telegram_id', (int) $request['chat_id'])->value('telegram_username'),
            ])]),
            'telegram.test/*' => fn (Request $request) => Http::response([
                'ok' => true,
                'result' => str_ends_with($request->url(), '/answerCallbackQuery') || str_ends_with($request->url(), '/editMessageReplyMarkup')
                    ? true
                    : ['message_id' => ++self::$messageId],
            ]),
        ]);
    }

    /** Makes every Bot API call fail with the given Telegram error. */
    protected function telegramFails(int $code, string $description, array $parameters = []): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['telegram.test/*' => Http::response(array_filter([
            'ok' => false, 'error_code' => $code, 'description' => $description, 'parameters' => $parameters,
        ], fn ($value) => $value !== []), $code)]);
    }

    protected function tgFrom(User|int $user, array $extra = []): array
    {
        $id = $user instanceof User ? $user->telegram_id : $user;

        // Test accounts have a public username unless a test says otherwise (pass 'username' => null).
        return $extra + ['id' => $id, 'is_bot' => false, 'first_name' => 'Test', 'language_code' => 'en']
            + ($user instanceof User ? ($user->telegram_username ? ['username' => $user->telegram_username] : []) : ['username' => 'tester_'.$id]);
    }

    protected function sendText(User|int $user, string $text, array $from = []): string
    {
        $id = $user instanceof User ? $user->telegram_id : $user;

        return $this->sendUpdate(['message' => [
            'message_id' => ++self::$messageId, 'date' => now()->getTimestamp(), 'text' => $text,
            'from' => $this->tgFrom($user, $from), 'chat' => ['id' => $id, 'type' => 'private'],
        ]]);
    }

    protected function sendMessagePayload(User|int $user, array $payload): string
    {
        $id = $user instanceof User ? $user->telegram_id : $user;

        return $this->sendUpdate(['message' => $payload + [
            'message_id' => ++self::$messageId, 'date' => now()->getTimestamp(),
            'from' => $this->tgFrom($user), 'chat' => ['id' => $id, 'type' => 'private'],
        ]]);
    }

    protected function sendPhoto(User|int $user, ?string $unique = null, int $width = 800, int $height = 1000): string
    {
        $unique ??= 'u'.(++self::$messageId);

        return $this->sendMessagePayload($user, ['photo' => [
            ['file_id' => 'small-'.$unique, 'file_unique_id' => 's'.$unique, 'width' => 90, 'height' => 90, 'file_size' => 1000],
            ['file_id' => 'big-'.$unique, 'file_unique_id' => $unique, 'width' => $width, 'height' => $height, 'file_size' => 90_000],
        ]]);
    }

    protected function tap(User|int $user, string $data, ?int $messageId = null): string
    {
        $id = $user instanceof User ? $user->telegram_id : $user;

        return $this->sendUpdate(['callback_query' => [
            'id' => 'cb'.(++self::$messageId), 'from' => $this->tgFrom($user), 'data' => $data,
            'message' => ['message_id' => $messageId ?? ++self::$messageId, 'date' => now()->getTimestamp(), 'chat' => ['id' => $id, 'type' => 'private']],
        ]]);
    }

    protected function sendUpdate(array $update): string
    {
        return app(UpdateProcessor::class)->ingest(['update_id' => ++self::$updateId] + $update);
    }

    /** Every Bot API call made so far, as [method, payload]. */
    protected function telegramCalls(?string $method = null): array
    {
        return collect(Http::recorded())
            ->map(fn (array $pair) => [basename(parse_url($pair[0]->url(), PHP_URL_PATH)), $pair[0]->data()])
            ->when($method, fn ($calls) => $calls->filter(fn (array $call) => $call[0] === $method))
            ->values()->all();
    }

    /** Text (or caption) of every message sent to a chat. */
    protected function sentTexts(User|int|null $user = null): array
    {
        $id = $user instanceof User ? $user->telegram_id : $user;

        return collect($this->telegramCalls())
            ->filter(fn (array $call) => in_array($call[0], ['sendMessage', 'sendPhoto'], true) && ($id === null || ($call[1]['chat_id'] ?? null) == $id))
            ->map(fn (array $call) => (string) ($call[1]['text'] ?? $call[1]['caption'] ?? ''))->values()->all();
    }

    protected function assertSent(string $needle, User|int|null $user = null): void
    {
        $texts = $this->sentTexts($user);
        $this->assertTrue(
            collect($texts)->contains(fn (string $text) => str_contains($text, $needle)),
            "Expected a message containing [{$needle}]. Sent:\n- ".implode("\n- ", $texts),
        );
    }

    protected function assertNotSent(string $needle, User|int|null $user = null): void
    {
        $this->assertFalse(
            collect($this->sentTexts($user))->contains(fn (string $text) => str_contains($text, $needle)),
            "Did not expect a message containing [{$needle}].",
        );
    }
}
