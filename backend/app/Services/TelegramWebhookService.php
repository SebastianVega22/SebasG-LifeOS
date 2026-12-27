<?php

namespace App\Services;

use App\Exceptions\AiNotConfiguredException;
use App\Models\FuelLog;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\CacheKeys;
use App\Support\Money;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Handles Telegram Bot updates: account linking, natural-language fuel logs,
 * receipt photos (NVIDIA NIM OCR) and inline confirmation before saving.
 */
final class TelegramWebhookService
{
    private const PENDING_TTL_MINUTES = 30;

    public function __construct(
        private readonly TelegramBotService $telegram,
        private readonly TelegramLinkService $links,
        private readonly VehicleReceiptExtractorService $extractor,
        private readonly FuelLogService $fuelLogs,
    ) {}

    /**
     * @param  array<string, mixed>  $update
     */
    public function handle(array $update): void
    {
        if (is_array($update['callback_query'] ?? null)) {
            $this->handleCallbackQuery($update['callback_query']);

            return;
        }

        if (is_array($update['message'] ?? null)) {
            $this->handleMessage($update['message']);
        }
    }

    /**
     * @param  array<string, mixed>  $message
     */
    private function handleMessage(array $message): void
    {
        $chatId = (string) data_get($message, 'chat.id', '');
        $text = trim((string) data_get($message, 'text', ''));

        if ($chatId === '') {
            return;
        }

        if ($text !== '' && str_starts_with($text, '/')) {
            $this->handleCommand($chatId, $text);

            return;
        }

        $user = $this->userForChat($chatId);

        if ($user === null) {
            $this->telegram->sendMessage(
                $chatId,
                "🔗 Este chat todavía no está vinculado a VeyraLife.\n\n"
                .'Abre VeyraLife Auto → Integraciones y pulsa «Conectar Telegram», o envía /start con tu código.',
            );

            return;
        }

        $photo = $message['photo'] ?? null;
        $document = $message['document'] ?? null;

        if (is_array($photo) && $photo !== []) {
            $largest = $photo[array_key_last($photo)];
            $fileId = (string) ($largest['file_id'] ?? '');

            if ($fileId !== '') {
                $this->handleReceiptPhoto($user, $chatId, $fileId, 'image/jpeg', $text !== '' ? $text : null);
            }

            return;
        }

        if (is_array($document) && str_starts_with((string) ($document['mime_type'] ?? ''), 'image/')) {
            $fileId = (string) ($document['file_id'] ?? '');

            if ($fileId !== '') {
                $this->handleReceiptPhoto(
                    $user,
                    $chatId,
                    $fileId,
                    (string) $document['mime_type'],
                    $text !== '' ? $text : ((string) ($document['caption'] ?? '') ?: null),
                );
            }

            return;
        }

        if ($text === '') {
            $this->telegram->sendMessage(
                $chatId,
                'Envíame el texto de tu tanqueada o una foto de la factura. Ejemplo: «Tanqueé 10 galones a 16.500, odómetro 24.300, estación Terpel».',
            );

            return;
        }

        $this->handleFuelText($user, $chatId, $text);
    }

    private function handleCommand(string $chatId, string $text): void
    {
        $parts = preg_split('/\s+/', $text, 2) ?: [$text];
        $command = strtolower((string) preg_replace('/@.*$/', '', $parts[0]));
        $argument = trim((string) ($parts[1] ?? ''));

        if ($command === '/start') {
            if ($argument !== '') {
                $this->linkChat($chatId, $argument);

                return;
            }

            $this->sendHelp($chatId, $this->userForChat($chatId));

            return;
        }

        if (in_array($command, ['/help', '/ayuda'], true)) {
            $this->sendHelp($chatId, $this->userForChat($chatId));

            return;
        }

        if (in_array($command, ['/unlink', '/desvincular'], true)) {
            $user = $this->userForChat($chatId);

            if ($user === null) {
                $this->telegram->sendMessage($chatId, 'Este chat no está vinculado a ninguna cuenta de VeyraLife.');

                return;
            }

            $this->links->unlink($user);
            $this->telegram->sendMessage($chatId, '🔓 Listo, desvinculé este chat de tu cuenta de VeyraLife.');

            return;
        }

        $this->telegram->sendMessage(
            $chatId,
            'No conozco ese comando. Usa /help para ver lo que puedo hacer por tu vehículo.',
        );
    }

