<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\TireLog;
use App\Models\Vehicle;
use App\Services\TireService;
use App\Support\CacheKeys;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TireLogController extends Controller
{
    public function __construct(
        private readonly TireService $tires,
    ) {}

    public function index(Request $request, int $vehicleId): JsonResponse
    {
        $vehicle = $this->vehicle($request, $vehicleId);

        $logs = $vehicle->tireLogs()
            ->orderByDesc('date')
            ->orderByDesc('odometer')
            ->orderByDesc('id')
            ->get()
            ->map(fn (TireLog $log): array => $this->tires->payload($log))
            ->all();

        return response()->json([
            'data' => [
                'logs' => $logs,
                'status' => $this->tires->status($vehicle),
            ],
        ]);
    }

    public function store(Request $request, int $vehicleId): JsonResponse
    {
        $vehicle = $this->vehicle($request, $vehicleId);
        $data = $request->validate($this->rules($request, partial: false));

        $log = $vehicle->tireLogs()->create($this->attributes($data));

        CacheKeys::forgetVehicle($request->user()->id, $vehicle->id);

        return response()->json(['data' => $this->tires->payload($log)], 201);
    }

    public function update(Request $request, int $vehicleId, int $tireLogId): JsonResponse
    {
        $vehicle = $this->vehicle($request, $vehicleId);
        $log = $vehicle->tireLogs()->findOrFail($tireLogId);
        $data = $request->validate($this->rules($request, partial: true));

        $log->update($this->attributes($data, $log));

        CacheKeys::forgetVehicle($request->user()->id, $vehicle->id);

        return response()->json(['data' => $this->tires->payload($log->refresh())]);
    }

    public function destroy(Request $request, int $vehicleId, int $tireLogId): JsonResponse|Response
    {
        $vehicle = $this->vehicle($request, $vehicleId);
        $log = $vehicle->tireLogs()->findOrFail($tireLogId);

        $log->delete();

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
        $actions = $request->user()->settingsWithDefaults()['vehicle']['tire_actions'] ?? ['purchase', 'rotation', 'alignment', 'balancing'];

        return [
            'brand' => ['sometimes', 'nullable', 'string', 'max:80'],
            'reference' => ['sometimes', 'nullable', 'string', 'max:80'],
            'size' => ['sometimes', 'nullable', 'string', 'max:40'],
            'action' => [$required, 'string', Rule::in($actions)],
            'date' => [$required, 'date_format:Y-m-d'],
            'odometer' => [$required, 'numeric', 'min:0', 'max:9999999999'],
            'cost' => ['sometimes', 'numeric', 'min:0', 'max:9999999999'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function attributes(array $data, ?TireLog $existing = null): array
    {
        return [
            'brand' => array_key_exists('brand', $data) ? $data['brand'] : $existing?->brand,
            'reference' => array_key_exists('reference', $data) ? $data['reference'] : $existing?->reference,
            'size' => array_key_exists('size', $data) ? $data['size'] : $existing?->size,
            'action' => $data['action'] ?? $existing?->action,
            'date' => $data['date'] ?? $existing?->date?->toDateString(),
            'odometer' => Money::normalize($data['odometer'] ?? $existing?->odometer ?? 0),
            'cost' => Money::normalize($data['cost'] ?? $existing?->cost ?? 0),
            'notes' => array_key_exists('notes', $data) ? $data['notes'] : $existing?->notes,
        ];
    }
}
