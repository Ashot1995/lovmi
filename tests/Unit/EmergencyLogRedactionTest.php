<?php

namespace Tests\Unit;

use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class EmergencyLogRedactionTest extends TestCase
{
    public function test_the_emergency_logger_redacts_secrets(): void
    {
        $path = storage_path('logs/emergency-test.log');
        @unlink($path);
        config([
            'logging.channels.broken' => ['driver' => 'custom', 'via' => 'Not\\A\\Class'],
            'logging.channels.emergency' => ['path' => $path],
            'telegram.bot_token' => '123456789:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA',
        ]);

        Log::channel('broken')->error('token 123456789:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA leaked', ['password' => 'hunter2-secret']);

        $written = (string) file_get_contents($path);
        @unlink($path);
        $this->assertStringNotContainsString('AAAAAAAAAAAAAAAAAAAA', $written);
        $this->assertStringNotContainsString('hunter2-secret', $written);
        $this->assertStringContainsString('leaked', $written);
    }
}
