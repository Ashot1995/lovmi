<?php

namespace Tests\Feature\Admin;

use App\Models\AuditLog;
use Filament\Auth\Pages\Login;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

/** Regression tests for the full-project audit, pass 1 (admin panel). */
class AuditPass1AdminTest extends AdminTestCase
{
    protected bool $fakeTelegramOnSetUp = false;

    public function test_failed_login_with_an_unknown_email_stores_only_a_hash(): void
    {
        $this->fakeTelegram();
        Livewire::test(Login::class)->fillForm(['email' => 'my-Secret-Password-1@x.y', 'password' => 'whatever-123'])->call('authenticate');

        $row = AuditLog::query()->where('action', 'admin.login_failed')->sole();
        $this->assertStringNotContainsString('my-Secret-Password', json_encode($row->metadata));
        $this->assertArrayHasKey('typed_hash', $row->metadata);
    }

    public function test_photo_views_are_cached_and_audited_once_per_profile(): void
    {
        $this->fakeTelegram([
            'telegram.test/file/*' => Http::response("\xFF\xD8\xFFjpeg", 200),
            'telegram.test/*/getFile' => Http::response(['ok' => true, 'result' => ['file_id' => 'x', 'file_path' => 'photos/file_1.jpg']]),
        ]);
        $photo = $this->member()->profile->photos->first();
        $this->signIn('moderator');

        $this->get('/admin/photos/'.$photo->id)->assertOk();
        $this->get('/admin/photos/'.$photo->id)->assertOk();

        $this->assertCount(1, $this->telegramCalls('getFile'));
        $this->assertSame(1, AuditLog::query()->where('action', 'photo.view')->count());
    }
}
