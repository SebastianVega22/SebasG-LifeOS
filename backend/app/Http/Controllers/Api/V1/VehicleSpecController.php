<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Vehicle;
use App\Models\VehicleSpec;
use App\Support\CacheKeys;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Http\Request;

class VehicleSpecController extends Controller
{
    public function index(Request $request, int $vehicleId): JsonResponse
    {
        $vehicle = $this->vehicle($request, $vehicleId);

        return response()->json(['data' => $this->specs($vehicle)]);
    }

    public function store(Request $request, int $vehicleId): JsonResponse
    {
        $vehicle = $this->vehicle($request, $vehicleId);
        $data = $request->validate($this->rules(partial: false));

        $spec = $vehicle->specs()->create([
            'category' => $data['category'],
            'label' => $data['label'],
            'value' => $data['value'] ?? null,
            'notes' => $data['notes'] ?? null,
        ]);

        CacheKeys::forgetVehicle($request->user()->id, $vehicle->id);

        return response()->json(['data' => $this->payload($spec)], 201);
    }

    public function update(Request $request, int $vehicleId, int $specId): JsonResponse
    {
        $vehicle = $this->vehicle($request, $vehicleId);
        $spec = $vehicle->specs()->findOrFail($specId);
        $data = $request->validate($this->rules(partial: true));

        $spec->update($data);

        CacheKeys::forgetVehicle($request->user()->id, $vehicle->id);

        return response()->json(['data' => $this->payload($spec->refresh())]);
    }

    public function destroy(Request $request, int $vehicleId, int $specId): JsonResponse|Response
    {
        $vehicle = $this->vehicle($request, $vehicleId);
        $spec = $vehicle->specs()->findOrFail($specId);

        $spec->delete();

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
    private function rules(bool $partial): array
    {
        $required = $partial ? 'sometimes' : 'required';

        return [
            'category' => [$required, 'string', 'max:50'],
            'label' => [$required, 'string', 'max:150'],
            'value' => ['sometimes', 'nullable', 'string', 'max:255'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function specs(Vehicle $vehicle): array
    {
        return $vehicle->specs()
            ->orderBy('category')
            ->orderBy('label')
            ->get()
            ->map(fn (VehicleSpec $spec): array => $this->payload($spec))
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(VehicleSpec $spec): array
    {
        return [
            'id' => $spec->id,
            'vehicle_id' => $spec->vehicle_id,
            'category' => $spec->category,
            'label' => $spec->label,
            'value' => $spec->value,
            'notes' => $spec->notes,
        ];
    }
}