    private function linkChat(string $chatId, string $token): void
    {
        $userId = $this->links->consume($token);
        $user = $userId !== null ? User::find($userId) : null;

        if ($user === null) {
            $this->telegram->sendMessage(
                $chatId,
                '⚠️ El código de vinculación es inválido o ya expiró. Genera uno nuevo desde VeyraLife Auto → Integraciones.',
            );

            return;
        }

        $this->links->link($user, $chatId);
        $vehicles = $user->vehicles()->count();

        $this->telegram->sendMessage(
            $chatId,
            "✅ ¡Hola, {$user->name}! Vinculé este chat con tu cuenta de VeyraLife.\n\n"
            ."VeyraLife Auto tiene {$vehicles} vehículo(s) registrado(s).\n"
            .'Escríbeme una tanqueada o envíame la foto de la factura y yo preparo el registro para que lo confirmes.',
        );
    }

    private function sendHelp(string $chatId, ?User $user): void
    {
        if ($user === null || $user->telegram_chat_id === null) {
            $this->telegram->sendMessage(
                $chatId,
                "👋 Soy el asistente de VeyraLife Auto.\n\n"
                .'Para empezar, abre VeyraLife Auto → Integraciones, pulsa «Conectar Telegram» y abre el enlace que te da la app. '
                .'También puedes enviarme /start seguido de tu código de vinculación.',
            );

            return;
        }

        $this->telegram->sendMessage(
            $chatId,
            "🚗 VeyraLife Auto te escucha.\n\n"
            ."• Texto: «Tanqueé 10 galones a 16.500, odómetro 24.300, Terpel»\n"
            ."• Foto: envíame la factura y extraigo los datos con IA.\n"
            ."• Confirmación: te muestro el resumen con botones Guardar / Corregir / Cancelar.\n"
            .'• /desvincular: desconecta este chat de tu cuenta.',
        );
    }

    private function handleFuelText(User $user, string $chatId, string $text): void
    {
        $contextVehicle = $user->vehicles()->orderBy('id')->first();

        if ($contextVehicle === null) {
            $this->telegram->sendMessage(
                $chatId,
                'Primero registra tu vehículo en VeyraLife Auto para poder guardar tanqueadas.',
            );

            return;
        }

        try {
            $extracted = $this->extractor->extractFromText($user, $contextVehicle, $text);
        } catch (\Throwable $exception) {
            $this->sendExtractionError($chatId, $exception);

            return;
        }

        $this->queueFuelConfirmation($user, $chatId, $contextVehicle, $extracted);
    }

    private function handleReceiptPhoto(User $user, string $chatId, string $fileId, string $mime, ?string $caption): void
    {
        $contextVehicle = $user->vehicles()->orderBy('id')->first();

        if ($contextVehicle === null) {
            $this->telegram->sendMessage(
                $chatId,
                'Primero registra tu vehículo en VeyraLife Auto para poder guardar tanqueadas.',
            );

            return;
        }

        try {
            $filePath = $this->telegram->getFile($fileId);
            $binary = $this->telegram->downloadFile($filePath);
            $extracted = $this->extractor->extractFromImage($user, $contextVehicle, $binary, $mime, $caption);
        } catch (\Throwable $exception) {
            $this->sendExtractionError($chatId, $exception);

            return;
        }

        $this->queueFuelConfirmation($user, $chatId, $contextVehicle, $extracted);
    }

