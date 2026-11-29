<?php

namespace Tests\Feature\Admin;

use App\Models\ProfilePhoto;
use Illuminate\Support\Facades\Http;

class PhotoProxyTest extends AdminTestCase
{
    private const BYTES = "\xFF\xD8\xFF\xE0fake-jpeg-bytes";

    protected bool $fakeTelegramOnSetUp = false;

    private function photo(): ProfilePhoto
    {
        return $this->member()->profile->photos->first();
    }

    private function fakeFile(): void
    {
        $this->fakeTelegram([
            'telegram.test/file/*' => Http::response(self::BYTES, 200, ['Content-Type' => 'application/octet-stream']),
            'telegram.test/*/getFile' => Http::response(['ok' => true, 'result' => ['file_id' => 'x', 'file_path' => 'photos/file_1.jpg']]),
        ]);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->fakeTelegram();
        $this->get('/admin/photos/'.$this->photo()->id)->assertRedirect('/admin/login');
        Http::assertNothingSent();
    }

    public function test_admin_without_two_factor_is_sent_to_set_up(): void
    {
        $this->fakeTelegram();
        $photo = $this->photo();
        $this->actingAs($this->admin('moderator', twoFactor: false), 'admin');

        $this->get('/admin/photos/'.$photo->id)->assertRedirect('/admin/multi-factor-authentication/set-up');
        Http::assertNothingSent();
    }

    public function test_forbidden_without_permission_and_for_inactive_admins(): void
    {
        $this->fakeTelegram();
        $photo = $this->photo();

        $this->signIn('analyst');
        $this->get('/admin/photos/'.$photo->id)->assertForbidden();

        $this->actingAs($this->admin('moderator', attributes: ['is_active' => false]), 'admin');
        $this->get('/admin/photos/'.$photo->id)->assertForbidden();

        Http::assertNothingSent();
    }

    public function test_moderator_receives_the_image_bytes_and_never_the_token(): void
    {
        $photo = $this->photo();
        $this->fakeFile();
        $this->signIn('moderator');

        $response = $this->get('/admin/photos/'.$photo->id)->assertOk()
            ->assertHeader('Content-Type', 'image/jpeg')
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $this->assertSame(self::BYTES, $response->getContent());
        $cacheControl = (string) $response->headers->get('Cache-Control');
        $this->assertStringContainsString('private', $cacheControl);
        $this->assertStringContainsString('no-store', $cacheControl);
        $this->assertDatabaseHas('audit_logs', ['action' => 'photo.view']);
        $this->assertStringNotContainsString('public', $cacheControl);

        $token = config('telegram.bot_token');
        $this->assertNotEmpty($token);
        $everything = $response->getContent().(string) $response->headers;
        $this->assertStringNotContainsString($token, $everything);
        $this->assertStringNotContainsString('telegram.test', $everything);
        $this->assertStringNotContainsString($photo->telegram_file_id, $everything);
        $this->assertFalse($response->isRedirection());

        // The server did fetch it with the token; it just never left the server.
        Http::assertSent(fn ($request) => str_contains($request->url(), '/file/bot'.$token.'/photos/file_1.jpg'));
    }

    public function test_support_can_view_photos_too(): void
    {
        $photo = $this->photo();
        $this->fakeFile();
        $this->signIn('support');

        $this->get('/admin/photos/'.$photo->id)->assertOk();
    }

    public function test_not_found_when_the_file_is_unavailable_or_unknown(): void
    {
        $photo = $this->photo();
        $this->signIn('moderator');

        $this->fakeTelegram([
            'telegram.test/file/*' => Http::response('gone', 404),
            'telegram.test/*/getFile' => Http::response(['ok' => true, 'result' => ['file_path' => 'photos/file_1.jpg']]),
        ]);
        $response = $this->get('/admin/photos/'.$photo->id)->assertNotFound();
        $this->assertStringNotContainsString(config('telegram.bot_token'), (string) $response->getContent());
        $this->get('/admin/photos/999999')->assertNotFound();
        $this->get('/admin/photos/abc')->assertNotFound();
    }

    public function test_not_found_when_telegram_rejects_the_file_id(): void
    {
        $photo = $this->photo();
        $this->fakeTelegram([
            'telegram.test/*/getFile' => Http::response(['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: invalid file_id'], 400),
        ]);
        $this->signIn('moderator');

        $response = $this->get('/admin/photos/'.$photo->id)->assertNotFound();
        $this->assertStringNotContainsString(config('telegram.bot_token'), (string) $response->getContent());
    }
}
