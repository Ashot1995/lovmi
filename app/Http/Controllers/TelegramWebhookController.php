<?php

namespace App\Http\Controllers;

use App\Telegram\UpdateProcessor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TelegramWebhookController extends Controller
{
    /**
     * Production entry point. Authenticated by Telegram's secret-token header (see middleware),
     * stores the update, queues it, and acknowledges immediately.
     */
    public function __invoke(Request $request, UpdateProcessor $processor): JsonResponse
    {
        $status = $processor->ingest($request->json()->all(), async: true);

        // Always 200 for an authenticated request: a malformed or duplicate update must not be retried.
        return response()->json(['ok' => true, 'status' => $status]);
    }
}
