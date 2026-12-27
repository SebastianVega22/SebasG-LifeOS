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
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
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
        $data = $this->attachUploadedFile($request, $vehicle, $data);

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
        $previousPath = $log->attachment_path;
        $data = $this->attachUploadedFile($request, $vehicle, $data);

        $log = $this->logs->update($vehicle, $log, $data);

        if (
            $previousPath !== null
            && isset($data['attachment_path'])
            && $data['attachment_path'] !== $previousPath
        ) {
            Storage::disk('local')->delete($previousPath);
        }

        CacheKeys::forgetVehicle($request->user()->id, $vehicle->id);

        return response()->json([
            'data' => VehiclePayload::maintenanceLog($log),
            'vehicle' => VehiclePayload::vehicle($vehicle->refresh()),
        ]);
    }

    public function destroy(Request $request, int $vehicleId, int $maintenanceLogId): JsonResponse|Response
    {
        $vehicle = $this->vehicle($request, $vehicleId);
        $log = $vehicle->maintenanceLogs()->findOrFail($maintenanceLogId);

        $this->logs->destroy($vehicle, $log);

        CacheKeys::forgetVehicle($request->user()->id, $vehicle->id);

        return response()->noContent();
    }

    public function downloadAttachment(Request $request, int $vehicleId, int $maintenanceLogId)
    {
        $vehicle = $this->vehicle($request, $vehicleId);
        $log = $vehicle->maintenanceLogs()->findOrFail($maintenanceLogId);

        if ($log->attachment_path === null || ! Storage::disk('local')->exists($log->attachment_path)) {
            abort(404);
        }

        return Storage::disk('local')->download(
            $log->attachment_path,
            $log->attachment_name ?? basename($log->attachment_path),
        );
    }

    private function vehicle(Request $request, int $vehicleId): Vehicle
    {
        return $request->user()->vehicles()->findOrFail($vehicleId);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function attachUploadedFile(Request $request, Vehicle $vehicle, array $data): array
    {
        $file = $request->file('attachment');

        if ($file !== null) {
            $data['attachment_path'] = $file->store("vehicle-maintenance/{$vehicle->id}", 'local');
            $data['attachment_name'] = $file->getClientOriginalName();
        }

        return $data;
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
            'attachment' => ['sometimes', 'nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
            'manual_odometer_correction' => ['sometimes', 'boolean'],
            'items' => ['sometimes', 'array'],
            'items.*.part_name' => ['required', 'string', 'max:150'],
            'items.*.kind' => ['sometimes', 'nullable', Rule::in(['part', 'service'])],
            'items.*.brand' => ['sometimes', 'nullable', 'string', 'max:80'],
            'items.*.part_number' => ['sometimes', 'nullable', 'string', 'max:80'],
            'items.*.quantity' => ['sometimes', 'numeric', 'gt:0', 'max:99999'],
            'items.*.unit_cost' => ['sometimes', 'numeric', 'min:0', 'max:9999999999'],
            'items.*.warranty_months' => ['sometimes', 'nullable', 'integer', 'between:0,600'],
            'items.*.warranty_km' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:99999999'],
        ];
    }
}
