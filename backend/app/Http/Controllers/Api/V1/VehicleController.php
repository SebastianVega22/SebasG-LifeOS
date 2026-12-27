<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\PicoPlacaCity;
use App\Models\Vehicle;
use App\Models\VehicleCatalogModel;
use App\Services\FuelConsumptionService;
use App\Services\MaintenanceScheduleService;
use App\Services\PicoPlacaService;
use App\Services\VehicleCatalogService;
use App\Support\CacheKeys;
use App\Support\Money;
use App\Support\VehiclePayload;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class VehicleController extends Controller
{
    public function __construct(
        private readonly FuelConsumptionService $consumption,
        private readonly MaintenanceScheduleService $schedule,
        private readonly VehicleCatalogService $catalog,
        private readonly PicoPlacaService $picoPlaca,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        $vehicles = Cache::remember(
            CacheKeys::vehicles($user->id),
            120,
            fn (): array => $user->vehicles()
                ->orderBy('id')
                ->get()
                ->map(fn (Vehicle $vehicle): array => VehiclePayload::vehicle($vehicle))
                ->all(),
        );

        return response()->json(['data' => $vehicles]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        $settings = $user->settingsWithDefaults()['vehicle'] ?? [];
        $data = $request->validate($this->vehicleRules($settings));

        $catalogModel = isset($data['catalog_model_id'])
            ? VehicleCatalogModel::query()->findOrFail($data['catalog_model_id'])
            : null;
        $plate = $this->normalizePlate($data['plate']);

        if ($user->vehicles()->where('plate', $plate)->exists()) {
            throw ValidationException::withMessages(['plate' => 'This plate is already registered.']);
        }

        $picoCity = isset($data['pico_placa_city_id'])
            ? PicoPlacaCity::query()->where('is_active', true)->find($data['pico_placa_city_id'])
            : null;

        $vehicle = $user->vehicles()->create([
            'catalog_model_id' => $catalogModel?->id,
            'brand' => $catalogModel?->brand ?? Str::title(trim((string) $data['brand'])),
            'model' => $catalogModel?->model ?? Str::title(trim((string) $data['model'])),
            'year' => (int) $data['year'],
            'plate' => $plate,
            'plate_last_digit' => $this->lastDigit($plate),
            'vin' => $this->normalizeUpper($data['vin'] ?? null),
            'engine_number' => $this->normalizeUpper($data['engine_number'] ?? null),
            'engine_displacement' => isset($data['engine_displacement']) ? Money::normalize($data['engine_displacement']) : null,
            'fuel_type' => $data['fuel_type'],
            'tank_capacity' => isset($data['tank_capacity']) ? Money::normalize($data['tank_capacity']) : null,
            'volume_unit' => $data['volume_unit'] ?? ($settings['default_volume_unit'] ?? 'gal'),
            'current_odometer' => Money::normalize($data['current_odometer'] ?? 0),
            'city_pico_placa' => $picoCity?->name ?? ($data['city_pico_placa'] ?? null),
            'pico_placa_city_id' => $picoCity?->id,
        ]);

        if ($catalogModel !== null) {
            $this->catalog->apply($vehicle, $catalogModel);
            $vehicle->refresh();
        }

        CacheKeys::forgetVehicle($user->id, $vehicle->id);

        return response()->json(['data' => VehiclePayload::vehicle($vehicle)], 201);
    }

    public function applyCatalog(Request $request, int $vehicleId): JsonResponse
    {
        $user = $request->user();
        $vehicle = $user->vehicles()->findOrFail($vehicleId);
        $data = $request->validate([
            'catalog_model_id' => ['required', 'integer', 'exists:vehicle_catalog_models,id'],
            'overwrite' => ['sometimes', 'boolean'],
        ]);

        $model = VehicleCatalogModel::query()->findOrFail($data['catalog_model_id']);
        $counts = $this->catalog->apply($vehicle, $model, (bool) ($data['overwrite'] ?? false));

        return response()->json([
            'data' => [
                'vehicle' => VehiclePayload::vehicle($vehicle->refresh()),
                'cloned' => $counts,
                'catalog_model' => $this->catalog->detailPayload($model),
            ],
        ]);
    }

    public function show(Request $request, int $vehicleId): JsonResponse
    {
        $user = $request->user();
        $vehicle = $user->vehicles()->findOrFail($vehicleId);

        $data = Cache::remember(
            CacheKeys::vehicleOverview($user->id, $vehicle->id),
            120,
            fn (): array => $this->overview($vehicle),
        );

        return response()->json(['data' => $data]);
    }

    public function update(Request $request, int $vehicleId): JsonResponse
    {
        $user = $request->user();
        $vehicle = $user->vehicles()->findOrFail($vehicleId);
        $settings = $user->settingsWithDefaults()['vehicle'] ?? [];
        $data = $request->validate($this->vehicleRules($settings, partial: true));

        if (array_key_exists('current_odometer', $data) && empty($data['manual_odometer_correction'])) {
            throw ValidationException::withMessages([
                'current_odometer' => 'Use manual correction to change the master odometer directly.',
            ]);
        }

        $attributes = collect($data)->except(['plate', 'manual_odometer_correction'])->all();
        $catalogModel = array_key_exists('catalog_model_id', $data) && $data['catalog_model_id'] !== null
            ? VehicleCatalogModel::query()->findOrFail($data['catalog_model_id'])
            : null;

        if ($catalogModel !== null) {
            $attributes['brand'] = $catalogModel->brand;
            $attributes['model'] = $catalogModel->model;
        } else {
            if (array_key_exists('brand', $data)) {
                $attributes['brand'] = Str::title(trim((string) $data['brand']));
            }

            if (array_key_exists('model', $data)) {
                $attributes['model'] = Str::title(trim((string) $data['model']));
            }
        }

        if (array_key_exists('vin', $data)) {
            $attributes['vin'] = $this->normalizeUpper($data['vin']);
        }

        if (array_key_exists('engine_number', $data)) {
            $attributes['engine_number'] = $this->normalizeUpper($data['engine_number']);
        }

        if (array_key_exists('pico_placa_city_id', $data)) {
            $picoCity = $data['pico_placa_city_id'] !== null
                ? PicoPlacaCity::query()->where('is_active', true)->find($data['pico_placa_city_id'])
                : null;
            $attributes['pico_placa_city_id'] = $picoCity?->id;
            $attributes['city_pico_placa'] = $picoCity?->name;
        }

        if (array_key_exists('plate', $data)) {
            $plate = $this->normalizePlate($data['plate']);

            $duplicate = $user->vehicles()
                ->where('plate', $plate)
                ->whereKeyNot($vehicle->id)
                ->exists();

            if ($duplicate) {
                throw ValidationException::withMessages(['plate' => 'This plate is already registered.']);
            }

            $attributes['plate'] = $plate;
            $attributes['plate_last_digit'] = $this->lastDigit($plate);
        }

        foreach (['engine_displacement', 'tank_capacity', 'current_odometer'] as $field) {
            if (array_key_exists($field, $attributes)) {
                $attributes[$field] = $attributes[$field] === null ? null : Money::normalize($attributes[$field]);
            }
        }

        $vehicle->update($attributes);

        CacheKeys::forgetVehicle($user->id, $vehicle->id);

        return response()->json(['data' => VehiclePayload::vehicle($vehicle->refresh())]);
    }

    public function correctOdometer(Request $request, int $vehicleId): JsonResponse
    {
        $user = $request->user();
        $vehicle = $user->vehicles()->findOrFail($vehicleId);

        $data = $request->validate([
            'odometer' => ['required', 'numeric', 'min:0', 'max:9999999999'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        $vehicle->update(['current_odometer' => Money::normalize($data['odometer'])]);

        CacheKeys::forgetVehicle($user->id, $vehicle->id);

        return response()->json(['data' => VehiclePayload::vehicle($vehicle->refresh())]);
    }

    public function destroy(Request $request, int $vehicleId): JsonResponse|Response
    {
        $user = $request->user();
        $vehicle = $user->vehicles()->findOrFail($vehicleId);

        $vehicle->delete();

        CacheKeys::forgetVehicle($user->id, $vehicleId);

        return response()->noContent();
    }

    /**
     * @return array<string, mixed>
     */
    private function overview(Vehicle $vehicle): array
    {
        $vehicle->loadMissing(['fuelLogs', 'maintenanceLogs', 'maintenanceRules', 'user']);

        $rules = $this->schedule->statuses($vehicle);

        $alerts = array_values(array_filter(
            $rules,
            fn (array $rule): bool => $rule['status'] !== 'ok',
        ));

        $fuelCost = Money::sum($vehicle->fuelLogs->pluck('total_cost'));
        $maintenanceCost = Money::sum($vehicle->maintenanceLogs->pluck('total_cost'));
        $documentsCost = Money::sum($vehicle->documents()->pluck('cost'));
        $tiresCost = Money::sum($vehicle->tireLogs()->pluck('cost'));
        $otherExpensesCost = Money::sum($vehicle->expenses()->pluck('amount'));
        $totalVehicleCost = Money::add(
            Money::add(Money::add($fuelCost, $maintenanceCost), Money::add($documentsCost, $tiresCost)),
            $otherExpensesCost,
        );

        return [
            'vehicle' => VehiclePayload::vehicle($vehicle),
            'fuel_metrics' => $this->consumption->metrics($vehicle),
            'pico_placa' => $this->picoPlaca->status($vehicle),
            'maintenance_rules' => $rules,
            'summary' => [
                'fuel_logs_count' => $vehicle->fuelLogs->count(),
                'maintenance_logs_count' => $vehicle->maintenanceLogs->count(),
                'total_fuel_cost' => $fuelCost,
                'total_maintenance_cost' => $maintenanceCost,
                'documents_cost' => $documentsCost,
                'tires_cost' => $tiresCost,
                'other_expenses_cost' => $otherExpensesCost,
                'total_vehicle_cost' => $totalVehicleCost,
                'alerts_count' => count($alerts),
                'overdue_count' => count(array_filter($rules, fn (array $rule): bool => $rule['status'] === 'overdue')),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    private function vehicleRules(array $settings, bool $partial = false): array
    {
        $required = $partial ? 'sometimes' : 'required';
        $fuelTypes = $settings['fuel_types'] ?? ['gasoline', 'diesel', 'hybrid', 'gas', 'electric'];
        $maxYear = (int) date('Y') + 1;

        return [
            'catalog_model_id' => ['sometimes', 'nullable', 'integer', 'exists:vehicle_catalog_models,id'],
            'brand' => [$required, 'string', 'max:80'],
            'model' => [$required, 'string', 'max:80'],
            'year' => [$required, 'integer', 'between:1900,'.$maxYear],
            'plate' => [$required, 'string', 'max:15', 'regex:/[A-Za-z0-9]/'],
            'vin' => ['sometimes', 'nullable', 'string', 'max:64'],
            'engine_number' => ['sometimes', 'nullable', 'string', 'max:64'],
            'engine_displacement' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:99999'],
            'fuel_type' => [$required, 'string', Rule::in($fuelTypes)],
            'tank_capacity' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:99999'],
            'volume_unit' => ['sometimes', Rule::in(['gal', 'l'])],
            'current_odometer' => ['sometimes', 'numeric', 'min:0', 'max:9999999999'],
            'manual_odometer_correction' => ['sometimes', 'boolean'],
            'city_pico_placa' => ['sometimes', 'nullable', 'string', 'max:80'],
            'pico_placa_city_id' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('pico_placa_cities', 'id')->where('is_active', true),
            ],
        ];
    }

    private function normalizePlate(string $plate): string
    {
        return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', trim($plate)));
    }

    private function normalizeUpper(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $normalized = strtoupper((string) preg_replace('/\s+/', '', trim($value)));

        return $normalized === '' ? null : $normalized;
    }

    private function lastDigit(string $plate): string
    {
        preg_match_all('/\d/', $plate, $matches);

        if ($matches[0] === []) {
            throw ValidationException::withMessages([
                'plate' => 'The plate must contain at least one digit.',
            ]);
        }

        return (string) end($matches[0]);
    }
}
