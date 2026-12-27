<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\AiNotConfiguredException;
use App\Http\Controllers\Controller;
use App\Mail\VehicleHistoryMail;
use App\Models\PicoPlacaCity;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\PicoPlacaService;
use App\Services\TelegramBotService;
use App\Services\TelegramLinkService;
use App\Services\VehicleHistoryPdfService;
use App\Services\VehicleReceiptExtractorService;
use App\Support\SafeLogger;
use App\Support\VehiclePayload;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;

class VehicleIntegrationController extends Controller
{
    public function __construct(
        private readonly TelegramBotService $telegram,
        private readonly TelegramLinkService $links,
    ) {}

    public function telegramStatus(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'data' => [
                'configured' => $this->telegram->configured(),
                'linked' => $user->telegram_chat_id !== null && $user->telegram_chat_id !== '',
                'linked_at' => $user->telegram_linked_at?->toIso8601String(),
                'bot_username' => $this->telegram->username(),
                'webhook_path' => '/api/v1/telegram/webhook',
            ],
        ]);
    }

    public function telegramLink(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $this->telegram->configured()) {
            return response()->json([
                'message' => 'Telegram no está configurado en el servidor (falta TELEGRAM_BOT_TOKEN).',
            ], 503);
        }

        $link = $this->links->create($user);

        return response()->json([
            'data' => $link + [
                'configured' => true,
                'bot_username' => $this->telegram->username(),
            ],
        ]);
    }

    public function telegramUnlink(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->links->unlink($user);

        return response()->json([
            'data' => [
                'linked' => false,
                'linked_at' => null,
            ],
        ]);
    }

    public function scanReceipt(Request $request, VehicleReceiptExtractorService $extractor): JsonResponse
    {
        $user = $request->user();

        $data = $request->validate([
            'image' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
            'vehicle_id' => ['sometimes', 'nullable', 'integer'],
            'caption' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'kind' => ['sometimes', 'nullable', 'in:auto,fuel,maintenance'],
        ]);

        $vehicle = null;

        if (! empty($data['vehicle_id'])) {
            $vehicle = $user->vehicles()->findOrFail((int) $data['vehicle_id']);
        } else {
            $vehicle = $user->vehicles()->orderBy('id')->first();
        }

        $file = $request->file('image');
        $binary = (string) $file->get();
        $mime = (string) ($file->getMimeType() ?: $file->getClientMimeType() ?: 'image/jpeg');

        $hint = match ($data['kind'] ?? null) {
            'fuel' => 'fuel',
            'maintenance' => 'maintenance',
            default => null,
        };

        try {
            $extracted = $extractor->extractFromImage($user, $vehicle, $binary, $mime, $data['caption'] ?? null, $hint);
        } catch (AiNotConfiguredException $exception) {
            SafeLogger::error('Vehicle receipt AI is not configured', ['error' => $exception->getMessage()]);

            return response()->json([
                'message' => 'El lector con IA no está disponible en este momento. Intenta más tarde o registra los datos manualmente.',
            ], 503);
        } catch (ConnectionException $exception) {
            SafeLogger::error('Vehicle receipt AI request timed out', ['error' => $exception->getMessage()]);

            return response()->json([
                'message' => 'El lector con IA tardó demasiado en responder. Intenta de nuevo en unos minutos.',
            ], 504);
        } catch (RequestException $exception) {
            SafeLogger::error('Vehicle receipt AI request failed', [
                'status' => $exception->response->status(),
                'body' => substr($exception->response->body(), 0, 500),
            ]);

            return response()->json([
                'message' => 'No pude leer la factura en este momento. Intenta de nuevo en unos minutos o registra los datos manualmente.',
            ], 502);
        } catch (\RuntimeException $exception) {
            SafeLogger::error('Vehicle receipt extraction failed', ['error' => $exception->getMessage()]);

            return response()->json([
                'message' => 'No pude leer la factura. Intenta con una foto más nítida y bien iluminada, o registra los datos manualmente.',
            ], 502);
        } catch (\Throwable $exception) {
            SafeLogger::error('Unexpected vehicle receipt extraction error', [
                'exception' => $exception::class,
                'error' => $exception->getMessage(),
            ]);

            return response()->json([
                'message' => 'No pude procesar la factura en este momento. Intenta de nuevo o registra los datos manualmente.',
            ], 500);
        }

        $matched = $this->matchVehicleByPlate($user, isset($extracted['plate']) ? (string) $extracted['plate'] : null)
            ?? $vehicle;

        return response()->json([
            'data' => $extracted + [
                'matched_vehicle_id' => $matched?->id,
                'volume_unit' => $matched?->volume_unit ?? 'gal',
            ],
        ]);
    }

    public function picoPlacaCities(): JsonResponse
    {
        $cities = PicoPlacaCity::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get()
            ->map(fn (PicoPlacaCity $city): array => [
                'id' => $city->id,
                'name' => $city->name,
                'slug' => $city->slug,
                'department' => $city->department,
                'timezone' => $city->timezone,
                'digits_by_weekday' => $city->digits_by_weekday,
                'active_hours' => $city->active_hours,
                'source_url' => $city->source_url,
                'verified_at' => $city->verified_at?->toIso8601String(),
                'notes' => $city->notes,
            ])
            ->all();

        return response()->json(['data' => $cities]);
    }

    public function picoPlacaStatus(Request $request, int $vehicleId, PicoPlacaService $picoPlaca): JsonResponse
    {
        $vehicle = $request->user()->vehicles()->findOrFail($vehicleId);
        $data = $request->validate([
            'date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
        ]);

        return response()->json([
            'data' => $picoPlaca->status($vehicle, $data['date'] ?? null),
        ]);
    }

    public function emailHistoryPdf(
        Request $request,
        int $vehicleId,
        VehicleHistoryPdfService $historyPdf,
    ): JsonResponse {
        $user = $request->user();
        $vehicle = $user->vehicles()->findOrFail($vehicleId);

        $data = $request->validate([
            'email' => ['sometimes', 'nullable', 'email', 'max:255'],
        ]);

        $recipient = trim((string) ($data['email'] ?? '')) ?: (string) $user->email;

        if ($recipient === '') {
            return response()->json([
                'message' => 'Tu cuenta no tiene un correo configurado.',
            ], 422);
        }

        $pdf = $historyPdf->generate($vehicle);
        $filename = 'hoja-de-vida-'.preg_replace('/[^A-Za-z0-9_-]/', '', $vehicle->plate).'.pdf';

        try {
            Mail::to($recipient)->send(new VehicleHistoryMail($vehicle->loadMissing('user'), $pdf, $filename));
        } catch (\Throwable $exception) {
            SafeLogger::error('Vehicle history email failed', [
                'exception' => $exception::class,
                'error' => $exception->getMessage(),
            ]);

            return response()->json([
                'message' => 'No pude enviar el correo en este momento. Intenta de nuevo más tarde.',
            ], 502);
        }

        return response()->json([
            'data' => [
                'sent_to' => $recipient,
                'filename' => $filename,
                'vehicle' => VehiclePayload::vehicle($vehicle),
            ],
        ]);
    }

    private function matchVehicleByPlate(User $user, ?string $plate): ?Vehicle
    {
        if ($plate === null || trim($plate) === '') {
            return null;
        }

        $normalized = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $plate));

        return $user->vehicles()->get()->first(
            fn (Vehicle $vehicle): bool => strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $vehicle->plate)) === $normalized,
        );
    }
}
