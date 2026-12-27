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
 * voice notes, receipt photos (NVIDIA NIM OCR) and inline confirmation before
 * saving.
 */
final class TelegramWebhookService
{
    private const PENDING_TTL_MINUTES = 30;

    private const MAINTENANCE_PROMPT = 'Está bien. Cuéntame por audio o mensaje qué mantenimiento le hiciste al carro, o envíame la factura y saco los datos. También puedes combinar la factura con un audio o mensaje para agregar lo que falte.';

    private const FUEL_PROMPT = 'Perfecto. Cuéntame por audio o mensaje la tanqueada (galones, valor y odómetro), o mándame directamente la factura.';

    public function __construct(
        private readonly TelegramBotService $telegram,
        private readonly TelegramLinkService $links,
        private readonly VehicleReceiptExtractorService $extractor,
        private readonly SpeechToTextService $speech,
        private readonly FuelLogService $fuelLogs,
        private readonly MaintenanceLogService $maintenanceLogs,
        private readonly PicoPlacaService $picoPlaca,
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
        $caption = trim((string) data_get($message, 'caption', ''));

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
        $voice = $message['voice'] ?? null;
        $audio = $message['audio'] ?? null;

        if (is_array($photo) && $photo !== []) {
            Cache::forget($this->awaitingKey($chatId));
            $largest = $photo[array_key_last($photo)];
            $fileId = (string) ($largest['file_id'] ?? '');
            $effectiveCaption = $text !== '' ? $text : ($caption !== '' ? $caption : null);
            $hintOverride = $this->consumeAwaitingDetailsIntent($chatId, $user->id);

            if ($fileId !== '') {
                $this->handleReceiptPhoto($user, $chatId, $fileId, 'image/jpeg', $effectiveCaption, $hintOverride);
            }

            return;
        }

        if (is_array($document) && str_starts_with((string) ($document['mime_type'] ?? ''), 'image/')) {
            Cache::forget($this->awaitingKey($chatId));
            $fileId = (string) ($document['file_id'] ?? '');
            $documentCaption = trim((string) ($document['caption'] ?? ''));
            $effectiveCaption = $text !== '' ? $text : ($caption !== '' ? $caption : ($documentCaption !== '' ? $documentCaption : null));
            $hintOverride = $this->consumeAwaitingDetailsIntent($chatId, $user->id);

            if ($fileId !== '') {
                $this->handleReceiptPhoto(
                    $user,
                    $chatId,
                    $fileId,
                    (string) $document['mime_type'],
                    $effectiveCaption,
                    $hintOverride,
                );
            }

            return;
        }

        if (is_array($voice) || is_array($audio)) {
            $media = is_array($voice) ? $voice : $audio;
            $mediaCaption = $text !== '' ? $text : ($caption !== '' ? $caption : null);
            $this->handleVoiceMessage($user, $chatId, $media, $mediaCaption);

            return;
        }

        if ($text === '') {
            $detailsIntent = $this->awaitingDetailsIntent($chatId);

            if ($detailsIntent !== null) {
                $this->sendIntentPrompt($chatId, $user, $detailsIntent);

                return;
            }

            $this->telegram->sendMessage(
                $chatId,
                'Envíame el audio, el texto de tu tanqueada o mantenimiento, o una foto de la factura. Ejemplo: «Tanqueé 10 galones a 16.500, odómetro 24.300, estación Terpel».',
            );

            return;
        }

        $this->processTextInput($user, $chatId, $text);
    }