    /**
     * @param  array<string, mixed>  $extracted
     */
    private function queueFuelConfirmation(User $user, string $chatId, Vehicle $contextVehicle, array $extracted): void
    {
        $vehicle = $this->resolveVehicle($user, $extracted['plate'] ?? null) ?? $contextVehicle;
        $date = $extracted['date'] ?? Carbon::today()->toDateString();
        $odometer = $extracted['odometer'] ?? null;
        $volume = $extracted['volume'] ?? null;

        if ($odometer === null || $volume === null || bccomp((string) $volume, '0', 3) <= 0) {
            $this->telegram->sendMessage(
                $chatId,
                "🤔 No pude identificar el odómetro y el volumen de la tanqueada.\n"
                .'Intenta de nuevo con algo como: «Tanqueé 10 galones a 16.500, odómetro 24.300, estación Terpel».',
            );

            return;
        }

        $payload = [
            'date' => $date,
            'odometer' => Money::normalize($odometer),
            'volume' => bcadd((string) $volume, '0', 3),
            'unit_price' => isset($extracted['unit_price']) && $extracted['unit_price'] !== null
                ? Money::normalize($extracted['unit_price'])
                : null,
            'total_cost' => isset($extracted['total_cost']) && $extracted['total_cost'] !== null
                ? Money::normalize($extracted['total_cost'])
                : null,
            'is_full_tank' => (bool) ($extracted['is_full_tank'] ?? true),
            'station' => $extracted['station'] ?? null,
            'fuel_grade' => $extracted['fuel_grade'] ?? null,
        ];

        if ($payload['total_cost'] === null && $payload['unit_price'] !== null) {
            $payload['total_cost'] = Money::normalize(bcmul($payload['volume'], $payload['unit_price'], 2));
        }

        if ($payload['unit_price'] === null && $payload['total_cost'] !== null) {
            $payload['unit_price'] = Money::normalize(bcdiv($payload['total_cost'], $payload['volume'], 2));
        }

        $pendingId = Str::random(24);
        $key = $this->pendingKey($pendingId);

        Cache::put($key, [
            'user_id' => $user->id,
            'vehicle_id' => $vehicle->id,
            'chat_id' => $chatId,
            'payload' => $payload,
        ], now()->addMinutes(self::PENDING_TTL_MINUTES));

        $currency = (string) ($user->settingsWithDefaults()['currency'] ?? 'COP');
        $unit = $vehicle->volume_unit === 'l' ? 'L' : 'gal';
        $total = $payload['total_cost'] !== null
            ? $currency.' '.number_format((float) $payload['total_cost'], 0, ',', '.')
            : 'sin total';

        $lines = [
            '⛽ Revisa tu tanqueada antes de guardar:',
            '',
            "🚗 {$vehicle->brand} {$vehicle->model} · {$vehicle->plate}",
            "📅 Fecha: {$payload['date']}",
            '🛣️ Odómetro: '.number_format((float) $payload['odometer'], 0, ',', '.').' km',
            '⛽ Volumen: '.rtrim(rtrim($payload['volume'], '0'), '.')." {$unit}",
            "💵 Total: {$total}",
        ];

        if ($payload['station'] !== null) {
            $lines[] = "🏪 Estación: {$payload['station']}";
        }

        if ($payload['fuel_grade'] !== null) {
            $lines[] = "🧪 Combustible: {$payload['fuel_grade']}";
        }

        $lines[] = '';
        $lines[] = '¿La guardo así?';

        $this->telegram->sendMessage($chatId, implode("\n", $lines), [
            'inline_keyboard' => [
                [
                    ['text' => '✅ Guardar', 'callback_data' => "fuel:save:{$pendingId}"],
                    ['text' => '✏️ Corregir', 'callback_data' => "fuel:edit:{$pendingId}"],
                ],
                [
                    ['text' => '❌ Cancelar', 'callback_data' => "fuel:cancel:{$pendingId}"],
                ],
            ],
        ]);
    }

