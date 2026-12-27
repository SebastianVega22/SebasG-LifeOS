<?php

namespace App\Services;

use App\Exceptions\AiNotConfiguredException;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

/**
 * Extracts fuel-log fields from natural language or a receipt photo using
 * NVIDIA NIM (text model for chat, multimodal model for OCR).
 */
final class VehicleReceiptExtractorService
{
    /**
     * @return array<string, mixed>
     */
    public function extractFromText(User $user, ?Vehicle $vehicle, string $text): array
    {
        $messages = [
            ['role' => 'system', 'content' => $this->systemPrompt($user, $vehicle)],
            ['role' => 'user', 'content' => trim($text)],
        ];

        return $this->normalize($this->complete($messages, false), $vehicle);
    }

    /**
     * @return array<string, mixed>
     */
    public function extractFromImage(
        User $user,
        ?Vehicle $vehicle,
        string $binary,
        string $mime,
        ?string $caption = null,
    ): array {
        $prompt = 'Extrae los datos de esta factura o recibo de combustible. Responde SOLO con el JSON.';

        if ($caption !== null && trim($caption) !== '') {
            $prompt .= ' Contexto del usuario: '.trim($caption);
        }

        $messages = [
            ['role' => 'system', 'content' => $this->systemPrompt($user, $vehicle)],
            [
                'role' => 'user',
                'content' => [
                    ['type' => 'text', 'text' => $prompt],
                    [
                        'type' => 'image_url',
                        'image_url' => [
                            'url' => 'data:'.$mime.';base64,'.base64_encode($binary),
                        ],
                    ],
                ],
            ],
        ];

        return $this->normalize($this->complete($messages, true), $vehicle);
    }

    private function systemPrompt(User $user, ?Vehicle $vehicle): string
    {
        $settings = $user->settingsWithDefaults();
        $grades = implode(', ', $settings['vehicle']['fuel_grades'] ?? ['corriente', 'extra', 'diesel']);
        $today = Carbon::today()->format('Y-m-d');
        $context = "Fecha de hoy: {$today}. Moneda: ".($settings['currency'] ?? 'COP').'.';

        if ($vehicle !== null) {
            $unit = ($vehicle->volume_unit ?? 'gal') === 'l' ? 'litros' : 'galones';
            $context .= " Vehículo: {$vehicle->brand} {$vehicle->model} placa {$vehicle->plate}, odómetro actual ".Money::normalize($vehicle->current_odometer)." km, volumen en {$unit}.";
        }

        return <<<PROMPT
Eres el lector de tanqueadas de VeyraLife Auto. {$context}
Extrae los datos de una tanqueada desde un texto en lenguaje natural o una foto de factura.
Devuelve SOLO un objeto JSON válido, sin texto adicional ni bloques de código, con esta forma:
{
  "plate": "placa si aparece o null",
  "date": "YYYY-MM-DD o null",
  "odometer": "kilometraje actual en km como número sin separadores de miles o null",
  "volume": "volumen cargado como número sin separadores de miles o null",
  "unit_price": "precio por galón/litro como número o null",
  "total_cost": "costo total como número sin separadores de miles o null",
  "is_full_tank": true,
  "station": "nombre de la estación si aparece o null",
  "fuel_grade": "una de: {$grades}; o null"
}
Nunca inventes valores que no aparezcan en el texto o la imagen. Usa null cuando falte el dato.
Si el texto no habla de una tanqueada/combustible, devuelve todos los campos numéricos en null.
PROMPT;
    }

