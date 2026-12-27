<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\FuelLog;
use App\Models\Vehicle;
use App\Services\FuelConsumptionService;
use App\Services\FuelLogService;
use App\Support\CacheKeys;
use App\Support\VehiclePayload;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class FuelLogController extends Controller
{
    public function __construct(
        private readonly FuelLogService $logs,
        private readonly FuelConsumptionService $consumption,
    ) {}

    public function index(Request $request, int $vehicleId): JsonResponse
    {
        $vehicle = $this->vehicle($request, $vehicleId);

        $logs = $vehicle->fuelLogs()
            ->orderByDesc('date')
            ->orderByDesc('odometer')
            ->orderByDesc('id')
            ->get()
            ->map(fn (FuelLog $log): array => VehiclePayload::fuelLog($log))
            ->all();

        return response()->json([
            'data' => [
                'logs' => $logs,
                'metrics' => $this->consumption->metrics($vehicle),
            ],
        ]);
    }

    public function store(Request $request, int $vehicleId): JsonResponse
    {
        $vehicle = $this->vehicle($request, $vehicleId);
        $data = $request->validate($this->rules($request, partial: false));

        $log = $this->logs->store($vehicle, $data);

        CacheKeys::forgetVehicle($request->user()->id, $vehicle->id);

        return response()->json([
            'data' => VehiclePayload::fuelLog($log),
            'vehicle' => VehiclePayload::vehicle($vehicle->refresh()),
        ], 201);
    }

    public function update(Request $request, int $vehicleId, int $fuelLogId): JsonResponse
    {
        $vehicle = $this->vehicle($request, $vehicleId);
        $log = $vehicle->fuelLogs()->findOrFail($fuelLogId);
        $data = $request->validate($this->rules($request, partial: true));

        $log = $this->logs->update($vehicle, $log, $data);

        CacheKeys::forgetVehicle($request->user()->id, $vehicle->id);

        return response()->json([
            'data' => VehiclePayload::fuelLog($log),
            'vehicle' => VehiclePayload::vehicle($vehicle->refresh()),
        ]);
    }

    public function destroy(Request $request, int $vehicleId, int $fuelLogId): JsonResponse|Response
    {
        $vehicle = $this->vehicle($request, $vehicleId);
        $log = $vehicle->fuelLogs()->findOrFail($fuelLogId);

        $this->logs->destroy($vehicle, $log);

        CacheKeys::forgetVehicle($request->user()->id, $vehicle->id);

        return response()->noContent();
    }

    private function vehicle(Request $request, int $vehicleId): Vehicle
    {
        return $request->user()->vehicles()->findOrFail($vehicleId);
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(Request $request, bool $partial): array
    {
        $required = $partial ? 'sometimes' : 'required';
        $grades = $request->user()->settingsWithDefaults()['vehicle']['fuel_grades'] ?? ['corriente', 'extra', 'diesel'];

        return [
            'date' => [$required, 'date_format:Y-m-d'],
            'odometer' => [$required, 'numeric', 'min:0', 'max:9999999999'],
            'volume' => [$required, 'numeric', 'gt:0', 'max:99999'],
            'unit_price' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:9999999999'],
            'total_cost' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:9999999999'],
            'is_full_tank' => ['sometimes', 'boolean'],
            'station' => ['sometimes', 'nullable', 'string', 'max:120'],
            'fuel_grade' => ['sometimes', 'nullable', 'string', Rule::in($grades)],
            'manual_odometer_correction' => ['sometimes', 'boolean'],
        ];
    }
}
