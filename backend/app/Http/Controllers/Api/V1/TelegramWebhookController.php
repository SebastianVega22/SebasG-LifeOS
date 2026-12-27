<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\TelegramWebhookService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class TelegramWebhookController extends Controller
{
    public function __construct(
        private readonly TelegramWebhookService $webhook,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $expected = trim((string) config('services.telegram.webhook_secret'));
        $received = (string) $request->header('X-Telegram-Bot-Api-Secret-Token', '');

        if ($expected === '' || $received === '' || ! hash_equals($expected, $received)) {
            abort(403, 'Invalid Telegram webhook secret.');
        }

        try {
            $this->webhook->handle($request->all());
        } catch (\Throwable $exception) {
            Log::error('Telegram webhook processing failed', [
                'error' => $exception->getMessage(),
            ]);
        }

        return response()->json(['ok' => true]);
    }
}
