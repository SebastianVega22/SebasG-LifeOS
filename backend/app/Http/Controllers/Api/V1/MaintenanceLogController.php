<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\MaintenanceLog;
use App\Models\Vehicle;
use App\Services\MaintenanceLogService;
use App\Support\CacheKeys;
use App\Support\VehiclePayload;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class MaintenanceLogController extends Controller
{
    public function __construct(
        private readonly MaintenanceLogService $logs,
    ) {}

    public function index(Request $request, int $vehicleId): JsonResponse
    {
        $vehicle = $this->vehicle($request, $vehicleId);

        $logs = $vehicle->maintenanceLogs()
            ->with('items')
            ->orderByDesc('date')
            ->orderByDesc('odometer')
            ->orderByDesc('id')
            ->get()
            ->map(fn (MaintenanceLog $log): array => VehiclePayload::maintenanceLog($log))
            ->all();

        return response()->json(['data' => $logs]);
    }

    public function store(Request $request, int $vehicleId): JsonResponse
    {
        $vehicle = $this->vehicle($request, $vehicleId);
        $data = $request->validate($this->rules($request, partial: false));

        $log = $this->logs->store($vehicle, $data);

        CacheKeys::forgetVehicle($request->user()->id, $vehicle->id);

        return response()->json([
            'data' => VehiclePayload::maintenanceLog($log),
            'vehicle' => VehiclePayload::vehicle($vehicle->refresh()),
        ], 201);
    }

    public function update(Request $request, int $vehicleId, int $maintenanceLogId): JsonResponse
    {
        $vehicle = $this->vehicle($request, $vehicleId);
        $log = $vehicle->maintenanceLogs()->findOrFail($maintenanceLogId);
        $data = $request->validate($this->rules($request, partial: true));

        $log = $this->logs->update($vehicle, $log, $data);

        CacheKeys::forgetVehicle($request->user()->id, $vehicle->id);

        return response()->json([
            'data' => VehiclePayload::maintenanceLog($log),
            'vehicle' => VehiclePayload::vehicle($vehicle->refresh()),
        ]);
    }

    public function destroy(Request $request, int $vehicleId, int $maintenanceLogId): JsonResponse
    {
        $vehicle = $this->vehicle($request, $vehicleId);
        $log = $vehicle->maintenanceLogs()->findOrFail($maintenanceLogId);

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
        $settings = $request->user()->settingsWithDefaults()['vehicle'] ?? [];
        $types = $settings['maintenance_types'] ?? ['preventive', 'corrective'];
        $categories = $settings['maintenance_categories'] ?? ['other'];

        return [
            'date' => [$required, 'date_format:Y-m-d'],
            'odometer' => [$required, 'numeric', 'min:0', 'max:9999999999'],
            'type' => ['sometimes', Rule::in($types)],
            'category' => [$required, Rule::in($categories)],
            'shop_name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'labor_cost' => ['sometimes', 'numeric', 'min:0', 'max:9999999999'],
            'parts_cost' => ['sometimes', 'numeric', 'min:0', 'max:9999999999'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'attachment_path' => ['sometimes', 'nullable', 'string', 'max:255'],
            'manual_odometer_correction' => ['sometimes', 'boolean'],
            'items' => ['sometimes', 'array'],
            'items.*.part_name' => ['required', 'string', 'max:150'],
            'items.*.brand' => ['sometimes', 'nullable', 'string', 'max:80'],
            'items.*.part_number' => ['sometimes', 'nullable', 'string', 'max:80'],
            'items.*.quantity' => ['sometimes', 'numeric', 'gt:0', 'max:99999'],
            'items.*.unit_cost' => ['sometimes', 'numeric', 'min:0', 'max:9999999999'],
            'items.*.warranty_months' => ['sometimes', 'nullable', 'integer', 'between:0,600'],
            'items.*.warranty_km' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:99999999'],
        ];
    }
}
