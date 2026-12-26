<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Investment;
use App\Models\User;
use App\Services\InvestmentCalculationService;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

class InvestmentController extends Controller
{
    public function __construct(
        private readonly InvestmentCalculationService $calculator,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $investments = $user->investments()->orderBy('id')->get();

        $rows = $investments
            ->map(fn (Investment $investment): array => $this->payload($investment))
            ->all();

        $calculations = array_map(fn (array $row): array => $row['calculations'], $rows);
        $invested = Money::sum(array_column($calculations, 'invested'));
        $currentValue = Money::sum(array_column($calculations, 'current_value'));
        $annualReturn = Money::sum(array_column($calculations, 'annual_return_amount'));
        $gain = Money::subtract($currentValue, $invested);
        $annualPct = bccomp($currentValue, '0', 2) > 0
            ? round((float) bcdiv($annualReturn, $currentValue, 8) * 100, 2)
            : 0.0;

        return response()->json([
            'data' => $rows,
            'meta' => [
                'currency' => $user->settingsWithDefaults()['currency'],
                'count' => count($rows),
                'invested' => $invested,
                'current_value' => $currentValue,
                'unrealized_gain' => $gain,
                'annual_return_amount' => $annualReturn,
                'annual_return_pct' => $annualPct,
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();

        $data = $request->validate($this->rules());
        $attributes = $this->attributes((string) $data['type'], $data);

        $investment = $user->investments()->create($attributes);

        return response()->json(['data' => $this->payload($investment)], 201);
    }

    public function update(Request $request, int $investmentId): JsonResponse
    {
        $user = $request->user();
        $investment = $user->investments()->findOrFail($investmentId);

        $data = $request->validate($this->rules(partial: true, type: $investment->type));
        $attributes = $this->attributes($investment->type, $data, $investment);

        $investment->update($attributes);

        return response()->json(['data' => $this->payload($investment->refresh())]);
    }

    public function destroy(Request $request, int $investmentId): Response
    {
        $user = $request->user();
        $investment = $user->investments()->findOrFail($investmentId);

        $investment->delete();

        return response()->noContent();
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(Investment $investment): array
    {
        return [
            'id' => $investment->id,
            'name' => $investment->name,
            'type' => $investment->type,
            'principal' => $investment->principal === null ? null : Money::normalize($investment->principal),
            'annual_rate' => $investment->annual_rate === null ? null : (string) $investment->annual_rate,
            'term_months' => $investment->term_months,
            'quantity' => $investment->quantity === null ? null : (string) $investment->quantity,
            'purchase_price' => $investment->purchase_price === null ? null : Money::normalize($investment->purchase_price),
            'current_price' => $investment->current_price === null ? null : Money::normalize($investment->current_price),
            'annual_dividend' => $investment->annual_dividend === null ? null : Money::normalize($investment->annual_dividend),
            'expected_growth_rate' => $investment->expected_growth_rate === null ? null : (string) $investment->expected_growth_rate,
            'expected_return_rate' => $investment->expected_return_rate === null ? null : (string) $investment->expected_return_rate,
            'expense_ratio' => $investment->expense_ratio === null ? null : (string) $investment->expense_ratio,
            'target_amount' => $investment->target_amount === null ? null : Money::normalize($investment->target_amount),
            'start_date' => $investment->start_date?->toDateString(),
            'notes' => $investment->notes,
            'calculations' => $this->calculator->calculate($investment),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(bool $partial = false, ?string $type = null): array
    {
        $required = $partial ? 'sometimes' : 'required';
        $typeRule = $partial && $type !== null ? 'sometimes' : 'required';
        $requiredForType = function (string $requiredType) use ($partial, $type): string {
            if ($partial) {
                return 'sometimes';
            }

            return $type === $requiredType ? 'required' : 'required_if:type,'.$requiredType;
        };

        return [
            'name' => [$required, 'string', 'max:255'],
            'type' => [$typeRule, 'in:cdt,stocks,etf'],
            'start_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'target_amount' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:9999999999999'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'principal' => [$requiredForType('cdt'), 'nullable', 'numeric', 'gt:0', 'max:9999999999999'],
            'annual_rate' => [$requiredForType('cdt'), 'nullable', 'numeric', 'between:0,100'],
            'term_months' => ['sometimes', 'nullable', 'integer', 'between:1,600'],
            'quantity' => [$requiredForType('stocks'), 'nullable', 'numeric', 'gt:0', 'max:999999999'],
            'units' => [$requiredForType('etf'), 'nullable', 'numeric', 'gt:0', 'max:999999999'],
            'purchase_price' => [
                $partial ? 'sometimes' : 'required_if:type,stocks,etf',
                'nullable',
                'numeric',
                'gt:0',
                'max:9999999999999',
            ],
            'current_price' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:9999999999999'],
            'annual_dividend' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:9999999999999'],
            'expected_growth_rate' => ['sometimes', 'nullable', 'numeric', 'between:0,100'],
            'expected_return_rate' => [$requiredForType('etf'), 'nullable', 'numeric', 'between:0,100'],
            'expense_ratio' => ['sometimes', 'nullable', 'numeric', 'between:0,100'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function attributes(string $type, array $data, ?Investment $existing = null): array
    {
        if (! in_array($type, ['cdt', 'stocks', 'etf'], true)) {
            throw ValidationException::withMessages(['type' => 'Invalid investment type.']);
        }

        $attributes = [
            'name' => trim((string) ($data['name'] ?? $existing?->name ?? '')),
            'type' => $type,
            'start_date' => $data['start_date'] ?? $existing?->start_date?->toDateString() ?? now()->toDateString(),
            'target_amount' => array_key_exists('target_amount', $data)
                ? ($data['target_amount'] === null ? null : Money::normalize($data['target_amount']))
                : $existing?->target_amount,
            'notes' => array_key_exists('notes', $data) ? $data['notes'] : $existing?->notes,
            'principal' => null,
            'annual_rate' => null,
            'term_months' => null,
            'quantity' => null,
            'purchase_price' => null,
            'current_price' => null,
            'annual_dividend' => null,
            'expected_growth_rate' => null,
            'expected_return_rate' => null,
            'expense_ratio' => null,
        ];

        if ($type === 'cdt') {
            $attributes['principal'] = Money::normalize($data['principal'] ?? $existing?->principal);
            $attributes['annual_rate'] = $this->decimal($data['annual_rate'] ?? $existing?->annual_rate, 4);
            $attributes['term_months'] = $data['term_months'] ?? $existing?->term_months ?? 12;
        } elseif ($type === 'stocks') {
            $attributes['quantity'] = $this->quantity($data['quantity'] ?? $existing?->quantity);
            $attributes['purchase_price'] = Money::normalize($data['purchase_price'] ?? $existing?->purchase_price);
            $attributes['current_price'] = array_key_exists('current_price', $data)
                ? ($data['current_price'] === null ? null : Money::normalize($data['current_price']))
                : $existing?->current_price;
            $attributes['annual_dividend'] = $this->moneyOrZero($data['annual_dividend'] ?? $existing?->annual_dividend);
            $attributes['expected_growth_rate'] = $this->decimal($data['expected_growth_rate'] ?? $existing?->expected_growth_rate, 4);
        } else {
            $attributes['quantity'] = $this->quantity($data['units'] ?? $existing?->quantity);
            $attributes['purchase_price'] = Money::normalize($data['purchase_price'] ?? $existing?->purchase_price);
            $attributes['current_price'] = array_key_exists('current_price', $data)
                ? ($data['current_price'] === null ? null : Money::normalize($data['current_price']))
                : $existing?->current_price;
            $attributes['expected_return_rate'] = $this->decimal($data['expected_return_rate'] ?? $existing?->expected_return_rate, 4);
            $attributes['expense_ratio'] = $this->decimal($data['expense_ratio'] ?? $existing?->expense_ratio, 4);
        }

        return $attributes;
    }

    private function decimal(mixed $value, int $scale): string
    {
        if ($value === null || $value === '' || ! is_numeric($value)) {
            return bcadd('0', '0', $scale);
        }

        return bcadd((string) $value, '0', $scale);
    }

    private function quantity(mixed $value): string
    {
        if ($value === null || $value === '' || ! is_numeric($value)) {
            return '0.000000';
        }

        return bcadd((string) $value, '0', 6);
    }

    private function moneyOrZero(mixed $value): string
    {
        return Money::normalize($value);
    }
}
