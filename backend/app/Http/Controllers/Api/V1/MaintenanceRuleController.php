<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\MaintenanceRule;
use App\Models\Vehicle;
use App\Services\MaintenanceScheduleService;
use App\Support\CacheKeys;
use App\Support\Money;
use App\Support\VehiclePayload;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class MaintenanceRuleController extends Controller
{
    public function __construct(
        private readonly MaintenanceScheduleService $schedule,
    ) {}

    public function index(Request $request, int $vehicleId): JsonResponse
    {
        $vehicle = $this->vehicle($request, $vehicleId);

        return response()->json(['data' => $this->schedule->statuses($vehicle)]);
    }

    public function store(Request $request, int $vehicleId): JsonResponse
    {
        $vehicle = $this->vehicle($request, $vehicleId);
        $data = $request->validate($this->rules($request, partial: false));

        $this->assertHasTrigger($data['interval_km'] ?? null, $data['interval_months'] ?? null);

        $rule = $vehicle->maintenanceRules()->create([
            'title' => $data['title'],
            'category' => $data['category'] ?? null,
            'interval_km' => $data['interval_km'] ?? null,
            'interval_months' => $data['interval_months'] ?? null,
            'last_done_odometer' => Money::normalize($data['last_done_odometer'] ?? $vehicle->current_odometer),
            'last_done_date' => $data['last_done_date'] ?? Carbon::today()->toDateString(),
        ]);

        CacheKeys::forgetVehicle($request->user()->id, $vehicle->id);

        return response()->json(['data' => VehiclePayload::rule($rule)], 201);
    }

    public function update(Request $request, int $vehicleId, int $ruleId): JsonResponse
    {
        $vehicle = $this->vehicle($request, $vehicleId);
        $rule = $vehicle->maintenanceRules()->findOrFail($ruleId);
        $data = $request->validate($this->rules($request, partial: true));

        $intervalKm = array_key_exists('interval_km', $data) ? $data['interval_km'] : $rule->interval_km;
        $intervalMonths = array_key_exists('interval_months', $data) ? $data['interval_months'] : $rule->interval_months;
        $this->assertHasTrigger($intervalKm, $intervalMonths);

        $attributes = collect($data)->except(['manual_odometer_correction'])->all();

        if (array_key_exists('last_done_odometer', $attributes) && $attributes['last_done_odometer'] !== null) {
            $attributes['last_done_odometer'] = Money::normalize($attributes['last_done_odometer']);
        }

        $rule->update($attributes);

        CacheKeys::forgetVehicle($request->user()->id, $vehicle->id);

        return response()->json(['data' => VehiclePayload::rule($rule->refresh())]);
    }

    public function destroy(Request $request, int $vehicleId, int $ruleId): JsonResponse|Response
    {
        $vehicle = $this->vehicle($request, $vehicleId);
        $rule = $vehicle->maintenanceRules()->findOrFail($ruleId);

        $rule->delete();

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
        $categories = $request->user()->settingsWithDefaults()['vehicle']['maintenance_categories'] ?? ['other'];

        return [
            'title' => [$required, 'string', 'max:150'],
            'category' => ['sometimes', 'nullable', Rule::in($categories)],
            'interval_km' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:10000000'],
            'interval_months' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1200'],
            'last_done_odometer' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:9999999999'],
            'last_done_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'manual_odometer_correction' => ['sometimes', 'boolean'],
        ];
    }

    private function assertHasTrigger(mixed $intervalKm, mixed $intervalMonths): void
    {
        if ($intervalKm === null && $intervalMonths === null) {
            throw ValidationException::withMessages([
                'interval_km' => 'Set at least one interval: kilometres or months.',
            ]);
        }
    }
}