    /**
     * @param  array<string, mixed>  $callback
     */
    private function handleCallbackQuery(array $callback): void
    {
        $callbackId = (string) ($callback['id'] ?? '');
        $data = (string) ($callback['data'] ?? '');
        $chatId = (string) data_get($callback, 'message.chat.id', '');
        $messageId = (int) data_get($callback, 'message.message_id', 0);

        if (! preg_match('/^fuel:(save|edit|cancel):([A-Za-z0-9]+)$/', $data, $matches)) {
            if ($callbackId !== '') {
                $this->telegram->answerCallbackQuery($callbackId, 'Acción no reconocida.');
            }

            return;
        }

        $action = $matches[1];
        $pendingId = $matches[2];
        $key = $this->pendingKey($pendingId);
        $pending = Cache::get($key);

        if (! is_array($pending) || (string) ($pending['chat_id'] ?? '') !== $chatId) {
            if ($callbackId !== '') {
                $this->telegram->answerCallbackQuery($callbackId, 'Esta confirmación ya expiró. Envía la tanqueada de nuevo.', true);
            }

            return;
        }

        if ($action === 'edit') {
            Cache::forget($key);
            $this->clearKeyboard($chatId, $messageId);

            if ($callbackId !== '') {
                $this->telegram->answerCallbackQuery($callbackId);
            }

            $this->telegram->sendMessage(
                $chatId,
                '✏️ Envíame de nuevo la tanqueada corregida (texto o foto) y preparo otro resumen.',
            );

            return;
        }

        if ($action === 'cancel') {
            Cache::forget($key);
            $this->clearKeyboard($chatId, $messageId);

            if ($callbackId !== '') {
                $this->telegram->answerCallbackQuery($callbackId);
            }

            $this->telegram->sendMessage($chatId, '❌ Cancelé la tanqueada. No guardé nada.');

            return;
        }

        $user = User::find($pending['user_id'] ?? null);
        $vehicle = $user?->vehicles()->find($pending['vehicle_id'] ?? null);

        if ($user === null || $vehicle === null) {
            Cache::forget($key);
            $this->clearKeyboard($chatId, $messageId);

            if ($callbackId !== '') {
                $this->telegram->answerCallbackQuery($callbackId, 'No encontré la cuenta o el vehículo.', true);
            }

            return;
        }

        $payload = is_array($pending['payload'] ?? null) ? $pending['payload'] : [];
        $payload['source'] = 'telegram';

        try {
            /** @var FuelLog $log */
            $log = $this->fuelLogs->store($vehicle, $payload);
        } catch (ValidationException $exception) {
            Cache::forget($key);
            $this->clearKeyboard($chatId, $messageId);
            $message = (string) collect($exception->errors())->flatten()->first();

            if ($callbackId !== '') {
                $this->telegram->answerCallbackQuery($callbackId, $message, true);
            }

            $this->telegram->sendMessage(
                $chatId,
                "⚠️ No guardé la tanqueada: {$message}\nEnvíame los datos corregidos y lo intentamos otra vez.",
            );

            return;
        } catch (\Throwable $exception) {
            Log::error('Telegram fuel log save failed', ['error' => $exception->getMessage()]);

            if ($callbackId !== '') {
                $this->telegram->answerCallbackQuery($callbackId, 'No pude guardar la tanqueada. Intenta de nuevo.', true);
            }

            return;
        }

        Cache::forget($key);
        CacheKeys::forgetVehicle($user->id, $vehicle->id);
        $this->clearKeyboard($chatId, $messageId);

        if ($callbackId !== '') {
            $this->telegram->answerCallbackQuery($callbackId, 'Tanqueada guardada.');
        }

        $vehicle->refresh();
        $currency = (string) ($user->settingsWithDefaults()['currency'] ?? 'COP');
        $unit = $vehicle->volume_unit === 'l' ? 'L' : 'gal';
        $date = $log->date?->format('d/m/Y') ?? (string) $payload['date'];

        $this->telegram->sendMessage(
            $chatId,
            "✅ Tanqueada guardada para {$vehicle->brand} {$vehicle->model} ({$vehicle->plate}).\n"
            ."📅 {$date} · 🛣️ ".Money::normalize($vehicle->current_odometer).' km'.' actuales'
            .' · ⛽ '.rtrim(rtrim((string) $log->volume, '0'), '.')." {$unit}"
            .' · 💵 '.$currency.' '.number_format((float) $log->total_cost, 0, ',', '.'),
        );
    }

    private function clearKeyboard(string $chatId, int $messageId): void
    {
        if ($messageId <= 0) {
            return;
        }

        try {
            $this->telegram->editMessageReplyMarkup($chatId, $messageId, ['inline_keyboard' => []]);
        } catch (\Throwable) {
            // The message may be too old to edit; the confirmation is already resolved.
        }
    }

    private function resolveVehicle(User $user, ?string $plate): ?Vehicle
    {
        $vehicles = $user->vehicles()->get();

        if ($plate !== null && $plate !== '') {
            $normalized = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $plate));
            $match = $vehicles->first(
                fn (Vehicle $vehicle): bool => strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $vehicle->plate)) === $normalized,
            );

            if ($match !== null) {
                return $match;
            }
        }

        return $vehicles->count() === 1 ? $vehicles->first() : null;
    }

    private function userForChat(string $chatId): ?User
    {
        return User::query()->where('telegram_chat_id', $chatId)->first();
    }

    private function sendExtractionError(string $chatId, \Throwable $exception): void
    {
        $message = match (true) {
            $exception instanceof AiNotConfiguredException => 'El lector con IA no está configurado todavía. Pide al administrador que configure NVIDIA_API_KEY.',
            $exception instanceof ConnectionException => 'La IA no respondió a tiempo. Intenta de nuevo en un momento.',
            $exception instanceof RequestException => 'La IA rechazó la solicitud. Intenta con otra foto o texto.',
            $exception instanceof \RuntimeException => $exception->getMessage(),
            default => 'No pude procesar tu mensaje. Intenta de nuevo.',
        };

        $this->telegram->sendMessage($chatId, '⚠️ '.$message);
    }

    private function pendingKey(string $pendingId): string
    {
        return 'telegram:fuel:pending:'.$pendingId;
    }
}
