<?php

namespace App\Services;

use App\Exceptions\AiNotConfiguredException;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

/**
 * Text-model helper for the Calendar and VeyraLife Auto onboarding guides.
 */
final class ModuleGuideAiService
{
    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function extractAuto(User $user, string $section, string $text, array $context = []): array
    {
        $allowed = ['vehicle', 'documents'];

        if (! in_array($section, $allowed, true)) {
            throw new \RuntimeException('Sección de guía Auto no válida.');
        }

        $system = $section === 'vehicle'
            ? 'Eres el asistente de configuración de VeyraLife Auto. Extrae datos del vehículo desde el texto del usuario. Devuelve SOLO JSON válido con esta forma: {"plate": string|null, "brand": string|null, "model": string|null, "year": integer|null, "odometer": number|null, "fuel_type": "gasoline"|"diesel"|"hybrid"|"gas"|"electric"|null, "tank_capacity": number|null, "city_pico_placa": string|null}. No inventes datos; usa null si faltan.'
            : 'Eres el asistente de configuración de VeyraLife Auto. Extrae fechas de vencimiento de documentos legales del vehículo desde el texto. Devuelve SOLO JSON válido con esta forma: {"soat_expiry": "YYYY-MM-DD"|null, "rtm_expiry": "YYYY-MM-DD"|null, "tax_expiry": "YYYY-MM-DD"|null, "insurance_expiry": "YYYY-MM-DD"|null, "extinguisher_expiry": "YYYY-MM-DD"|null, "notes": string|null}. Usa null si no se menciona; no inventes fechas.';

        $content = $this->complete($system, $text, $context);
        $decoded = $this->decodeJson($content);

        if ($decoded === null) {
            throw new \RuntimeException('La IA no devolvió un JSON válido para la guía de vehículo.');
        }

        return $section === 'vehicle'
            ? $this->normalizeVehicle($decoded, $user)
            : $this->normalizeDocuments($decoded);
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function extractCalendar(User $user, string $section, string $text, array $context = []): array
    {
        $allowed = ['pillars', 'week'];

        if (! in_array($section, $allowed, true)) {
            throw new \RuntimeException('Sección de guía de calendario no válida.');
        }

        $system = $section === 'pillars'
            ? 'Eres el asistente de configuración del Calendario de VeyraLife. Extrae pilares de vida y minutos semanales desde el texto. Devuelve SOLO JSON válido: {"pillars": [{"name": string, "weekly_target_minutes": integer, "icon": string, "color_hex": string}]}. Usa colores hex variados si no se mencionan. No inventes pilares que el usuario no mencione.'
            : 'Eres el asistente de configuración del Calendario de VeyraLife. Extrae bloques de la semana desde el texto. Devuelve SOLO JSON válido: {"blocks": [{"pillar": string, "title": string, "day_of_week": integer, "start_time": "HH:MM", "end_time": "HH:MM", "difficulty_level": integer 1-4, "is_frog": boolean}]}. day_of_week usa 0=domingo,1=lunes,...6=sábado. No inventes bloques que el usuario no pida.';

        $content = $this->complete($system, $text, $context);
        $decoded = $this->decodeJson($content);

        if ($decoded === null) {
            throw new \RuntimeException('La IA no devolvió un JSON válido para la guía de calendario.');
        }

        return $section === 'pillars'
            ? $this->normalizePillars($decoded)
            : $this->normalizeWeek($decoded);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function complete(string $system, string $text, array $context): string
    {
        $apiKey = trim((string) config('services.nvidia.key'));

        if ($apiKey === '') {
            throw new AiNotConfiguredException;
        }

        $baseUrl = rtrim((string) config('services.nvidia.base_url'), '/');
        $messages = [
            ['role' => 'system', 'content' => $system],
        ];

        if ($context !== []) {
            $messages[] = ['role' => 'system', 'content' => 'Contexto actual: '.json_encode($context, JSON_UNESCAPED_UNICODE)];
        }

        $messages[] = ['role' => 'user', 'content' => trim($text)];

        $response = Http::withToken($apiKey)
            ->acceptJson()
            ->timeout((int) config('services.nvidia.timeout', 60))
            ->post("{$baseUrl}/chat/completions", [
                'model' => (string) config('services.nvidia.model'),
                'temperature' => 0.1,
                'max_tokens' => 1800,
                'response_format' => ['type' => 'json_object'],
                'chat_template_kwargs' => [
                    'enable_thinking' => (bool) config('services.nvidia.enable_thinking', false),
                ],
                'messages' => $messages,
            ]);

        $response->throw();

        $content = data_get($response->json(), 'choices.0.message.content');

        if (is_array($content)) {
            return collect($content)
                ->map(fn (mixed $part): string => is_array($part) ? (string) ($part['text'] ?? '') : (string) $part)
                ->implode("\n");
        }

        return (string) $content;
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
    private function normalizeVehicle(array $raw, User $user): array
    {
        $settings = $user->settingsWithDefaults()['vehicle'] ?? [];
        $fuelTypes = $settings['fuel_types'] ?? ['gasoline', 'diesel', 'hybrid', 'gas', 'electric'];
        $fuel = is_string($raw['fuel_type'] ?? null) ? mb_strtolower(trim($raw['fuel_type'])) : null;

        if ($fuel !== null && ! in_array($fuel, $fuelTypes, true)) {
            $fuel = match ($fuel) {
                'gasolina', 'nafta', 'bencina' => 'gasoline',
                'diésel', 'diesel' => 'diesel',
                'híbrido', 'hibrido' => 'hybrid',
                'gnv', 'gas natural' => 'gas',
                'eléctrico', 'electrico' => 'electric',
                default => null,
            };
        }

        $year = isset($raw['year']) && is_numeric($raw['year']) ? (int) $raw['year'] : null;
        $odometer = $this->numeric($raw['odometer'] ?? null);
        $tank = $this->numeric($raw['tank_capacity'] ?? null);

        return [
            'plate' => $this->normalizePlate($raw['plate'] ?? null),
            'brand' => $this->cleanString($raw['brand'] ?? null, 80),
            'model' => $this->cleanString($raw['model'] ?? null, 80),
            'year' => $year !== null && $year >= 1995 && $year <= 2027 ? $year : null,
            'odometer' => $odometer !== null ? Money::normalize($odometer) : null,
            'fuel_type' => $fuel !== null && in_array($fuel, $fuelTypes, true) ? $fuel : null,
            'tank_capacity' => $tank !== null ? Money::normalize($tank) : null,
            'city_pico_placa' => $this->cleanString($raw['city_pico_placa'] ?? null, 80),
        ];
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    private function normalizeDocuments(array $raw): array
    {
        $dates = [];

        foreach (['soat_expiry', 'rtm_expiry', 'tax_expiry', 'insurance_expiry', 'extinguisher_expiry'] as $key) {
            $dates[$key] = $this->normalizeDate($raw[$key] ?? null);
        }

        $dates['notes'] = $this->cleanString($raw['notes'] ?? null, 500);

        return $dates;
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    private function normalizePillars(array $raw): array
    {
        $colors = ['#5E83BA', '#3FBF8F', '#D9822B', '#8B5CF6', '#E05A6A', '#0EA5E9'];
        $icons = ['🎯', '💪', '📚', '🧘', '💼', '❤️'];
        $pillars = [];
        $rows = is_array($raw['pillars'] ?? null) ? $raw['pillars'] : [];

        foreach (array_slice($rows, 0, 12) as $index => $row) {
            if (! is_array($row)) {
                continue;
            }

            $name = $this->cleanString($row['name'] ?? null, 120);

            if ($name === null) {
                continue;
            }

            $minutes = isset($row['weekly_target_minutes']) && is_numeric($row['weekly_target_minutes'])
                ? max(0, min(10080, (int) $row['weekly_target_minutes']))
                : 0;
            $color = is_string($row['color_hex'] ?? null) && preg_match('/^#[0-9A-Fa-f]{6}$/', $row['color_hex'])
                ? $row['color_hex']
                : $colors[$index % count($colors)];
            $icon = $this->cleanString($row['icon'] ?? null, 40) ?? $icons[$index % count($icons)];

            $pillars[] = [
                'name' => $name,
                'weekly_target_minutes' => $minutes,
                'icon' => $icon,
                'color_hex' => $color,
            ];
        }

        return ['pillars' => $pillars];
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    private function normalizeWeek(array $raw): array
    {
        $blocks = [];
        $rows = is_array($raw['blocks'] ?? null) ? $raw['blocks'] : [];

        foreach (array_slice($rows, 0, 60) as $row) {
            if (! is_array($row)) {
                continue;
            }

            $title = $this->cleanString($row['title'] ?? null, 150);

            if ($title === null) {
                continue;
            }

            $day = isset($row['day_of_week']) && is_numeric($row['day_of_week'])
                ? max(0, min(6, (int) $row['day_of_week']))
                : 1;
            $start = $this->normalizeTime($row['start_time'] ?? null, '08:00');
            $end = $this->normalizeTime($row['end_time'] ?? null, '09:00');

            if ($end <= $start) {
                $end = Carbon::createFromFormat('H:i', $start)->addHour()->format('H:i');
            }

            $difficulty = isset($row['difficulty_level']) && is_numeric($row['difficulty_level'])
                ? max(1, min(4, (int) $row['difficulty_level']))
                : 1;

            $blocks[] = [
                'pillar' => $this->cleanString($row['pillar'] ?? null, 120) ?? 'General',
                'title' => $title,
                'day_of_week' => $day,
                'start_time' => $start,
                'end_time' => $end,
                'difficulty_level' => $difficulty,
                'is_frog' => (bool) ($row['is_frog'] ?? false),
            ];
        }

        return ['blocks' => $blocks];
    }

    private function normalizePlate(mixed $value): ?string
    {
        if (! is_string($value) && ! is_numeric($value)) {
            return null;
        }

        $plate = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', (string) $value));

        return $plate !== '' ? mb_substr($plate, 0, 15) : null;
    }

    private function normalizeDate(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        $normalized = strtr(mb_strtolower(trim($value)), [
            'enero' => 'January',
            'febrero' => 'February',
            'marzo' => 'March',
            'abril' => 'April',
            'mayo' => 'May',
            'junio' => 'June',
            'julio' => 'July',
            'agosto' => 'August',
            'septiembre' => 'September',
            'setiembre' => 'September',
            'octubre' => 'October',
            'noviembre' => 'November',
            'diciembre' => 'December',
            ' de ' => ' ',
        ]);

        try {
            $date = Carbon::parse($normalized);
        } catch (\Throwable) {
            return null;
        }

        $year = (int) $date->format('Y');

        if ($year < 2000 || $year > (int) Carbon::today()->addYears(5)->format('Y')) {
            return null;
        }

        return $date->format('Y-m-d');
    }

    private function normalizeTime(mixed $value, string $fallback): string
    {
        if (! is_string($value) || ! preg_match('/^\d{1,2}:\d{2}/', trim($value))) {
            return $fallback;
        }

        $parts = explode(':', trim($value));
        $hour = max(0, min(23, (int) $parts[0]));
        $minute = max(0, min(59, (int) ($parts[1] ?? 0)));

        return sprintf('%02d:%02d', $hour, $minute);
    }

    private function numeric(mixed $value): ?string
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
                $clean = str_replace(['.', ','], ['', '.'], $clean);
            } else {
                $clean = str_replace(',', '', $clean);
            }
        } elseif (str_contains($clean, ',')) {
            $clean = str_replace(',', '.', $clean);
        } elseif (preg_match('/^\d{1,3}(\.\d{3})+$/', $clean) === 1) {
            $clean = str_replace('.', '', $clean);
        }

        return is_numeric($clean) ? $clean : null;
    }

    private function cleanString(mixed $value, int $max): ?string
    {
        if (! is_string($value) && ! is_numeric($value)) {
            return null;
        }

        $text = trim((string) $value);

        return $text === '' ? null : mb_substr($text, 0, $max);
    }
}
