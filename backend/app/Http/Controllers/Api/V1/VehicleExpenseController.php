<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Vehicle;
use App\Models\VehicleExpense;
use App\Services\VehicleExpenseService;
use App\Support\CacheKeys;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

class VehicleExpenseController extends Controller
{
    public function __construct(
        private readonly VehicleExpenseService $expenses,
    ) {}

    public function index(Request $request, int $vehicleId): JsonResponse
    {
        $vehicle = $this->vehicle($request, $vehicleId);

        $expenses = $vehicle->expenses()
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->get();

        return response()->json([
            'data' => [
                'expenses' => $expenses
                    ->map(fn (VehicleExpense $expense): array => $this->expenses->payload($expense))
                    ->all(),
                'total' => Money::sum($expenses->pluck('amount')),
            ],
        ]);
    }

    public function store(Request $request, int $vehicleId): JsonResponse
    {
        $vehicle = $this->vehicle($request, $vehicleId);
        $data = $request->validate($this->rules($request, partial: false));

        $expense = $vehicle->expenses()->create($this->attributes($data));

        CacheKeys::forgetVehicle($request->user()->id, $vehicle->id);

        return response()->json(['data' => $this->expenses->payload($expense)], 201);
    }

    public function update(Request $request, int $vehicleId, int $expenseId): JsonResponse
    {
        $vehicle = $this->vehicle($request, $vehicleId);
        $expense = $vehicle->expenses()->findOrFail($expenseId);
        $data = $request->validate($this->rules($request, partial: true));

        $expense->update($this->attributes($data, $expense));

        CacheKeys::forgetVehicle($request->user()->id, $vehicle->id);

        return response()->json(['data' => $this->expenses->payload($expense->refresh())]);
    }

    public function destroy(Request $request, int $vehicleId, int $expenseId): JsonResponse|Response
    {
        $vehicle = $this->vehicle($request, $vehicleId);
        $expense = $vehicle->expenses()->findOrFail($expenseId);

        $expense->delete();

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
        $categories = $request->user()->settingsWithDefaults()['vehicle']['expense_categories']
            ?? ['tolls', 'parking', 'car_wash', 'accessories', 'fines', 'insurance', 'tax', 'other'];

        return [
            'category' => [$required, 'string', Rule::in($categories)],
            'description' => [$required, 'string', 'max:150'],
            'date' => [$required, 'date_format:Y-m-d'],
            'amount' => [$required, 'numeric', 'min:0', 'max:9999999999'],
            'odometer' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:9999999999'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function attributes(array $data, ?VehicleExpense $existing = null): array
    {
        return [
            'category' => $data['category'] ?? $existing?->category,
            'description' => $data['description'] ?? $existing?->description,
            'date' => $data['date'] ?? $existing?->date?->toDateString(),
            'amount' => Money::normalize($data['amount'] ?? $existing?->amount ?? 0),
            'odometer' => array_key_exists('odometer', $data)
                ? ($data['odometer'] === null ? null : Money::normalize($data['odometer']))
                : $existing?->odometer,
            'notes' => array_key_exists('notes', $data) ? $data['notes'] : $existing?->notes,
        ];
    }
}
