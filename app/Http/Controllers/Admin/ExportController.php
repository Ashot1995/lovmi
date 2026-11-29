<?php

namespace App\Http\Controllers\Admin;

use App\Filament\Support\Access;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Delivers an export file written by an admin action. The file is written to private storage first
 * (constant memory, unlike a Livewire download, which buffers the whole response), then fetched here
 * through a short-lived signed URL. Only the administrator who created it can fetch it, once.
 */
class ExportController
{
    public const DIR = 'exports';

    public function __invoke(string $file): BinaryFileResponse
    {
        $admin = Access::require('payments.view');
        $path = self::DIR.'/'.$admin->id.'/'.$file.'.csv';
        abort_unless(Storage::disk('local')->exists($path), 404);

        return response()->download(Storage::disk('local')->path($path), 'payments-'.now('UTC')->format('Ymd-His').'.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ])->deleteFileAfterSend();
    }
}