    private function processTextInput(User $user, string $chatId, string $text, ?string $caption = null): void
    {
        $text = trim($text);

        if ($text === '') {
            return;
        }

        $normalizedText = $this->normalizeText($text);

        if (in_array($normalizedText, ['cancelar', 'cancela', 'cancelar registro', 'cancela el registro'], true)) {
            $this->cancelChat($chatId);
            $this->telegram->sendMessage($chatId, '❌ Cancelé el registro pendiente.');

            return;
        }

        if ($this->isPicoPlacaQuery($text)) {
            $this->answerPicoPlaca($user, $chatId, $text);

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
                    $contextVehicle = $user->vehicles()->find($awaiting['vehicle_id'] ?? null)
                        ?? $user->vehicles()->orderBy('id')->first();

                    if ($contextVehicle !== null) {
                        $awaitingContext = is_array($awaiting['context'] ?? null) ? $awaiting['context'] : [];

                        if (($awaiting['record_type'] ?? 'maintenance') === 'fuel') {
                            $this->queueFuelConfirmation($user, $chatId, $contextVehicle, $extracted);
                        } else {
                            $pendingId = is_string($awaiting['pending_id'] ?? null) ? $awaiting['pending_id'] : null;
                            $this->queueMaintenanceConfirmation($user, $chatId, $contextVehicle, $extracted, $pendingId, $awaitingContext);
                        }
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

        $activeMaintenanceId = Cache::get($this->activeMaintenanceKey($chatId));

        if (is_string($activeMaintenanceId) && $activeMaintenanceId !== '') {
            $pending = Cache::get($this->pendingKey($activeMaintenanceId, 'maint'));

            if (is_array($pending) && (string) ($pending['chat_id'] ?? '') === $chatId) {
                if ($this->isGreeting($text)) {
                    $this->telegram->sendMessage(
                        $chatId,
                        'Tu mantenimiento pendiente sigue abierto. Envíame el audio, el mensaje o la factura con la corrección, o pulsa Guardar, Corregir o Cancelar en el resumen.',
                    );

                    return;
                }

                $payload = is_array($pending['payload'] ?? null) ? $pending['payload'] : [];
                $pendingContext = is_array($pending['context'] ?? null) ? $pending['context'] : [];
                $this->handleMaintenanceText($user, $chatId, $text, $payload, $activeMaintenanceId, $pendingContext);

                return;
            }

            Cache::forget($this->activeMaintenanceKey($chatId));
        }

        $detailsIntent = $this->awaitingDetailsIntent($chatId);

        if ($detailsIntent !== null) {
            if ($this->isGreeting($text)) {
                $this->sendIntentPrompt($chatId, $user, $detailsIntent);

                return;
            }

            Cache::forget($this->awaitingDetailsKey($chatId));

            if ($detailsIntent === 'fuel') {
                $this->handleFuelText($user, $chatId, $text);

                return;
            }

            $this->handleMaintenanceText($user, $chatId, $text);

            return;
        }

        if ($this->isGreeting($text)) {
            $this->askIntent($chatId, $user, ['type' => 'greeting'], '¡Hola! ¿Qué quieres registrar en VeyraLife Auto?');

            return;
        }

        $hint = $this->detectHint($text);

        if ($hint === 'maintenance') {
            $this->handleMaintenanceText($user, $chatId, $text);

            return;
        }

        if ($hint === 'fuel') {
            $this->handleFuelText($user, $chatId, $text);

            return;
        }

        $this->askIntent($chatId, $user, ['type' => 'text', 'text' => $text]);
    }

    /**
     * @param  array<string, mixed>  $media
     */
    private function handleVoiceMessage(User $user, string $chatId, array $media, ?string $caption = null): void
    {
        $fileId = (string) ($media['file_id'] ?? '');

        if ($fileId === '') {
            $this->telegram->sendMessage($chatId, '🎙️ No pude leer ese audio. ¿Me lo escribes o me envías la factura?');

            return;
        }

        $duration = (int) ($media['duration'] ?? 0);
        $maxSeconds = (int) config('services.nvidia.transcription_max_seconds', 120);

        if ($maxSeconds > 0 && $duration > $maxSeconds) {
            $this->telegram->sendMessage(
                $chatId,
                "🎙️ El audio es demasiado largo (máximo {$maxSeconds} segundos). ¿Me lo escribes o me envías la factura?",
            );

            return;
        }

        $mime = trim((string) ($media['mime_type'] ?? '')) ?: 'audio/ogg';

        try {
            $filePath = $this->telegram->getFile($fileId);
            $binary = $this->telegram->downloadFile($filePath);
            $extension = pathinfo($filePath, PATHINFO_EXTENSION) ?: 'ogg';
            $transcription = $this->speech->transcribe($binary, $mime, 'audio.'.$extension);
        } catch (\Throwable $exception) {
            SafeLogger::error('Telegram audio transcription failed', [
                'exception' => $exception::class,
                'error' => $exception->getMessage(),
            ]);
            $this->telegram->sendMessage($chatId, '🎙️ No pude escuchar el audio. ¿Me lo escribes o me envías la factura?');

            return;
        }

        $transcript = trim((string) ($transcription['text'] ?? ''));

        if ($transcript === '') {
            $this->telegram->sendMessage($chatId, '🎙️ No alcancé a entender el audio. ¿Me lo escribes o me envías la factura?');

            return;
        }

        $this->processTextInput($user, $chatId, $transcript, $caption);
    }

    private function handleCommand(string $chatId, string $text): void
    {
        $parts = preg_split('/\s+/', $text, 2) ?: [$text];
        $command = strtolower((string) preg_replace('/@.*$/', '', $parts[0]));
        $argument = trim((string) ($parts[1] ?? ''));

        if (in_array($command, ['/picoplaca', '/pico', '/pico-placa'], true)) {
            $user = $this->userForChat($chatId);

            if ($user === null) {
                $this->telegram->sendMessage(
                    $chatId,
                    "🔗 Este chat todavía no está vinculado a VeyraLife.\n\n"
                    .'Abre VeyraLife Auto → Integraciones y pulsa «Conectar Telegram», o envía /start con tu código.',
                );

                return;
            }

            $this->answerPicoPlaca($user, $chatId, $argument);

            return;
        }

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
            $this->cancelChat($chatId);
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

    private function cancelChat(string $chatId): void
    {
        $activeId = Cache::get($this->activeMaintenanceKey($chatId));

        if (is_string($activeId) && $activeId !== '') {
            Cache::forget($this->pendingKey($activeId, 'maint'));
        }

        Cache::forget($this->awaitingKey($chatId));
        Cache::forget($this->activeMaintenanceKey($chatId));
        Cache::forget($this->awaitingDetailsKey($chatId));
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
            .'Escríbeme una tanqueada, envíame un audio o una foto de la factura y yo preparo el registro para que lo confirmes.',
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
            ."• Texto o audio: «Tanqueé 10 galones a 16.500, odómetro 24.300, Terpel» o «Le hice balanceo y alineación».\n"
            ."• Foto: envíame una factura de combustible o de taller y extraigo los datos con IA.\n"
            ."• Complemento: después de la factura puedes contarme por audio o mensaje qué más se le hizo.\n"
            ."• Confirmación: te muestro el resumen con botones Guardar / Corregir / Cancelar.\n"
            ."• Pico y placa: pregúntame «¿Tengo pico y placa hoy?» o «¿y mañana?», o usa /picoplaca.\n"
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

    private function handleReceiptPhoto(
        User $user,
        string $chatId,
        string $fileId,
        string $mime,
        ?string $caption,
        ?string $hintOverride = null,
    ): void {
        $contextVehicle = $user->vehicles()->orderBy('id')->first();

        if ($contextVehicle === null) {
            $this->telegram->sendMessage(
                $chatId,
                'Primero registra tu vehículo en VeyraLife Auto para poder guardar registros del vehículo.',
            );

            return;
        }

        $hint = $hintOverride ?? $this->detectHint($caption);

        try {
            $filePath = $this->telegram->getFile($fileId);
            $binary = $this->telegram->downloadFile($filePath);
            $extracted = $this->extractor->extractFromImage($user, $contextVehicle, $binary, $mime, $caption, $hint);
            $sourceText = $this->extractor->lastSourceText();
        } catch (\Throwable $exception) {
            $this->sendExtractionError($chatId, $exception);

            return;
        }

        if (($extracted['document_type'] ?? 'unknown') === 'maintenance') {
            $context = [
                'invoice_text' => $sourceText,
                'caption' => $caption,
            ];
            $pendingId = null;
            $activeId = Cache::get($this->activeMaintenanceKey($chatId));

            if (is_string($activeId) && $activeId !== '') {
                $existing = Cache::get($this->pendingKey($activeId, 'maint'));

                if (is_array($existing) && (string) ($existing['chat_id'] ?? '') === $chatId) {
                    $existingPayload = is_array($existing['payload'] ?? null) ? $existing['payload'] : [];
                    $existingContext = is_array($existing['context'] ?? null) ? $existing['context'] : [];

                    if (empty($existingContext['invoice_text'])) {
                        // A draft described by audio/text can be completed by the invoice.
                        $extracted = $this->extractor->mergeMaintenanceDraft(
                            $existingPayload,
                            $extracted,
                            $sourceText,
                            $caption,
                        );
                        $pendingId = $activeId;
                    }
                }
            }

            $this->queueMaintenanceConfirmation($user, $chatId, $contextVehicle, $extracted, $pendingId, $context);

            return;
        }

        if (($extracted['document_type'] ?? 'unknown') === 'fuel') {
            $this->queueFuelConfirmation($user, $chatId, $contextVehicle, $extracted);

            return;
        }

        $this->askIntent($chatId, $user, [
            'type' => 'photo',
            'file_id' => $fileId,
            'mime' => $mime,
            'caption' => $caption,
        ], '🤔 No estoy seguro de qué documento es. ¿Es una factura de mantenimiento o una tanqueada?');
    }

    private function handleMaintenanceText(
        User $user,
        string $chatId,
        string $text,
        array $context = [],
        ?string $pendingId = null,
        array $pendingContext = [],
    ): void {
        $contextVehicle = $user->vehicles()->orderBy('id')->first();

        if ($contextVehicle === null) {
            $this->telegram->sendMessage(
                $chatId,
                'Primero registra tu vehículo en VeyraLife Auto para poder guardar mantenimientos.',
            );

            return;
        }

        if ($pendingId !== null && $context !== []) {
            $bareAmount = $this->parseBareAmount($text);

            if ($bareAmount !== null) {
                $items = is_array($context['items'] ?? null) ? $context['items'] : [];
                $missingIndex = $this->firstMissingCostIndex($items);

                if ($missingIndex !== null) {
                    $items[$missingIndex]['unit_cost'] = $bareAmount;
                    $extracted = $this->extractedFromPayloadContext($context, $items);
                    $this->queueMaintenanceConfirmation($user, $chatId, $contextVehicle, $extracted, $pendingId, $pendingContext);

                    return;
                }
            }
        }

        $extractionContext = array_merge($context, $pendingContext);

        try {
            $extracted = $this->extractor->extractMaintenanceFromText($user, $contextVehicle, $text, $extractionContext);
        } catch (\Throwable $exception) {
            $this->sendExtractionError($chatId, $exception);

            return;
        }

        if (($extracted['document_type'] ?? 'maintenance') !== 'maintenance') {
            if ($pendingId === null) {
                $this->sendIntentPrompt($chatId, $user, 'maintenance');
            } else {
                $this->telegram->sendMessage(
                    $chatId,
                    'No pude interpretar ese mensaje para actualizar el mantenimiento. Envíame el audio, mensaje o factura con el servicio o valor que falta.',
                );
            }

            return;
        }

        $this->queueMaintenanceConfirmation($user, $chatId, $contextVehicle, $extracted, $pendingId, $pendingContext);
    }

    private function askIntent(string $chatId, User $user, array $input, ?string $intro = null): void
    {
        $token = Str::random(24);
        Cache::put('telegram:intent:'.$token, [
            'user_id' => $user->id,
            'chat_id' => $chatId,
            'input' => $input,
        ], now()->addMinutes(self::PENDING_TTL_MINUTES));

        $this->telegram->sendMessage(
            $chatId,
            $intro ?? "🤔 No estoy seguro de qué quieres registrar.\n¿Es un mantenimiento o una tanqueada?",
            [
                'inline_keyboard' => [[
                    ['text' => '🛠️ Mantenimiento', 'callback_data' => "intent:maint:{$token}"],
                    ['text' => '⛽ Tanqueada', 'callback_data' => "intent:fuel:{$token}"],
                ]],
            ],
        );
    }

    private function sendIntentPrompt(string $chatId, User $user, string $intent): void
    {
        $intent = $intent === 'fuel' ? 'fuel' : 'maintenance';

        Cache::put($this->awaitingDetailsKey($chatId), [
            'user_id' => $user->id,
            'chat_id' => $chatId,
            'intent' => $intent,
        ], now()->addMinutes(self::PENDING_TTL_MINUTES));

        $this->telegram->sendMessage(
            $chatId,
            $intent === 'fuel' ? self::FUEL_PROMPT : self::MAINTENANCE_PROMPT,
        );
    }

    private function awaitingDetailsIntent(string $chatId): ?string
    {
        $state = Cache::get($this->awaitingDetailsKey($chatId));

        if (! is_array($state) || (string) ($state['chat_id'] ?? '') !== $chatId) {
            return null;
        }

        $intent = (string) ($state['intent'] ?? '');

        return in_array($intent, ['fuel', 'maintenance'], true) ? $intent : null;
    }

    private function consumeAwaitingDetailsIntent(string $chatId, int $userId): ?string
    {
        $state = Cache::get($this->awaitingDetailsKey($chatId));

        if (! is_array($state) || (int) ($state['user_id'] ?? 0) !== $userId) {
            return null;
        }

        Cache::forget($this->awaitingDetailsKey($chatId));
        $intent = (string) ($state['intent'] ?? '');

        return in_array($intent, ['fuel', 'maintenance'], true) ? $intent : null;
    }

    private function isGreeting(string $text): bool
    {
        $normalized = $this->normalizeText($text);
        $normalized = preg_replace('/[^\p{L}\s]/u', '', $normalized) ?? '';
        $normalized = trim(preg_replace('/\s+/', ' ', $normalized) ?? '');

        return in_array($normalized, [
            'hola',
            'hola hola',
            'holi',
            'buenas',
            'buenos dias',
            'buen dia',
            'buenas tardes',
            'buenas noches',
            'hey',
            'hi',
            'saludos',
            'que tal',
        ], true);
    }

    private function isPicoPlacaQuery(string $text): bool
    {
        $normalized = $this->normalizeText($text);
        $phrases = [
            'pico y placa',
            'picoplaca',
            'pico placa',
            'pico-y-placa',
            'restriccion de placa',
            'restriccion vehicular',
            'puedo sacar el carro',
            'puedo mover el carro',
            'puedo conducir',
            'puedo andar en el carro',
        ];

        foreach ($phrases as $phrase) {
            if (str_contains($normalized, $phrase)) {
                return true;
            }
        }

        return str_contains($normalized, 'pico') && str_contains($normalized, 'placa');
    }

    private function answerPicoPlaca(User $user, string $chatId, ?string $input = null): void
    {
        $vehicles = $user->vehicles()->with('picoPlacaCity')->orderBy('id')->get();

        if ($vehicles->isEmpty()) {
            $this->telegram->sendMessage(
                $chatId,
                'Primero registra tu vehículo en VeyraLife Auto para consultar el pico y placa.',
            );

            return;
        }

        $blocks = [];
        $hasConfigured = false;

        foreach ($vehicles as $vehicle) {
            $timezone = $vehicle->picoPlacaCity?->timezone ?: 'America/Bogota';
            $date = $this->parsePicoPlacaDate($input, $timezone);
            $status = $this->picoPlaca->status($vehicle, $date);
            $lines = ["🚗 Pico y placa · {$vehicle->plate}"];

            if (! ($status['configured'] ?? false)) {
                $lines[] = 'No tienes ciudad de pico y placa configurada. Configúrala en VeyraLife Auto → Resumen → Pico y placa.';
            } else {
                $hasConfigured = true;
                $lines[] = "📍 {$status['city']['name']} · Último dígito: {$status['last_digit']}";
                $prefix = ($status['currently_restricted'] ?? false)
                    ? '🔴 '
                    : (($status['restricted'] ?? false) ? '⚠️ ' : '🟢 ');
                $lines[] = $prefix.$status['message'];

                if (($status['restricted_digits_today'] ?? []) !== []) {
                    $lines[] = '🔢 Dígitos del día: '.implode(', ', $status['restricted_digits_today']);
                }

                if (is_array($status['hours'] ?? null)) {
                    $lines[] = "🕒 Horario: {$status['hours']['start']}–{$status['hours']['end']}";
                }

                if (is_array($status['next_restriction'] ?? null)) {
                    $nextDate = Carbon::parse($status['next_restriction']['date'])->format('d/m/Y');
                    $lines[] = "📅 Próxima restricción: {$nextDate} ({$status['next_restriction']['start']}–{$status['next_restriction']['end']})";
                }
            }

            $blocks[] = implode("\n", $lines);
        }

        if ($hasConfigured) {
            $blocks[] = 'ℹ️ Información orientativa sujeta a cambios de la autoridad de movilidad.';
        }

        $this->telegram->sendMessage($chatId, implode("\n\n", $blocks));
    }

    private function parsePicoPlacaDate(?string $input, string $timezone): ?string
    {
        if ($input === null || trim($input) === '') {
            return null;
        }

        $clean = trim($input);

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $clean) === 1) {
            try {
                $parsed = Carbon::createFromFormat('Y-m-d', $clean, $timezone);

                if ($parsed !== false && $parsed->format('Y-m-d') === $clean) {
                    return $clean;
                }
            } catch (\Throwable) {
                // Ignore invalid explicit date and fall back to natural language parsing.
            }
        }

        $normalized = $this->normalizeText($clean);
        $now = Carbon::now($timezone)->startOfDay();

        if (str_contains($normalized, 'pasado manana')) {
            return $now->copy()->addDays(2)->toDateString();
        }

        if (str_contains($normalized, 'manana')) {
            return $now->copy()->addDay()->toDateString();
        }

        if (str_contains($normalized, 'hoy') || str_contains($normalized, 'ahora')) {
            return $now->toDateString();
        }

        $weekdays = [
            'lunes' => 1,
            'martes' => 2,
            'miercoles' => 3,
            'jueves' => 4,
            'viernes' => 5,
            'sabado' => 6,
            'domingo' => 7,
        ];

        foreach ($weekdays as $name => $isoDay) {
            if (str_contains($normalized, $name)) {
                $diff = ($isoDay - $now->dayOfWeekIso + 7) % 7;

                return $now->copy()->addDays($diff)->toDateString();
            }
        }

        return null;
    }

    private function detectHint(?string $text): ?string
    {
        if ($text === null || trim($text) === '') {
            return null;
        }

        $lower = mb_strtolower($text);
        $maintenanceKeywords = ['mantenimiento', 'taller', 'aceite', 'filtro', 'freno', 'pastilla', 'balanceo', 'alineacion', 'alineación', 'revision', 'revisión', 'bujia', 'bujía', 'correa', 'suspension', 'suspensión', 'amortiguador', 'rotacion', 'rotación', 'cambio de', 'reparacion', 'reparación', 'discos'];
        $fuelKeywords = ['tanque', 'tanqueo', 'tanqueada', 'galon', 'galón', 'galones', 'litro', 'litros', 'combustible', 'gasolina', 'diesel', 'diésel', 'estacion', 'estación', 'bomba', 'surtidor', 'terpel', 'primax', 'mobil', 'esso', 'biomax'];

        foreach ($maintenanceKeywords as $keyword) {
            if (str_contains($lower, $keyword)) {
                return 'maintenance';
            }
        }

        foreach ($fuelKeywords as $keyword) {
            if (str_contains($lower, $keyword)) {
                return 'fuel';
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $extracted
     * @param  array<string, mixed>  $context
     */
    private function queueMaintenanceConfirmation(
        User $user,
        string $chatId,
        Vehicle $contextVehicle,
        array $extracted,
        ?string $pendingId = null,
        array $context = [],
    ): void {
        $existingPending = null;

        if ($pendingId !== null) {
            $cached = Cache::get($this->pendingKey($pendingId, 'maint'));

            if (is_array($cached) && (string) ($cached['chat_id'] ?? '') === $chatId) {
                $existingPending = $cached;
            }
        }

        $mergedContext = array_merge(
            is_array($existingPending['context'] ?? null) ? $existingPending['context'] : [],
            array_filter($context, static fn (mixed $value): bool => $value !== null && $value !== ''),
        );

        $vehicle = $this->resolveVehicle($user, $extracted['plate'] ?? null) ?? $contextVehicle;
        $date = $extracted['date'] ?? Carbon::today()->toDateString();
        $odometer = $extracted['odometer'] ?? null;
        $odometerSource = 'invoice';

        if ($odometer === null || bccomp((string) $odometer, '0', 2) <= 0) {
            $currentOdometer = Money::normalize($vehicle->current_odometer);

            if (bccomp($currentOdometer, '0', 2) > 0) {
                $odometer = $currentOdometer;
                $odometerSource = 'vehicle';
            }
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
                'kind' => ($item['kind'] ?? 'part') === 'service' ? 'service' : 'part',
                'part_name' => (string) $item['part_name'],
                'brand' => $item['brand'] ?? null,
                'part_number' => $item['part_number'] ?? null,
                'quantity' => (string) ($item['quantity'] ?? '1'),
                'unit_cost' => (string) ($item['unit_cost'] ?? '0'),
            ];
        }

        if (! $this->isMeaningfulMaintenance($items, $extracted, $odometer)) {
            if ($pendingId !== null && $existingPending !== null) {
                $this->telegram->sendMessage(
                    $chatId,
                    'No pude interpretar ese mensaje para actualizar el mantenimiento. Envíame el audio, mensaje o factura con el servicio o valor que falta.',
                );
            } else {
                $this->sendIntentPrompt($chatId, $user, 'maintenance');
            }

            return;
        }

        if ($odometer === null || bccomp((string) $odometer, '0', 2) <= 0) {
            Cache::put($this->awaitingKey($chatId), [
                'user_id' => $user->id,
                'vehicle_id' => $vehicle->id,
                'chat_id' => $chatId,
                'record_type' => 'maintenance',
                'pending_id' => $pendingId,
                'context' => $mergedContext,
                'extracted' => $extracted,
            ], now()->addMinutes(self::PENDING_TTL_MINUTES));

            $this->telegram->sendMessage(
                $chatId,
                "🛠️ Leí tu factura de mantenimiento, pero no muestra un odómetro válido y el vehículo tampoco tiene odómetro registrado.\n"
                .'¿Cuál es el odómetro actual del vehículo en km? Respóndeme solo con el número (ejemplo: 85300).',
            );

            return;
        }

        $payload = [
            'date' => $date,
            'odometer' => Money::normalize($odometer),
            'type' => 'corrective',
            'category' => $category,
            'shop_name' => $extracted['shop_name'] ?? null,
            'labor_cost' => $extracted['labor_cost'] ?? '0.00',
            'parts_cost' => $extracted['parts_cost'] ?? '0.00',
            'services_cost' => $extracted['services_cost'] ?? '0.00',
            'notes' => $extracted['notes'] ?? null,
            'items' => $items,
            'manual_odometer_correction' => false,
        ];

        $pendingId ??= Str::random(24);
        $key = $this->pendingKey($pendingId, 'maint');

        Cache::put($key, [
            'user_id' => $user->id,
            'vehicle_id' => $vehicle->id,
            'chat_id' => $chatId,
            'payload' => $payload,
            'context' => $mergedContext,
        ], now()->addMinutes(self::PENDING_TTL_MINUTES));
        Cache::put($this->activeMaintenanceKey($chatId), $pendingId, now()->addMinutes(self::PENDING_TTL_MINUTES));
        Cache::forget($this->awaitingDetailsKey($chatId));

        $missingIndex = $this->firstMissingCostIndex($items);

        if ($missingIndex !== null) {
            $missingName = (string) ($items[$missingIndex]['part_name'] ?? 'ese ítem');
            $lines = [
                "💵 Me falta el valor de {$missingName}. ¿Cuánto costó?",
                'Si lo tienes en la factura, envíamela y lo tomo de ahí.',
            ];

            $this->telegram->sendMessage($chatId, implode("\n", $lines), [
                'inline_keyboard' => [[
                    ['text' => '❌ Cancelar', 'callback_data' => "maint:cancel:{$pendingId}"],
                ]],
            ]);

            return;
        }

        $currency = (string) ($user->settingsWithDefaults()['currency'] ?? 'COP');
        $labor = Money::normalize($payload['labor_cost']);
        $services = Money::normalize($payload['services_cost']);
        $parts = Money::normalize($payload['parts_cost']);
        $laborAndServices = Money::add($labor, $services);
        $total = Money::add($laborAndServices, $parts);

        if (bccomp($total, '0', 2) === 0 && isset($extracted['total_cost']) && $extracted['total_cost'] !== null) {
            $total = Money::normalize($extracted['total_cost']);
        }

        $lines = [
            '🛠️ Revisa tu mantenimiento antes de guardar:',
            '',
            "🚗 {$vehicle->brand} {$vehicle->model} · {$vehicle->plate}",
            "📅 Fecha: {$payload['date']}",
            '🛣️ Odómetro: '.number_format((float) $payload['odometer'], 0, ',', '.').' km'
                .($odometerSource === 'vehicle' ? ' (actual del vehículo)' : ''),
            '🔧 Categoría: '.$this->maintenanceCategoryLabel($category),
        ];

        if ($payload['shop_name'] !== null) {
            $lines[] = "🏪 Taller: {$payload['shop_name']}";
        }

        if ($items !== []) {
            $lines[] = '';
            $lines[] = '🧰 Ítems detectados:';
            foreach ($items as $item) {
                $kindLabel = $item['kind'] === 'service' ? 'Servicio' : 'Repuesto';
                $lines[] = '• ['.$kindLabel.'] '.$item['part_name'].' × '.rtrim(rtrim((string) $item['quantity'], '0'), '.')
                    .' — '.$currency.' '.number_format((float) $item['unit_cost'], 0, ',', '.');
            }
        }

        $lines[] = '';
        $lines[] = '🛠️ Mano de obra y servicios: '.$currency.' '.number_format((float) $laborAndServices, 0, ',', '.');
        $lines[] = '🧾 Repuestos: '.$currency.' '.number_format((float) $parts, 0, ',', '.');
        $lines[] = '💰 Total: '.$currency.' '.number_format((float) $total, 0, ',', '.');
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
        $odometerSource = 'invoice';
        $volume = $extracted['volume'] ?? null;

        if ($odometer === null || bccomp((string) $odometer, '0', 2) <= 0) {
            $currentOdometer = Money::normalize($vehicle->current_odometer);

            if (bccomp($currentOdometer, '0', 2) > 0) {
                $odometer = $currentOdometer;
                $odometerSource = 'vehicle';
            }
        }

        if ($volume === null || bccomp((string) $volume, '0', 3) <= 0) {
            $this->telegram->sendMessage(
                $chatId,
                "🤔 No pude identificar el volumen de la tanqueada.\n"
                .'Intenta de nuevo con algo como: «Tanqueé 10 galones a 16.500, odómetro 24.300, estación Terpel».',
            );

            return;
        }

        if ($odometer === null || bccomp((string) $odometer, '0', 2) <= 0) {
            Cache::put($this->awaitingKey($chatId), [
                'user_id' => $user->id,
                'vehicle_id' => $vehicle->id,
                'chat_id' => $chatId,
                'record_type' => 'fuel',
                'extracted' => $extracted,
            ], now()->addMinutes(self::PENDING_TTL_MINUTES));

            $this->telegram->sendMessage(
                $chatId,
                "⛽ Leí tu tanqueada, pero no muestra un odómetro válido y el vehículo tampoco tiene odómetro registrado.\n"
                .'¿Cuál es el odómetro actual del vehículo en km? Respóndeme solo con el número (ejemplo: 85300).',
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
        Cache::forget($this->awaitingDetailsKey($chatId));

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
            '🛣️ Odómetro: '.number_format((float) $payload['odometer'], 0, ',', '.').' km'
                .($odometerSource === 'vehicle' ? ' (actual del vehículo)' : ''),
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

        if (preg_match('/^intent:(fuel|maint):([A-Za-z0-9]+)$/', $data, $intentMatches)) {
            $this->handleIntentCallback($callbackId, $chatId, $messageId, $intentMatches[1], $intentMatches[2]);

            return;
        }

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
            $this->clearKeyboard($chatId, $messageId);

            if ($callbackId !== '') {
                $this->telegram->answerCallbackQuery($callbackId);
            }

            if ($type === 'maint') {
                // Keep the pending maintenance alive so a follow-up text can add
                // or correct services, and a new photo can replace it.
                Cache::put($key, $pending, now()->addMinutes(self::PENDING_TTL_MINUTES));
                Cache::put($this->activeMaintenanceKey($chatId), $pendingId, now()->addMinutes(self::PENDING_TTL_MINUTES));
                $this->telegram->sendMessage(
                    $chatId,
                    '✏️ Envíame la factura corregida o escríbeme/audio qué servicios o valores faltan o cambiaron (por ejemplo: «El balanceo y alineación también se le hizo»).',
                );

                return;
            }

            Cache::forget($key);
            $this->telegram->sendMessage(
                $chatId,
                '✏️ Envíame de nuevo la tanqueada corregida (texto o foto) y preparo otro resumen.',
            );

            return;
        }

        if ($action === 'cancel') {
            Cache::forget($key);

            if ($type === 'maint') {
                Cache::forget($this->activeMaintenanceKey($chatId));
                Cache::forget($this->awaitingDetailsKey($chatId));
            }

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
        Cache::forget($this->awaitingKey($chatId));
        Cache::forget($this->awaitingDetailsKey($chatId));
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
        Cache::forget($this->activeMaintenanceKey($chatId));
        Cache::forget($this->awaitingKey($chatId));
        Cache::forget($this->awaitingDetailsKey($chatId));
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

    private function handleIntentCallback(
        string $callbackId,
        string $chatId,
        int $messageId,
        string $intent,
        string $token,
    ): void {
        $key = 'telegram:intent:'.$token;
        $pending = Cache::get($key);

        if (! is_array($pending) || (string) ($pending['chat_id'] ?? '') !== $chatId) {
            if ($callbackId !== '') {
                $this->telegram->answerCallbackQuery($callbackId, 'Esta opción ya expiró. Envía el mensaje o la foto de nuevo.', true);
            }

            return;
        }

        Cache::forget($key);
        $this->clearKeyboard($chatId, $messageId);

        if ($callbackId !== '') {
            $this->telegram->answerCallbackQuery($callbackId);
        }

        $user = User::find($pending['user_id'] ?? null);

        if ($user === null) {
            return;
        }

        $input = is_array($pending['input'] ?? null) ? $pending['input'] : [];
        $type = (string) ($input['type'] ?? '');

        if ($type === 'greeting') {
            $this->sendIntentPrompt($chatId, $user, $intent === 'fuel' ? 'fuel' : 'maintenance');

            return;
        }

        if ($type === 'text') {
            $text = (string) ($input['text'] ?? '');

            if ($this->isGreeting($text) || mb_strlen(trim($text)) < 3) {
                $this->sendIntentPrompt($chatId, $user, $intent === 'fuel' ? 'fuel' : 'maintenance');

                return;
            }

            if ($intent === 'fuel') {
                $this->handleFuelText($user, $chatId, $text);
            } else {
                $this->handleMaintenanceText($user, $chatId, $text);
            }

            return;
        }

        if ($type === 'photo') {
            $fileId = (string) ($input['file_id'] ?? '');

            if ($fileId !== '') {
                $this->handleReceiptPhoto(
                    $user,
                    $chatId,
                    $fileId,
                    (string) ($input['mime'] ?? 'image/jpeg'),
                    isset($input['caption']) ? (string) $input['caption'] : null,
                    $intent === 'fuel' ? 'fuel' : 'maintenance',
                );
            }
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @param  array<string, mixed>  $extracted
     */
    private function isMeaningfulMaintenance(array $items, array $extracted, mixed $odometer): bool
    {
        if ($items !== []) {
            return true;
        }

        foreach (['labor_cost', 'parts_cost', 'services_cost', 'total_cost'] as $field) {
            $value = $extracted[$field] ?? null;

            if ($value !== null && bccomp(Money::normalize((string) $value), '0', 2) > 0) {
                return true;
            }
        }

        return trim((string) ($extracted['shop_name'] ?? '')) !== '';
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     */
    private function firstMissingCostIndex(array $items): ?int
    {
        foreach ($items as $index => $item) {
            if (! is_array($item)) {
                continue;
            }

            $unitCost = Money::normalize((string) ($item['unit_cost'] ?? 0));

            if (bccomp($unitCost, '0', 2) <= 0) {
                return (int) $index;
            }
        }

        return null;
    }

    private function parseBareAmount(string $text): ?string
    {
        $clean = trim(mb_strtolower($text));
        $clean = str_replace(['cop', '$', 'pesos', 'peso'], '', $clean);
        $clean = trim(preg_replace('/\s+/', ' ', $clean) ?? $clean);

        if ($clean === '') {
            return null;
        }

        if (preg_match('/^(\d+(?:[.,]\d+)?)\s*mil(?:es)?$/', $clean, $matches) === 1) {
            $number = str_replace(',', '.', $matches[1]);

            return Money::normalize(bcmul($number, '1000', 2));
        }

        if (preg_match('/^\d[\d.,]*$/', $clean) !== 1) {
            return null;
        }

        if (preg_match('/^\d{1,3}(\.\d{3})+$/', $clean) === 1) {
            $clean = str_replace('.', '', $clean);
        } elseif (preg_match('/^\d{1,3}(,\d{3})+$/', $clean) === 1) {
            $clean = str_replace(',', '', $clean);
        } elseif (preg_match('/^\d+,\d{1,2}$/', $clean) === 1) {
            $clean = str_replace(',', '.', $clean);
        }

        return is_numeric($clean) ? Money::normalize($clean) : null;
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  array<int, array<string, mixed>>  $items
     * @return array<string, mixed>
     */
    private function extractedFromPayloadContext(array $context, array $items): array
    {
        $parts = '0.00';
        $services = '0.00';
        $hasServiceLabor = false;

        foreach ($items as $index => $item) {
            if (! is_array($item)) {
                continue;
            }

            $quantity = is_numeric($item['quantity'] ?? null) ? (string) $item['quantity'] : '1';
            $unitCost = Money::normalize((string) ($item['unit_cost'] ?? 0));
            $quantity = bcadd($quantity, '0', 2);
            $lineTotal = Money::normalize(bcmul($quantity, $unitCost, 2));
            $kind = ($item['kind'] ?? 'part') === 'service' ? 'service' : 'part';
            $items[$index]['quantity'] = $quantity;
            $items[$index]['unit_cost'] = $unitCost;

            if ($kind === 'service') {
                $services = Money::add($services, $lineTotal);
                $name = $this->normalizeText((string) ($item['part_name'] ?? ''));

                if (str_contains($name, 'mano de obra') || str_contains($name, 'labor')) {
                    $hasServiceLabor = true;
                }
            } else {
                $parts = Money::add($parts, $lineTotal);
            }
        }

        $labor = Money::normalize((string) ($context['labor_cost'] ?? 0));

        if ($hasServiceLabor) {
            $labor = '0.00';
        }

        return [
            'document_type' => 'maintenance',
            'date' => $context['date'] ?? null,
            'odometer' => $context['odometer'] ?? null,
            'shop_name' => $context['shop_name'] ?? null,
            'category' => $context['category'] ?? 'other',
            'labor_cost' => $labor,
            'parts_cost' => $parts,
            'services_cost' => $services,
            'total_cost' => Money::add($labor, Money::add($parts, $services)),
            'notes' => $context['notes'] ?? null,
            'items' => $items,
        ];
    }

    private function normalizeText(string $text): string
    {
        return mb_strtolower(Str::ascii($text));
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

    private function activeMaintenanceKey(string $chatId): string
    {
        return 'telegram:maintenance:active:'.$chatId;
    }

    private function awaitingDetailsKey(string $chatId): string
    {
        return 'telegram:details:awaiting:'.$chatId;
    }
}
