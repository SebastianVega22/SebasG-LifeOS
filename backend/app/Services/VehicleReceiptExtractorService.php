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
use Illuminate\Support\Str;

/**
 * Extracts fuel-log or maintenance-invoice fields from text or a receipt
 * image using NVIDIA NIM, with a local Tesseract OCR + text-model fallback.
 */
final class VehicleReceiptExtractorService
{
    private ?string $lastSourceText = null;

    public function __construct(
        private readonly TesseractOcrService $tesseract,
    ) {}

    public function lastSourceText(): ?string
    {
        return $this->lastSourceText;
    }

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
        $this->lastSourceText = null;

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

                $this->lastSourceText = $ocrText;
                $normalized = $this->normalizeReceipt($decoded, $user, $vehicle, $hint);

                if (($normalized['document_type'] ?? 'unknown') === 'maintenance') {
                    $normalized = $this->applyInvoiceTextToMaintenance($normalized, $ocrText);
                }

                return $normalized;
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

        $invoiceText = trim((string) ($context['invoice_text'] ?? ''));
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

        $system = 'Eres el asistente de mantenimiento de VeyraLife Auto. Recibes un mantenimiento pendiente en JSON, el texto OCR de la factura original (si existe) y una corrección, valor o agregado del usuario. Devuelve SOLO JSON válido con la misma forma: {"document_type":"maintenance","date":"YYYY-MM-DD"|null,"odometer":number|null,"shop_name":string|null,"maintenance_category":string|null,"labor_cost":number|null,"parts_cost":number|null,"services_cost":number|null,"total_cost":number|null,"notes":string|null,"items":[{"kind":"part"|"service","part_name":string,"brand":string|null,"part_number":string|null,"quantity":number,"unit_cost":number}]}. Reglas: conserva todos los ítems existentes y agrega los nuevos servicios o repuestos mencionados por el usuario; si el usuario dice que un servicio ya se hizo, agrégalo con kind "service"; si el usuario menciona un servicio o repuesto sin precio, busca su cantidad y valor en el texto OCR de la factura original y usa esos valores; si el usuario responde un valor para un ítem pendiente, asígnalo a ese ítem; si no encuentras un precio ni el usuario lo dice, deja unit_cost en 0 y no inventes valores. Recalcula parts_cost, services_cost y total_cost sumando todos los ítems. No borres ítems existentes salvo que el usuario pida eliminarlos.';

        $userContent = "Mantenimiento pendiente actual:\n".json_encode($existing, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if ($invoiceText !== '') {
            $userContent .= "\n\nTexto OCR de la factura original:\n".$invoiceText;
        }

        $userContent .= "\n\nCorrección/agregado del usuario:\n".trim($text);

        $content = $this->completeText([
            ['role' => 'system', 'content' => $system],
            ['role' => 'user', 'content' => $userContent],
        ]);

        $decoded = $this->decodeJson($content);

        if ($decoded === null) {
            throw new \RuntimeException('La IA no devolvió un JSON válido para actualizar el mantenimiento.');
        }

        $normalized = $this->normalizeReceipt($decoded, $user, $vehicle, 'maintenance');

        return $this->mergeMaintenanceUpdate($context, $normalized, $text, $invoiceText);
    }

