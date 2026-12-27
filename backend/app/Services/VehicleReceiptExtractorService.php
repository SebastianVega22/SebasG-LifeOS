<?php

namespace App\Services;

use App\Exceptions\AiNotConfiguredException;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\Money;
use App\Support\SafeLogger;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

/**
 * Extracts fuel-log or maintenance-invoice fields from text or a receipt
 * image using NVIDIA NIM, with a local Tesseract OCR + text-model fallback.
 */
final class VehicleReceiptExtractorService
{
    public function __construct(
        private readonly TesseractOcrService $tesseract,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function extractFromText(User $user, ?Vehicle $vehicle, string $text): array
    {
        $this->ensureConfigured();

        $messages = [
            ['role' => 'system', 'content' => $this->systemPrompt($user, $vehicle)],
            ['role' => 'user', 'content' => trim($text)],
        ];

        $content = $this->completeText($messages);
        $decoded = $this->decodeJson($content);

        if ($decoded === null) {
            throw new \RuntimeException('La IA no devolvió un JSON válido para la tanqueada.');
        }

        $normalized = $this->normalizeReceipt($decoded, $user, $vehicle);

        return $this->fuelFields($normalized);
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
        ?string $hint = null,
    ): array {
        $this->ensureConfigured();

        $prompt = 'Analiza esta factura o recibo de vehículo. Responde SOLO con el JSON solicitado.';

        if ($caption !== null && trim($caption) !== '') {
            $prompt .= ' Contexto del usuario: '.trim($caption);
        }

        if ($hint !== null && in_array($hint, ['fuel', 'maintenance'], true)) {
            $prompt .= ' Tipo sugerido: '.$hint.'.';
        }

        $driver = (string) config('services.nvidia.ocr_driver', 'auto');
        $visionError = null;
        $unknownResult = null;

        if ($driver !== 'tesseract') {
            $messages = [
                ['role' => 'system', 'content' => $this->systemPrompt($user, $vehicle)],
                [
                    'role' => 'user',
                    'content' => [
                        ['type' => 'text', 'text' => $prompt],
                        [
                            'type' => 'image_url',
                            'image_url' => ['url' => 'data:'.$mime.';base64,'.base64_encode($binary)],
                        ],
                    ],
                ],
            ];

            $models = $this->visionModels();

            foreach ($models as $model) {
                try {
                    $content = $this->completeVision($messages, $model);
                    $decoded = $this->decodeJson($content);

                    if ($decoded === null) {
                        throw new \RuntimeException('La IA no devolvió un JSON válido para la factura.');
                    }

                    $normalized = $this->normalizeReceipt($decoded, $user, $vehicle, $hint);

                    if (($normalized['document_type'] ?? 'unknown') !== 'unknown') {
                        return $normalized;
                    }

                    // Let OCR fallback try to classify it; otherwise return the unknown result
                    // so Telegram can ask the user whether it is maintenance or fuel.
                    $unknownResult = $normalized;
                    break;
                } catch (\Throwable $exception) {
                    $visionError = $exception;
                    SafeLogger::warning('NVIDIA vision receipt extraction failed', [
                        'model' => $model,
                        'status' => $exception instanceof RequestException ? $exception->response->status() : null,
                        'error' => $exception->getMessage(),
                        'body' => $exception instanceof RequestException
                            ? substr($exception->response->body(), 0, 500)
                            : null,
                    ]);
                }
            }
        }

        $ocrError = null;

        if ($driver !== 'nvidia') {
            try {
                $ocrText = $this->tesseract->extract($binary, $mime);
                $ocrMessages = [
                    ['role' => 'system', 'content' => $this->systemPrompt($user, $vehicle)],
                    [
                        'role' => 'user',
                        'content' => "Texto extraído por OCR de la factura:\n\n".$ocrText
                            .($caption !== null && trim($caption) !== '' ? "\n\nContexto del usuario: ".trim($caption) : ''),
                    ],
                ];

                $content = $this->completeText($ocrMessages);
                $decoded = $this->decodeJson($content);

                if ($decoded === null) {
                    throw new \RuntimeException('La IA no devolvió un JSON válido para la factura OCR.');
                }

                return $this->normalizeReceipt($decoded, $user, $vehicle, $hint);
            } catch (\Throwable $exception) {
                $ocrError = $exception;
                SafeLogger::warning('Tesseract receipt OCR fallback failed', [
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        if ($unknownResult !== null) {
            return $unknownResult;
        }

        SafeLogger::error('Vehicle receipt extraction failed', [
            'vision_error' => $visionError?->getMessage(),
            'ocr_error' => $ocrError?->getMessage(),
        ]);

        throw new \RuntimeException(
            'No pude leer la factura. El servicio de visión no está disponible y el OCR local falló. Intenta con una foto más nítida o escribe los datos manualmente.',
        );
    }

    /**
     * Update a pending maintenance extraction from a user's follow-up text
     * (e.g. "El balanceo y alineación también se le hizo").
     *
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function extractMaintenanceFromText(User $user, ?Vehicle $vehicle, string $text, array $context = []): array
    {
        $this->ensureConfigured();

        $existing = [
            'date' => $context['date'] ?? null,
            'odometer' => $context['odometer'] ?? null,
            'shop_name' => $context['shop_name'] ?? null,
            'maintenance_category' => $context['category'] ?? null,
            'labor_cost' => $context['labor_cost'] ?? null,
            'parts_cost' => $context['parts_cost'] ?? null,
            'services_cost' => $context['services_cost'] ?? null,
            'total_cost' => $context['total_cost'] ?? null,
            'notes' => $context['notes'] ?? null,
            'items' => $context['items'] ?? [],
        ];

        $system = 'Eres el asistente de mantenimiento de VeyraLife Auto. Recibes un mantenimiento pendiente en JSON y una corrección o agregado del usuario. Devuelve SOLO JSON válido con la misma forma: {"document_type":"maintenance","date":"YYYY-MM-DD"|null,"odometer":number|null,"shop_name":string|null,"maintenance_category":string|null,"labor_cost":number|null,"parts_cost":number|null,"services_cost":number|null,"total_cost":number|null,"notes":string|null,"items":[{"kind":"part"|"service","part_name":string,"brand":string|null,"part_number":string|null,"quantity":number,"unit_cost":number}]}. Conserva todos los ítems existentes y agrega los nuevos servicios o repuestos mencionados por el usuario; si el usuario dice que un servicio ya se hizo, agrégalo con kind "service". Recalcula parts_cost, services_cost y total_cost sumando todos los ítems. No borres ítems existentes salvo que el usuario pida eliminarlos. No inventes precios si no se mencionan.';

        $content = $this->completeText([
            ['role' => 'system', 'content' => $system],
            [
                'role' => 'user',
                'content' => "Mantenimiento pendiente actual:\n".json_encode($existing, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                    ."\n\nCorrección/agregado del usuario:\n".trim($text),
            ],
        ]);

        $decoded = $this->decodeJson($content);

        if ($decoded === null) {
            throw new \RuntimeException('La IA no devolvió un JSON válido para actualizar el mantenimiento.');
        }

        if ($context !== []) {
            $decoded = array_merge([
                'document_type' => 'maintenance',
                'date' => $context['date'] ?? null,
                'odometer' => $context['odometer'] ?? null,
                'shop_name' => $context['shop_name'] ?? null,
                'maintenance_category' => $context['category'] ?? null,
                'labor_cost' => $context['labor_cost'] ?? null,
                'parts_cost' => $context['parts_cost'] ?? null,
                'services_cost' => $context['services_cost'] ?? null,
                'notes' => $context['notes'] ?? null,
                'items' => is_array($context['items'] ?? null) ? $context['items'] : [],
            ], array_filter(
                $decoded,
                static fn (mixed $value): bool => $value !== null && $value !== '' && $value !== [],
            ));

            if (! is_array($decoded['items'] ?? null) || $decoded['items'] === []) {
                $decoded['items'] = is_array($context['items'] ?? null) ? $context['items'] : [];
            }

            $decoded['document_type'] = 'maintenance';
        }

        $normalized = $this->normalizeReceipt($decoded, $user, $vehicle, 'maintenance');

        return $normalized;
    }

    private function ensureConfigured(): void
    {
        if (trim((string) config('services.nvidia.key')) === '') {
            throw new AiNotConfiguredException;
        }
    }

    /**
     * @return array<int, string>
     */
    private function visionModels(): array
    {
        $models = array_merge(
            [(string) config('services.nvidia.vision_model')],
            (array) config('services.nvidia.vision_fallback_models', []),
        );

        return array_values(array_unique(array_filter(array_map(
            static fn ($model): string => trim((string) $model),
            $models,
        ))));
    }

    private function systemPrompt(User $user, ?Vehicle $vehicle): string
    {
        $settings = $user->settingsWithDefaults();
        $grades = implode(', ', $settings['vehicle']['fuel_grades'] ?? ['corriente', 'extra', 'diesel']);
        $categories = implode(', ', $settings['vehicle']['maintenance_categories'] ?? ['oil_filters', 'brakes', 'suspension', 'timing_belt', 'tires', 'electrical', 'bodywork', 'other']);
        $currency = (string) ($settings['currency'] ?? 'COP');
        $today = Carbon::today()->format('Y-m-d');
        $context = "Fecha de hoy: {$today}. Moneda: {$currency}.";

        if ($vehicle !== null) {
            $unit = ($vehicle->volume_unit ?? 'gal') === 'l' ? 'litros' : 'galones';
            $context .= " Vehículo: {$vehicle->brand} {$vehicle->model} placa {$vehicle->plate}, odómetro actual ".Money::normalize($vehicle->current_odometer)." km, volumen en {$unit}.";
        }

        return <<<PROMPT
Eres el lector de facturas y recibos de VeyraLife Auto. {$context}
Clasifica el documento como "fuel" (tanqueada/combustible), "maintenance" (orden de trabajo, taller, repuestos o mantenimiento) o "unknown".
Devuelve SOLO un objeto JSON válido, sin texto adicional ni bloques de código, con esta forma exacta:
{
  "document_type": "fuel" | "maintenance" | "unknown",
  "plate": "placa si aparece o null",
  "date": "YYYY-MM-DD o null",
  "odometer": "kilometraje actual en km como número sin separadores de miles o null",
  "station": "nombre de la estación de combustible si aparece o null",
  "fuel_grade": "una de: {$grades}; o null",
  "is_full_tank": true | false | null,
  "volume": "volumen de combustible cargado como número sin separadores de miles o null",
  "unit_price": "precio por galón/litro como número o null",
  "total_cost": "valor total del documento como número sin separadores de miles o null",
  "shop_name": "nombre del taller o estación si aparece o null",
  "maintenance_category": "una de: {$categories}; o null",
  "labor_cost": "mano de obra NO detallada como ítem, o 0/null si todas las líneas de servicios están en items",
  "parts_cost": "subtotal de repuestos si aparece o null",
  "services_cost": "subtotal de servicios si aparece o null",
  "notes": "observaciones breves o null",
  "items": [
    { "kind": "part" | "service", "part_name": "nombre del repuesto o servicio", "brand": "marca o null", "part_number": "referencia o null", "quantity": "cantidad como número", "unit_cost": "valor unitario como número o null" }
  ]
}
Reglas:
- Si el documento es una factura de combustible, usa document_type "fuel" y llena volume, unit_price, station, fuel_grade e is_full_tank cuando aparezcan.
- Si es una orden de trabajo o factura de taller (pastillas, aceite, filtros, alineación, balanceo, etc.), usa document_type "maintenance".
- En documentos de mantenimiento, extrae TODAS las filas de las secciones PRODUCTOS y SERVICIOS. Cada fila va en items con kind "part" para productos/repuestos y kind "service" para servicios (por ejemplo: balanceo, alineación, mano de obra, revisión, cambio de pastillas y discos).
- Nunca omitas servicios como BALANCEO, ALINEACIÓN o MANO DE OBRA: cada uno debe ser un ítem con su cantidad y precio unitario.
- Usa labor_cost solo para cargos de mano de obra que no aparezcan como fila en items. Si la mano de obra está detallada en items como kind "service", deja labor_cost en 0 o null.
- parts_cost debe ser la suma de ítems kind "part" y services_cost la suma de ítems kind "service"; total_cost debe ser la suma total del documento.
- Nunca inventes valores que no aparezcan en el texto o la imagen. Usa null cuando falte el dato y [] cuando no haya ítems.
- Si el texto no describe una factura de vehículo, devuelve document_type "unknown" y el resto en null.
PROMPT;
    }

    /**
     * @param  array<int, array<string, mixed>>  $messages
     */
    private function completeText(array $messages): string
    {
        $apiKey = trim((string) config('services.nvidia.key'));
        $baseUrl = rtrim((string) config('services.nvidia.base_url'), '/');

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

        return $this->contentString($response->json());
    }

    /**
     * @param  array<int, array<string, mixed>>  $messages
     */
    private function completeVision(array $messages, string $model): string
    {
        $apiKey = trim((string) config('services.nvidia.key'));
        $baseUrl = rtrim((string) config('services.nvidia.base_url'), '/');

        $response = Http::withToken($apiKey)
            ->acceptJson()
            ->timeout((int) config('services.nvidia.vision_timeout', 25))
            ->post("{$baseUrl}/chat/completions", [
                'model' => $model,
                'temperature' => 0.1,
                'max_tokens' => 1800,
                'messages' => $messages,
            ]);

        $response->throw();

        return $this->contentString($response->json());
    }

    /**
     * @param  array<string, mixed>|null  $body
     */
    private function contentString(?array $body): string
    {
        $content = data_get($body, 'choices.0.message.content');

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
    private function normalizeReceipt(array $raw, User $user, ?Vehicle $vehicle, ?string $hint = null): array
    {
        $type = is_string($raw['document_type'] ?? null) ? mb_strtolower($raw['document_type']) : '';

        if (! in_array($type, ['fuel', 'maintenance', 'unknown'], true)) {
            $type = $this->inferDocumentType($raw);
        }

        if ($type === 'unknown' && in_array($hint, ['fuel', 'maintenance'], true)) {
            $type = $hint;
        }

        $plate = $this->normalizePlate($raw['plate'] ?? null);
        $date = $this->date($raw['date'] ?? null);
        $odometer = $this->number($raw['odometer'] ?? null);

        if ($odometer !== null && bccomp((string) $odometer, '0', 2) <= 0) {
            $odometer = null;
        }

        $fuel = [
            'plate' => $plate,
            'date' => $date,
            'odometer' => $odometer !== null ? Money::normalize($odometer) : null,
            'volume' => ($volume = $this->number($raw['volume'] ?? null)) !== null ? bcadd($volume, '0', 3) : null,
            'unit_price' => ($unitPrice = $this->number($raw['unit_price'] ?? null)) !== null ? Money::normalize($unitPrice) : null,
            'total_cost' => ($totalCost = $this->number($raw['total_cost'] ?? null)) !== null ? Money::normalize($totalCost) : null,
            'is_full_tank' => $this->boolean($raw['is_full_tank'] ?? true),
            'station' => $this->stringOrNull($raw['station'] ?? null, 120) ?? $this->stringOrNull($raw['shop_name'] ?? null, 120),
            'fuel_grade' => $this->matchGrade($this->stringOrNull($raw['fuel_grade'] ?? null, 30), $user),
        ];

        $maintenance = $this->normalizeMaintenance($raw, $user, $plate, $date, $odometer);

        return [
            'document_type' => $type,
            'plate' => $plate,
            'date' => $date,
            'odometer' => $odometer !== null ? Money::normalize($odometer) : null,
            'volume' => $fuel['volume'],
            'unit_price' => $fuel['unit_price'],
            'total_cost' => $type === 'maintenance'
                ? $maintenance['total_cost']
                : $fuel['total_cost'],
            'is_full_tank' => $fuel['is_full_tank'],
            'station' => $fuel['station'],
            'fuel_grade' => $fuel['fuel_grade'],
            'shop_name' => $maintenance['shop_name'],
            'category' => $maintenance['category'],
            'labor_cost' => $maintenance['labor_cost'],
            'parts_cost' => $maintenance['parts_cost'],
            'services_cost' => $maintenance['services_cost'],
            'notes' => $maintenance['notes'],
            'items' => $maintenance['items'],
        ];
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    private function normalizeMaintenance(array $raw, User $user, ?string $plate, ?string $date, ?string $odometer): array
    {
        $settings = $user->settingsWithDefaults()['vehicle'] ?? [];
        $allowedCategories = $settings['maintenance_categories'] ?? ['oil_filters', 'brakes', 'suspension', 'timing_belt', 'tires', 'electrical', 'bodywork', 'other'];
        $category = $this->matchMaintenanceCategory(
            $this->stringOrNull($raw['maintenance_category'] ?? $raw['category'] ?? null, 50),
            $allowedCategories,
            $this->stringOrNull($raw['notes'] ?? null, 500),
        );

        $items = [];
        $rows = [];

        foreach (is_array($raw['items'] ?? null) ? $raw['items'] : [] as $row) {
            if (is_array($row)) {
                $rows[] = ['row' => $row, 'forced_kind' => null];
            }
        }

        foreach (is_array($raw['products'] ?? null) ? $raw['products'] : [] as $row) {
            if (is_array($row)) {
                $rows[] = ['row' => $row, 'forced_kind' => 'part'];
            }
        }

        foreach (is_array($raw['services'] ?? null) ? $raw['services'] : [] as $row) {
            if (is_array($row)) {
                $rows[] = ['row' => $row, 'forced_kind' => 'service'];
            }
        }

        foreach (array_slice($rows, 0, 60) as $entry) {
            $row = $entry['row'];
            $name = $this->stringOrNull(
                $row['part_name'] ?? $row['name'] ?? $row['service_name'] ?? $row['description'] ?? null,
                150,
            );

            if ($name === null) {
                continue;
            }

            $rawKind = is_string($row['kind'] ?? null) ? mb_strtolower(trim($row['kind'])) : '';
            $kind = $entry['forced_kind'];

            if ($kind === null) {
                $kind = in_array($rawKind, ['service', 'servicio', 'labor', 'labour', 'mano_obra'], true)
                    ? 'service'
                    : 'part';

                if ($rawKind === '' && $this->looksLikeService($name)) {
                    $kind = 'service';
                }
            }
            $quantity = $this->number($row['quantity'] ?? 1) ?? '1';
            $unitCost = $this->number($row['unit_cost'] ?? null) ?? '0';

            $items[] = [
                'kind' => $kind,
                'part_name' => $name,
                'brand' => $this->stringOrNull($row['brand'] ?? null, 80),
                'part_number' => $this->stringOrNull($row['part_number'] ?? $row['reference'] ?? null, 80),
                'quantity' => bcadd($quantity, '0', 2),
                'unit_cost' => Money::normalize($unitCost),
            ];
        }

        $partsTotal = '0.00';
        $servicesTotal = '0.00';
        $hasServiceLaborItem = false;

        foreach ($items as $item) {
            $lineTotal = Money::normalize(bcmul($item['quantity'], $item['unit_cost'], 2));

            if ($item['kind'] === 'service') {
                $servicesTotal = Money::add($servicesTotal, $lineTotal);
                $lower = mb_strtolower($item['part_name']);

                if (str_contains($lower, 'mano de obra') || str_contains($lower, 'labor')) {
                    $hasServiceLaborItem = true;
                }
            } else {
                $partsTotal = Money::add($partsTotal, $lineTotal);
            }
        }

        $laborRaw = $this->number($raw['labor_cost'] ?? null);
        $partsRaw = $this->number($raw['parts_cost'] ?? null);
        $servicesRaw = $this->number($raw['services_cost'] ?? null);
        $totalRaw = $this->number($raw['total_cost'] ?? null);

        $labor = '0.00';

        if ($laborRaw !== null) {
            $labor = Money::normalize($laborRaw);
        }

        if ($items !== [] && $hasServiceLaborItem) {
            // The labor line is already itemized as a service; avoid double counting.
            $labor = '0.00';
        }

        if ($items === []) {
            $servicesTotal = $servicesRaw !== null ? Money::normalize($servicesRaw) : '0.00';
        } elseif ($servicesTotal === '0.00' && $servicesRaw !== null) {
            $servicesTotal = Money::normalize($servicesRaw);
        }

        $parts = $partsTotal !== '0.00'
            ? $partsTotal
            : ($partsRaw !== null ? Money::normalize($partsRaw) : '0.00');

        if ($labor === '0.00' && $parts === '0.00' && $servicesTotal === '0.00' && $totalRaw !== null) {
            $parts = Money::normalize($totalRaw);
        }

        $total = Money::add($labor, Money::add($parts, $servicesTotal));

        if ($total === '0.00' && $totalRaw !== null) {
            $total = Money::normalize($totalRaw);
        }

        return [
            'shop_name' => $this->stringOrNull($raw['shop_name'] ?? $raw['station'] ?? null, 120),
            'category' => $category,
            'labor_cost' => $labor,
            'parts_cost' => $parts,
            'services_cost' => $servicesTotal,
            'total_cost' => $total,
            'notes' => $this->stringOrNull($raw['notes'] ?? null, 500)
                ?? ($plate !== null ? "Factura escaneada para {$plate}" : null),
            'items' => $items,
        ];
    }

    /**
     * @param  array<string, mixed>  $normalized
     * @return array<string, mixed>
     */
    private function fuelFields(array $normalized): array
    {
        return [
            'plate' => $normalized['plate'],
            'date' => $normalized['date'],
            'odometer' => $normalized['odometer'],
            'volume' => $normalized['volume'],
            'unit_price' => $normalized['unit_price'],
            'total_cost' => $normalized['total_cost'],
            'is_full_tank' => $normalized['is_full_tank'],
            'station' => $normalized['station'],
            'fuel_grade' => $normalized['fuel_grade'],
        ];
    }

    private function looksLikeService(string $name): bool
    {
        $lower = mb_strtolower($name);
        $keywords = [
            'balanceo',
            'alineacion',
            'alineación',
            'mano de obra',
            'labor',
            'revision',
            'revisión',
            'servicio',
            'diagnostico',
            'diagnóstico',
            'instalacion',
            'instalación',
            'mantenimiento',
            'engrase',
            'lavado',
        ];

        foreach ($keywords as $keyword) {
            if (str_contains($lower, $keyword)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $raw
     */
    private function inferDocumentType(array $raw): string
    {
        if (($raw['items'] ?? []) !== [] || ($raw['shop_name'] ?? null) !== null || ($raw['labor_cost'] ?? null) !== null || ($raw['parts_cost'] ?? null) !== null) {
            return 'maintenance';
        }

        if (($raw['volume'] ?? null) !== null || ($raw['unit_price'] ?? null) !== null || ($raw['fuel_grade'] ?? null) !== null || ($raw['station'] ?? null) !== null) {
            return 'fuel';
        }

        if (($raw['total_cost'] ?? null) !== null) {
            return 'fuel';
        }

        return 'unknown';
    }

    private function matchGrade(?string $grade, User $user): ?string
    {
        if ($grade === null) {
            return null;
        }

        $grades = $user->settingsWithDefaults()['vehicle']['fuel_grades'] ?? ['corriente', 'extra', 'diesel'];

        foreach ($grades as $allowed) {
            if (mb_strtolower((string) $allowed) === mb_strtolower($grade)) {
                return (string) $allowed;
            }
        }

        return null;
    }

    /**
     * @param  array<int, string>  $allowed
     */
    private function matchMaintenanceCategory(?string $category, array $allowed, ?string $notes = null): string
    {
        $needle = mb_strtolower(trim(($category ?? '').' '.($notes ?? '')));

        if ($category !== null) {
            foreach ($allowed as $item) {
                if (mb_strtolower((string) $item) === mb_strtolower($category)) {
                    return (string) $item;
                }
            }
        }

        $mapping = [
            'oil_filters' => ['aceite', 'filtro', 'oil', 'filter'],
            'brakes' => ['freno', 'pastilla', 'brake'],
            'suspension' => ['suspensión', 'suspension', 'amortiguador', 'buje'],
            'timing_belt' => ['correa', 'distribución', 'distribucion', 'timing'],
            'tires' => ['llanta', 'neumático', 'neumatico', 'tire', 'alineación', 'balanceo'],
            'electrical' => ['eléctrico', 'electrico', 'batería', 'bateria', 'bujía', 'bujia', 'bobina'],
            'bodywork' => ['carrocería', 'carroceria', 'pintura', 'body'],
            'other' => ['otro', 'other'],
        ];

        foreach ($mapping as $key => $keywords) {
            if (! in_array($key, $allowed, true)) {
                continue;
            }

            foreach ($keywords as $keyword) {
                if (str_contains($needle, $keyword)) {
                    return $key;
                }
            }
        }

        return in_array('other', $allowed, true) ? 'other' : (string) ($allowed[0] ?? 'other');
    }

    private function normalizePlate(mixed $value): ?string
    {
        if (! is_string($value) && ! is_numeric($value)) {
            return null;
        }

        $plate = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', (string) $value));

        return $plate !== '' ? mb_substr($plate, 0, 12) : null;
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
