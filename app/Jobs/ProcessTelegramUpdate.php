<?php

namespace App\Jobs;

use App\Telegram\UpdateProcessor;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ProcessTelegramUpdate implements ShouldQueue
{
    use Queueable;

    // One attempt: a failed update is answered with an apology, never replayed (see sweep()).
    public int $tries = 1;

    public int $timeout = 120;

    public function __construct(public readonly int $updateId) {}

    public function handle(UpdateProcessor $processor): void
    {
        // A failed update is not replayed automatically: replies may already have been sent, and
        // replaying a half-handled interaction is worse for the member than asking them to retry.
        $processor->processStored($this->updateId);
    }
}