    /**
     * Merge an existing maintenance draft (for example described by audio or
     * text) with a photo extraction, recovering prices from the invoice OCR.
     *
     * @param  array<string, mixed>  $draft
     * @param  array<string, mixed>  $extracted
     * @return array<string, mixed>
     */
    public function mergeMaintenanceDraft(array $draft, array $extracted, ?string $ocrText = null, ?string $userText = null): array
    {
        $merged = $extracted;
        $merged['document_type'] = 'maintenance';
        $fields = ['date', 'odometer', 'shop_name', 'category', 'labor_cost', 'parts_cost', 'services_cost', 'notes'];

        foreach ($fields as $field) {
            if (($merged[$field] ?? null) === null || $merged[$field] === '') {
                $merged[$field] = $draft[$field] ?? null;
            }
        }

        if (($merged['category'] ?? 'other') === 'other' && ($draft['category'] ?? 'other') !== 'other') {
            $merged['category'] = $draft['category'];
        }

        $merged['items'] = $this->mergeItems(
            is_array($draft['items'] ?? null) ? $draft['items'] : [],
            is_array($extracted['items'] ?? null) ? $extracted['items'] : [],
        );

        if ($ocrText !== null && trim($ocrText) !== '') {
            $merged = $this->applyInvoiceTextToMaintenance($merged, $ocrText);
        }

        if ($userText !== null && trim($userText) !== '') {
            $merged = $this->addServiceMentions($merged, $userText, $ocrText);
        }

        if (($merged['items'] ?? []) !== []) {
            $merged = $this->recalculateMaintenanceCosts($merged);
        }

        return $merged;
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $normalized
     * @return array<string, mixed>
     */
    private function mergeMaintenanceUpdate(array $context, array $normalized, string $userText, string $invoiceText): array
    {
        $normalized['document_type'] = 'maintenance';
        $normalized['items'] = $this->mergeItems(
            is_array($context['items'] ?? null) ? $context['items'] : [],
            is_array($normalized['items'] ?? null) ? $normalized['items'] : [],
        );

        $fieldMap = [
            'date' => 'date',
            'odometer' => 'odometer',
            'shop_name' => 'shop_name',
            'category' => 'category',
            'labor_cost' => 'labor_cost',
            'parts_cost' => 'parts_cost',
            'services_cost' => 'services_cost',
            'notes' => 'notes',
        ];

        foreach ($fieldMap as $contextKey => $outputKey) {
            $value = $normalized[$outputKey] ?? null;

            if (($value === null || $value === '') && array_key_exists($contextKey, $context)) {
                $normalized[$outputKey] = $context[$contextKey];
            }
        }

        if (($normalized['category'] ?? 'other') === 'other' && ($context['category'] ?? 'other') !== 'other') {
            $normalized['category'] = $context['category'];
        }

        if ($invoiceText !== '') {
            $normalized = $this->applyInvoiceTextToMaintenance($normalized, $invoiceText);
        }

        $normalized = $this->addServiceMentions($normalized, $userText, $invoiceText);

        if (($normalized['items'] ?? []) !== []) {
            $normalized = $this->recalculateMaintenanceCosts($normalized);
        }

        return $normalized;
    }

    /**
     * @param  array<int, array<string, mixed>>  $first
     * @param  array<int, array<string, mixed>>  $second
     * @return array<int, array<string, mixed>>
     */
    private function mergeItems(array $first, array $second): array
    {
        $merged = [];

        foreach (array_merge($first, $second) as $item) {
            if (! is_array($item)) {
                continue;
            }

            $name = trim((string) ($item['part_name'] ?? ''));

            if ($name === '') {
                continue;
            }

            $normalizedItem = [
                'kind' => ($item['kind'] ?? 'part') === 'service' ? 'service' : 'part',
                'part_name' => $name,
                'brand' => $item['brand'] ?? null,
                'part_number' => $item['part_number'] ?? null,
                'quantity' => bcadd((string) ($this->number($item['quantity'] ?? 1) ?? '1'), '0', 2),
                'unit_cost' => Money::normalize((string) ($this->number($item['unit_cost'] ?? 0) ?? '0')),
            ];

            $key = $this->normalizeText($name);

            if (! isset($merged[$key])) {
                $merged[$key] = $normalizedItem;

                continue;
            }

            $existing = $merged[$key];
            $existingCost = Money::normalize($existing['unit_cost']);
            $newCost = Money::normalize($normalizedItem['unit_cost']);

            if (bccomp($existingCost, '0', 2) > 0 && bccomp($newCost, '0', 2) <= 0) {
                $normalizedItem['unit_cost'] = $existingCost;
            }

            if ($existing['quantity'] !== '1.00' && $normalizedItem['quantity'] === '1.00') {
                $normalizedItem['quantity'] = $existing['quantity'];
            }

            if (($existing['kind'] ?? '') === 'service') {
                $normalizedItem['kind'] = 'service';
            }

            $merged[$key] = $normalizedItem;
        }

        return array_values($merged);
    }

    /**
     * @param  array<string, mixed>  $normalized
     * @return array<string, mixed>
     */
    private function recalculateMaintenanceCosts(array $normalized): array
    {
        $items = is_array($normalized['items'] ?? null) ? array_values($normalized['items']) : [];
        $parts = '0.00';
        $services = '0.00';
        $hasServiceLabor = false;

        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }

            $quantity = bcadd((string) ($this->number($item['quantity'] ?? 1) ?? '1'), '0', 2);
            $unitCost = Money::normalize((string) ($this->number($item['unit_cost'] ?? 0) ?? '0'));
            $lineTotal = Money::normalize(bcmul($quantity, $unitCost, 2));
            $kind = ($item['kind'] ?? 'part') === 'service' ? 'service' : 'part';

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

        $labor = Money::normalize((string) ($this->number($normalized['labor_cost'] ?? 0) ?? '0'));

        if ($items !== [] && $hasServiceLabor) {
            $labor = '0.00';
        }

        $normalized['items'] = $items;

        if ($items !== []) {
            $normalized['parts_cost'] = $parts;
            $normalized['services_cost'] = $services;
            $normalized['labor_cost'] = $labor;
            $normalized['total_cost'] = Money::add($labor, Money::add($parts, $services));
        }

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $normalized
     * @return array<string, mixed>
     */
    private function applyInvoiceTextToMaintenance(array $normalized, string $ocrText): array
    {
        $items = is_array($normalized['items'] ?? null) ? array_values($normalized['items']) : [];
        $changed = false;

        foreach ($items as $index => $item) {
            if (! is_array($item)) {
                continue;
            }

            $unitCost = Money::normalize((string) ($this->number($item['unit_cost'] ?? 0) ?? '0'));

            if (bccomp($unitCost, '0', 2) > 0) {
                continue;
            }

            $keyword = $this->keywordForItem((string) ($item['part_name'] ?? ''));

            if ($keyword === null) {
                continue;
            }

            $parsed = $this->findServiceInText($ocrText, $keyword);

            if ($parsed === null) {
                continue;
            }

            $items[$index]['quantity'] = $parsed['quantity'];
            $items[$index]['unit_cost'] = $parsed['unit_cost'];
            $changed = true;
        }

        $normalized['items'] = $items;

        foreach ($this->serviceKeywordMap() as $keyword => $canonical) {
            if ($this->itemsContainKeyword($normalized['items'], $keyword)) {
                continue;
            }

            $parsed = $this->findServiceInText($ocrText, $keyword);

            if ($parsed === null) {
                continue;
            }

            $normalized['items'][] = [
                'kind' => 'service',
                'part_name' => $parsed['name'],
                'brand' => null,
                'part_number' => null,
                'quantity' => $parsed['quantity'],
                'unit_cost' => Money::normalize($parsed['unit_cost']),
            ];
            $changed = true;
        }

        if (! $changed) {
            return $normalized;
        }

        return $this->recalculateMaintenanceCosts($normalized);
    }

    /**
     * @param  array<string, mixed>  $normalized
     * @return array<string, mixed>
     */
    private function addServiceMentions(array $normalized, string $userText, ?string $ocrText = null): array
    {
        $normalizedText = $this->normalizeText($userText);
        $items = is_array($normalized['items'] ?? null) ? array_values($normalized['items']) : [];

        foreach ($this->serviceKeywordMap() as $keyword => $canonical) {
            if (! str_contains($normalizedText, $keyword) || $this->itemsContainKeyword($items, $keyword)) {
                continue;
            }

            $parsed = $ocrText !== null && trim($ocrText) !== ''
                ? $this->findServiceInText($ocrText, $keyword)
                : null;

            $items[] = [
                'kind' => 'service',
                'part_name' => $parsed['name'] ?? $canonical,
                'brand' => null,
                'part_number' => null,
                'quantity' => $parsed['quantity'] ?? '1.00',
                'unit_cost' => $parsed !== null ? Money::normalize($parsed['unit_cost']) : '0.00',
            ];
        }

        $normalized['items'] = $items;

        return $normalized;
    }

    /**
     * @return array<string, string>
     */
    private function serviceKeywordMap(): array
    {
        return [
            'balanceo' => 'Balanceo',
            'alineacion' => 'Alineación',
            'mano de obra' => 'Mano de obra',
            'revision' => 'Revisión',
            'diagnostico' => 'Diagnóstico',
            'engrase' => 'Engrase',
            'lavado' => 'Lavado',
            'rotacion' => 'Rotación',
        ];
    }

    private function normalizeText(string $text): string
    {
        return mb_strtolower(Str::ascii($text));
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     */
    private function itemsContainKeyword(array $items, string $keyword): bool
    {
        foreach ($items as $item) {
            if (is_array($item) && str_contains($this->normalizeText((string) ($item['part_name'] ?? '')), $keyword)) {
                return true;
            }
        }

        return false;
    }

    private function keywordForItem(string $name): ?string
    {
        $normalized = $this->normalizeText($name);

        foreach (array_keys($this->serviceKeywordMap()) as $keyword) {
            if (str_contains($normalized, $keyword)) {
                return $keyword;
            }
        }

        return null;
    }

    /**
     * @return array{name: string, quantity: string, unit_cost: string}|null
     */
    private function findServiceInText(string $text, string $keyword): ?array
    {
        $lines = preg_split('/\R/', $text) ?: [];

        foreach ($lines as $index => $line) {
            $normalizedLine = $this->normalizeText($line);

            if (! str_contains($normalizedLine, $keyword)) {
                continue;
            }

            $keywordMatches = 0;

            foreach (array_keys($this->serviceKeywordMap()) as $candidate) {
                if (str_contains($normalizedLine, $candidate)) {
                    $keywordMatches++;
                }
            }

            if ($keywordMatches > 1) {
                continue;
            }

            $numbers = $this->extractNumbersFromLine($line);
            $sourceLine = $line;

            if ($numbers === [] && isset($lines[$index + 1])) {
                $nextNumbers = $this->extractNumbersFromLine($lines[$index + 1]);

                if ($nextNumbers !== []) {
                    $numbers = $nextNumbers;
                    $sourceLine = $line;
                }
            }

            if ($numbers === []) {
                continue;
            }

            $name = $this->serviceNameFromLine($sourceLine, $keyword);
            $quantity = '1.00';
            $unitCost = '0.00';

            if (count($numbers) >= 2) {
                $first = $numbers[0];
                $second = $numbers[1];

                if (bccomp($first, '0', 2) > 0 && bccomp($first, '100', 2) <= 0 && bccomp($second, $first, 2) > 0) {
                    $quantity = bcadd($first, '0', 2);
                    $unitCost = Money::normalize($second);
                } else {
                    $largest = $numbers[0];

                    foreach ($numbers as $number) {
                        if (bccomp($number, $largest, 2) > 0) {
                            $largest = $number;
                        }
                    }

                    $unitCost = Money::normalize($largest);
                }
            } else {
                $unitCost = Money::normalize($numbers[0]);
            }

            return [
                'name' => $name,
                'quantity' => $quantity,
                'unit_cost' => $unitCost,
            ];
        }

        return null;
    }

    /**
     * @return array<int, string>
     */
    private function extractNumbersFromLine(string $line): array
    {
        if (preg_match_all('/\d[\d.,]*/', $line, $matches) < 1) {
            return [];
        }

        $numbers = [];

        foreach ($matches[0] as $token) {
            $token = rtrim($token, '.,');

            if ($token === '') {
                continue;
            }

            $parsed = $this->number($token);

            if ($parsed !== null) {
                $numbers[] = $parsed;
            }
        }

        return $numbers;
    }

    private function serviceNameFromLine(string $line, string $keyword): string
    {
        $name = $line;

        if (preg_match('/(\d[\d.,]*)/', $line, $match, PREG_OFFSET_CAPTURE) === 1) {
            $prefix = substr($line, 0, (int) $match[0][1]);
            $prefix = trim($prefix, " \t\n\r\0\x0B.-:•*#");

            if ($prefix !== '' && count(preg_split('/\s+/', $prefix) ?: []) <= 6) {
                $name = $prefix;
            }
        }

        $name = trim(preg_replace('/\s+/', ' ', $name) ?? $name);

        if ($name === '' || strlen($name) > 150 || is_numeric($name)) {
            $map = $this->serviceKeywordMap();
            $name = $map[$keyword] ?? ucfirst($keyword);
        }

        return mb_substr($name, 0, 150);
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