    /**
     * @param  array<int, array<string, mixed>>  $messages
     * @return array<string, mixed>
     */
    private function complete(array $messages, bool $vision): array
    {
        $apiKey = trim((string) config('services.nvidia.key'));

        if ($apiKey === '') {
            throw new AiNotConfiguredException;
        }

        $baseUrl = rtrim((string) config('services.nvidia.base_url'), '/');
        $model = $vision
            ? (string) config('services.nvidia.vision_model')
            : (string) config('services.nvidia.model');

        $payload = [
            'model' => $model,
            'temperature' => 0.1,
            'max_tokens' => 1200,
            'messages' => $messages,
        ];

        if (! $vision) {
            $payload['response_format'] = ['type' => 'json_object'];
            $payload['chat_template_kwargs'] = [
                'enable_thinking' => (bool) config('services.nvidia.enable_thinking', false),
            ];
        }

        $response = Http::withToken($apiKey)
            ->acceptJson()
            ->timeout((int) config('services.nvidia.timeout', 60))
            ->post("{$baseUrl}/chat/completions", $payload);

        $response->throw();

        $content = data_get($response->json(), 'choices.0.message.content');

        if (is_array($content)) {
            $content = collect($content)
                ->map(fn (mixed $part): string => is_array($part) ? (string) ($part['text'] ?? '') : (string) $part)
                ->implode("\n");
        }

        $decoded = $this->decodeJson((string) $content);

        if (! is_array($decoded)) {
            throw new \RuntimeException('La IA no devolvió un JSON válido para la tanqueada.');
        }

        return $decoded;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decodeJson(string $content): ?array
    {
        $trimmed = trim($content);
        $trimmed = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', $trimmed) ?? $trimmed;
        $decoded = json_decode($trimmed, true);

        if (is_array($decoded)) {
            return $decoded;
        }

        $start = strpos($trimmed, '{');
        $end = strrpos($trimmed, '}');

        if ($start !== false && $end !== false && $end > $start) {
            $decoded = json_decode(substr($trimmed, $start, $end - $start + 1), true);

            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    private function normalize(array $raw, ?Vehicle $vehicle): array
    {
        $plate = $this->stringOrNull($raw['plate'] ?? null, 12);
        $plate = $plate !== null ? strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $plate) ?? '') : null;
        $plate = $plate !== null && $plate !== '' ? $plate : null;

        $odometer = $this->number($raw['odometer'] ?? null);
        $volume = $this->number($raw['volume'] ?? null);
        $unitPrice = $this->number($raw['unit_price'] ?? null);
        $totalCost = $this->number($raw['total_cost'] ?? null);

        $data = [
            'plate' => $plate,
            'date' => $this->date($raw['date'] ?? null),
            'odometer' => $odometer !== null ? Money::normalize($odometer) : null,
            'volume' => $volume !== null ? bcadd($volume, '0', 3) : null,
            'unit_price' => $unitPrice !== null ? Money::normalize($unitPrice) : null,
            'total_cost' => $totalCost !== null ? Money::normalize($totalCost) : null,
            'is_full_tank' => $this->boolean($raw['is_full_tank'] ?? true),
            'station' => $this->stringOrNull($raw['station'] ?? null, 120),
            'fuel_grade' => $this->stringOrNull($raw['fuel_grade'] ?? null, 30),
        ];

        if ($vehicle !== null) {
            $unitPrice = $unitPrice ?? null;
        }

        $data['fuel_grade'] = $this->matchGrade($data['fuel_grade'], $vehicle);

        return $data;
    }

    private function matchGrade(?string $grade, ?Vehicle $vehicle): ?string
    {
        if ($grade === null) {
            return null;
        }

        $grades = $vehicle?->user?->settingsWithDefaults()['vehicle']['fuel_grades']
            ?? ['corriente', 'extra', 'diesel'];

        foreach ($grades as $allowed) {
            if (mb_strtolower((string) $allowed) === mb_strtolower($grade)) {
                return (string) $allowed;
            }
        }

        return null;
    }

    private function date(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            $date = Carbon::parse(trim($value));
        } catch (\Throwable) {
            return null;
        }

        $year = (int) $date->format('Y');

        if ($year < 2000 || $year > (int) Carbon::today()->addYear()->format('Y')) {
            return null;
        }

        return $date->format('Y-m-d');
    }

    private function number(mixed $value): ?string
    {
        if (is_int($value) || is_float($value)) {
            return is_finite((float) $value) ? (string) $value : null;
        }

        if (! is_string($value)) {
            return null;
        }

        $clean = preg_replace('/[^\d,.\-]/', '', trim($value)) ?? '';

        if ($clean === '' || ! preg_match('/^-?\d+(?:[.,]\d+)?$/', $clean)) {
            return null;
        }

        if (str_contains($clean, ',') && str_contains($clean, '.')) {
            if (strrpos($clean, ',') > strrpos($clean, '.')) {
                $clean = str_replace('.', '', $clean);
                $clean = str_replace(',', '.', $clean);
            } else {
                $clean = str_replace(',', '', $clean);
            }
        } elseif (str_contains($clean, ',')) {
            $clean = preg_match('/^\d{1,3}(,\d{3})+$/', $clean) === 1
                ? str_replace(',', '', $clean)
                : str_replace(',', '.', $clean);
        } elseif (preg_match('/^\d{1,3}(\.\d{3})+$/', $clean) === 1) {
            // Spanish/Latin thousands separators: 24.300 means 24300.
            $clean = str_replace('.', '', $clean);
        }

        return is_numeric($clean) ? $clean : null;
    }

    private function boolean(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return $value != 0;
        }

        if (is_string($value)) {
            return in_array(mb_strtolower(trim($value)), ['1', 'true', 'yes', 'si', 'sí', 's', 'lleno', 'full'], true);
        }

        return true;
    }

    private function stringOrNull(mixed $value, int $max): ?string
    {
        if (! is_string($value) && ! is_numeric($value)) {
            return null;
        }

        $text = trim((string) $value);

        if ($text === '') {
            return null;
        }

        return mb_substr($text, 0, $max);
    }
}
