<?php

namespace App\Services;

use App\Exceptions\AiNotConfiguredException;
use App\Models\FuelLog;
use App\Models\MaintenanceLog;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\CacheKeys;
use App\Support\Money;
use App\Support\SafeLogger;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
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
        private readonly MaintenanceLogService $maintenanceLogs,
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
            Cache::forget($this->awaitingKey($chatId));
            $largest = $photo[array_key_last($photo)];
            $fileId = (string) ($largest['file_id'] ?? '');

            if ($fileId !== '') {
                $this->handleReceiptPhoto($user, $chatId, $fileId, 'image/jpeg', $text !== '' ? $text : null);
            }

            return;
        }

        if (is_array($document) && str_starts_with((string) ($document['mime_type'] ?? ''), 'image/')) {
            Cache::forget($this->awaitingKey($chatId));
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

        $awaiting = Cache::get($this->awaitingKey($chatId));

        if (is_array($awaiting) && (int) ($awaiting['user_id'] ?? 0) === $user->id) {
            if (preg_match('/(\d[\d.,]*)/', $text, $matches) === 1) {
                $digits = preg_replace('/[^\d]/', '', $matches[1]) ?? '';

                if ($digits !== '' && (int) $digits > 0) {
                    Cache::forget($this->awaitingKey($chatId));
                    $extracted = is_array($awaiting['extracted'] ?? null) ? $awaiting['extracted'] : [];
                    $extracted['odometer'] = Money::normalize($digits);
                    $contextVehicle = $user->vehicles()->orderBy('id')->first();

                    if ($contextVehicle !== null) {
                        $this->queueMaintenanceConfirmation($user, $chatId, $contextVehicle, $extracted);
                    }

                    return;
                }
            }

            $this->telegram->sendMessage(
                $chatId,
                '🛣️ Envíame solo el odómetro actual en kilómetros (ejemplo: 85300). Si quieres cancelar, escribe /cancelar.',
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

        if (in_array($command, ['/cancel', '/cancelar'], true)) {
            Cache::forget($this->awaitingKey($chatId));
            $this->telegram->sendMessage($chatId, '❌ Cancelé el registro pendiente.');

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
            .'Escríbeme una tanqueada o envíame la foto de una factura de combustible o de taller y yo preparo el registro para que lo confirmes.',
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
            ."• Foto: envíame una factura de combustible o de taller y extraigo los datos con IA.\n"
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

        if (($extracted['document_type'] ?? 'fuel') === 'maintenance') {
            $this->queueMaintenanceConfirmation($user, $chatId, $contextVehicle, $extracted);

            return;
        }

        if (($extracted['document_type'] ?? 'fuel') === 'unknown') {
            $this->telegram->sendMessage(
                $chatId,
                '🤔 No reconocí esta imagen como una factura de combustible o de taller. Intenta con una foto más nítida o envíame el texto de la tanqueada.',
            );

            return;
        }

        $this->queueFuelConfirmation($user, $chatId, $contextVehicle, $extracted);
    }

    /**
     * @param  array<string, mixed>  $extracted
     */
    private function queueMaintenanceConfirmation(User $user, string $chatId, Vehicle $contextVehicle, array $extracted): void
    {
        $vehicle = $this->resolveVehicle($user, $extracted['plate'] ?? null) ?? $contextVehicle;
        $date = $extracted['date'] ?? Carbon::today()->toDateString();
        $odometer = $extracted['odometer'] ?? null;

        if ($odometer === null) {
            Cache::put($this->awaitingKey($chatId), [
                'user_id' => $user->id,
                'vehicle_id' => $vehicle->id,
                'chat_id' => $chatId,
                'extracted' => $extracted,
            ], now()->addMinutes(self::PENDING_TTL_MINUTES));

            $this->telegram->sendMessage(
                $chatId,
                "🛠️ Leí tu factura de mantenimiento, pero no muestra el odómetro.\n"
                .'¿Cuál es el odómetro actual del vehículo en km? Respóndeme solo con el número (ejemplo: 85300).',
            );

            return;
        }

        $categories = $user->settingsWithDefaults()['vehicle']['maintenance_categories'] ?? ['oil_filters', 'brakes', 'suspension', 'timing_belt', 'tires', 'electrical', 'bodywork', 'other'];
        $category = (string) ($extracted['category'] ?? 'other');

        if (! in_array($category, $categories, true)) {
            $category = in_array('other', $categories, true) ? 'other' : (string) $categories[0];
        }

        $items = [];

        foreach (is_array($extracted['items'] ?? null) ? $extracted['items'] : [] as $item) {
            if (! is_array($item) || trim((string) ($item['part_name'] ?? '')) === '') {
                continue;
            }

            $items[] = [
                'part_name' => (string) $item['part_name'],
                'brand' => $item['brand'] ?? null,
                'part_number' => $item['part_number'] ?? null,
                'quantity' => (string) ($item['quantity'] ?? '1'),
                'unit_cost' => (string) ($item['unit_cost'] ?? '0'),
            ];
        }

        $payload = [
            'date' => $date,
            'odometer' => Money::normalize($odometer),
            'type' => 'corrective',
            'category' => $category,
            'shop_name' => $extracted['shop_name'] ?? null,
            'labor_cost' => $extracted['labor_cost'] ?? '0.00',
            'parts_cost' => $extracted['parts_cost'] ?? '0.00',
            'notes' => $extracted['notes'] ?? null,
            'items' => $items,
            'manual_odometer_correction' => false,
        ];

        $pendingId = Str::random(24);
        $key = $this->pendingKey($pendingId, 'maint');

        Cache::put($key, [
            'user_id' => $user->id,
            'vehicle_id' => $vehicle->id,
            'chat_id' => $chatId,
            'payload' => $payload,
        ], now()->addMinutes(self::PENDING_TTL_MINUTES));

        $currency = (string) ($user->settingsWithDefaults()['currency'] ?? 'COP');
        $total = bcadd(Money::normalize($payload['labor_cost']), Money::normalize($payload['parts_cost']), 2);
        $lines = [
            '🛠️ Revisa tu mantenimiento antes de guardar:',
            '',
            "🚗 {$vehicle->brand} {$vehicle->model} · {$vehicle->plate}",
            "📅 Fecha: {$payload['date']}",
            '🛣️ Odómetro: '.number_format((float) $payload['odometer'], 0, ',', '.').' km',
            '🔧 Categoría: '.$this->maintenanceCategoryLabel($category),
        ];

        if ($payload['shop_name'] !== null) {
            $lines[] = "🏪 Taller: {$payload['shop_name']}";
        }

        if ($items !== []) {
            $lines[] = '';
            $lines[] = '🧰 Ítems detectados:';
            foreach ($items as $item) {
                $lines[] = '• '.$item['part_name'].' × '.rtrim(rtrim((string) $item['quantity'], '0'), '.')
                    .' — '.$currency.' '.number_format((float) $item['unit_cost'], 0, ',', '.');
            }
        }

        $lines[] = '';
        $lines[] = '💵 Mano de obra: '.$currency.' '.number_format((float) $payload['labor_cost'], 0, ',', '.');
        $lines[] = '🧾 Repuestos: '.$currency.' '.number_format((float) $payload['parts_cost'], 0, ',', '.');
        $lines[] = '💰 Total: '.$currency.' '.number_format((float) ($extracted['total_cost'] ?? $total), 0, ',', '.');
        $lines[] = '';
        $lines[] = '¿Lo guardo así?';

        $this->telegram->sendMessage($chatId, implode("\n", $lines), [
            'inline_keyboard' => [
                [
                    ['text' => '✅ Guardar', 'callback_data' => "maint:save:{$pendingId}"],
                    ['text' => '✏️ Corregir', 'callback_data' => "maint:edit:{$pendingId}"],
                ],
                [
                    ['text' => '❌ Cancelar', 'callback_data' => "maint:cancel:{$pendingId}"],
                ],
            ],
        ]);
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
        $key = $this->pendingKey($pendingId, 'fuel');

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

        if (! preg_match('/^(fuel|maint):(save|edit|cancel):([A-Za-z0-9]+)$/', $data, $matches)) {
            if ($callbackId !== '') {
                $this->telegram->answerCallbackQuery($callbackId, 'Acción no reconocida.');
            }

            return;
        }

        $type = $matches[1];
        $action = $matches[2];
        $pendingId = $matches[3];
        $key = $this->pendingKey($pendingId, $type);
        $pending = Cache::get($key);

        if (! is_array($pending) || (string) ($pending['chat_id'] ?? '') !== $chatId) {
            if ($callbackId !== '') {
                $this->telegram->answerCallbackQuery($callbackId, 'Esta confirmación ya expiró. Envía el registro de nuevo.', true);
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
                $type === 'maint'
                    ? '✏️ Envíame de nuevo la factura de mantenimiento corregida y preparo otro resumen.'
                    : '✏️ Envíame de nuevo la tanqueada corregida (texto o foto) y preparo otro resumen.',
            );

            return;
        }

        if ($action === 'cancel') {
            Cache::forget($key);
            $this->clearKeyboard($chatId, $messageId);

            if ($callbackId !== '') {
                $this->telegram->answerCallbackQuery($callbackId);
            }

            $this->telegram->sendMessage(
                $chatId,
                $type === 'maint' ? '❌ Cancelé el mantenimiento. No guardé nada.' : '❌ Cancelé la tanqueada. No guardé nada.',
            );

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

        if ($type === 'maint') {
            $this->saveMaintenancePending($user, $vehicle, $chatId, $messageId, $callbackId, $key, $payload);

            return;
        }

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
            SafeLogger::error('Telegram fuel log save failed', ['error' => $exception->getMessage()]);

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

    /**
     * @param  array<string, mixed>  $payload
     */
    private function saveMaintenancePending(
        User $user,
        Vehicle $vehicle,
        string $chatId,
        int $messageId,
        string $callbackId,
        string $key,
        array $payload,
    ): void {
        try {
            /** @var MaintenanceLog $log */
            $log = $this->maintenanceLogs->store($vehicle, $payload);
        } catch (ValidationException $exception) {
            Cache::forget($key);
            $this->clearKeyboard($chatId, $messageId);
            $message = (string) collect($exception->errors())->flatten()->first();

            if ($callbackId !== '') {
                $this->telegram->answerCallbackQuery($callbackId, $message, true);
            }

            $this->telegram->sendMessage(
                $chatId,
                "⚠️ No guardé el mantenimiento: {$message}\nEnvíame la factura corregida o registra el odómetro actualizado.",
            );

            return;
        } catch (\Throwable $exception) {
            SafeLogger::error('Telegram maintenance log save failed', ['error' => $exception->getMessage()]);

            if ($callbackId !== '') {
                $this->telegram->answerCallbackQuery($callbackId, 'No pude guardar el mantenimiento. Intenta de nuevo.', true);
            }

            return;
        }

        Cache::forget($key);
        CacheKeys::forgetVehicle($user->id, $vehicle->id);
        $this->clearKeyboard($chatId, $messageId);

        if ($callbackId !== '') {
            $this->telegram->answerCallbackQuery($callbackId, 'Mantenimiento guardado.');
        }

        $vehicle->refresh();
        $currency = (string) ($user->settingsWithDefaults()['currency'] ?? 'COP');
        $date = $log->date?->format('d/m/Y') ?? (string) $payload['date'];

        $this->telegram->sendMessage(
            $chatId,
            "✅ Mantenimiento guardado para {$vehicle->brand} {$vehicle->model} ({$vehicle->plate}).\n"
            ."📅 {$date} · 🛣️ ".Money::normalize($vehicle->current_odometer).' km actuales'
            .' · 💵 '.$currency.' '.number_format((float) $log->total_cost, 0, ',', '.'),
        );
    }

    private function maintenanceCategoryLabel(string $category): string
    {
        return match ($category) {
            'oil_filters' => 'Aceite y filtros',
            'brakes' => 'Frenos',
            'suspension' => 'Suspensión',
            'timing_belt' => 'Correas / distribución',
            'tires' => 'Llantas',
            'electrical' => 'Electricidad',
            'bodywork' => 'Carrocería',
            default => 'Otros',
        };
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
        SafeLogger::error('Telegram receipt extraction failed', [
            'exception' => $exception::class,
            'error' => $exception->getMessage(),
        ]);

        $message = match (true) {
            $exception instanceof AiNotConfiguredException => 'El lector con IA no está disponible en este momento. Puedes registrar la factura manualmente desde la app.',
            $exception instanceof ConnectionException => 'No pude leer la factura porque el servicio de IA tardó demasiado. Intenta de nuevo en unos minutos o registra los datos manualmente.',
            $exception instanceof RequestException => 'No pude leer la factura en este momento. Intenta de nuevo en unos minutos o registra los datos manualmente.',
            $exception instanceof \RuntimeException => 'No pude leer la factura. Intenta con una foto más nítida y bien iluminada, o registra los datos manualmente.',
            default => 'No pude procesar tu mensaje. Intenta de nuevo o registra los datos manualmente.',
        };

        $this->telegram->sendMessage($chatId, '⚠️ '.$message);
    }

    private function pendingKey(string $pendingId, string $type = 'fuel'): string
    {
        return 'telegram:'.$type.':pending:'.$pendingId;
    }

    private function awaitingKey(string $chatId): string
    {
        return 'telegram:maintenance:awaiting:'.$chatId;
    }
}
