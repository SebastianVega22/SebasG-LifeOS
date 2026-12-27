<?php

namespace App\Services;

use App\Models\Vehicle;
use App\Models\VehicleCatalogModel;
use App\Models\VehicleCatalogSpec;
use App\Models\VehicleSpec;
use App\Support\CacheKeys;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class VehicleCatalogService
{
    /**
     * @param  array{brand?: string|null, q?: string|null, year?: int|null}  $filters
     * @return array<int, array<string, mixed>>
     */
    public function search(array $filters): array
    {
        $brand = isset($filters['brand']) ? trim((string) $filters['brand']) : null;
        $queryText = isset($filters['q']) ? trim((string) $filters['q']) : null;
        $year = isset($filters['year']) && $filters['year'] !== null ? (int) $filters['year'] : null;

        $query = VehicleCatalogModel::query()
            ->withCount(['specs', 'rules'])
            ->orderBy('brand')
            ->orderBy('model')
            ->orderBy('year_from');

        if ($brand !== null && $brand !== '') {
            $query->whereRaw('LOWER(brand) = ?', [mb_strtolower($brand)]);
        }

        if ($queryText !== null && $queryText !== '') {
            $like = '%'.mb_strtolower($queryText).'%';
            $query->where(function ($builder) use ($like): void {
                $builder->whereRaw('LOWER(brand) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(model) LIKE ?', [$like]);
            });
        }

        if ($year !== null) {
            $query->where('year_from', '<=', $year)->where('year_to', '>=', $year);
        }

        return $query->get()
            ->map(fn (VehicleCatalogModel $model): array => $this->summaryPayload($model))
            ->all();
    }

    /**
     * @return array<int, string>
     */
    public function brands(): array
    {
        return VehicleCatalogModel::query()
            ->orderBy('brand')
            ->distinct()
            ->pluck('brand')
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function detailPayload(VehicleCatalogModel $model): array
    {
        $model->loadMissing(['specs', 'rules']);

        return array_merge($this->summaryPayload($model), [
            'specs' => $model->specs
                ->map(fn (VehicleCatalogSpec $spec): array => [
                    'id' => $spec->id,
                    'category' => $spec->category,
                    'label' => $spec->label,
                    'recommended_value' => $spec->recommended_value,
                    'notes' => $spec->notes,
                ])
                ->values()
                ->all(),
            'rules' => $model->rules
                ->map(fn ($rule): array => [
                    'id' => $rule->id,
                    'title' => $rule->title,
                    'category' => $rule->category,
                    'interval_km' => $rule->interval_km,
                    'interval_months' => $rule->interval_months,
                ])
                ->values()
                ->all(),
        ]);
    }

    /**
     * Clone the catalog specs and rules into the user's vehicle profile.
     * Existing specs with the same label are updated only when $overwrite is true.
     *
     * @return array{specs: int, rules: int}
     */
    public function apply(Vehicle $vehicle, VehicleCatalogModel $model, bool $overwrite = false): array
    {
        $model->loadMissing(['specs', 'rules']);
        $now = Carbon::today();

        $counts = DB::transaction(function () use ($vehicle, $model, $overwrite, $now): array {
            $vehicle->forceFill(['catalog_model_id' => $model->id])->save();

            $existingSpecs = $vehicle->specs()->get()->keyBy(
                fn ($spec): string => mb_strtolower($spec->category.'|'.$spec->label),
            );

            $specCount = 0;

            foreach ($model->specs as $spec) {
                $key = mb_strtolower($spec->category.'|'.$spec->label);
                /** @var VehicleSpec|null $existing */
                $existing = $existingSpecs->get($key);

                if ($existing !== null) {
                    if ($overwrite) {
                        $existing->update([
                            'value' => $spec->recommended_value,
                            'notes' => $spec->notes,
                        ]);
                        $specCount++;
                    }

                    continue;
                }

                $vehicle->specs()->create([
                    'category' => $spec->category,
                    'label' => $spec->label,
                    'value' => $spec->recommended_value,
                    'notes' => $spec->notes,
                ]);
                $specCount++;
            }

            $existingTitles = $vehicle->maintenanceRules()->pluck('title')->map(
                fn (string $title): string => mb_strtolower($title),
            )->all();

            $ruleCount = 0;

            foreach ($model->rules as $rule) {
                if (in_array(mb_strtolower($rule->title), $existingTitles, true)) {
                    continue;
                }

                $vehicle->maintenanceRules()->create([
                    'title' => $rule->title,
                    'category' => $rule->category,
                    'interval_km' => $rule->interval_km,
                    'interval_months' => $rule->interval_months,
                    'last_done_odometer' => Money::normalize($vehicle->current_odometer),
                    'last_done_date' => $now->toDateString(),
                ]);
                $ruleCount++;
            }

            return ['specs' => $specCount, 'rules' => $ruleCount];
        });

        CacheKeys::forgetVehicle($vehicle->user_id, $vehicle->id);

        return $counts;
    }

    /**
     * @return array<string, mixed>
     */
    private function summaryPayload(VehicleCatalogModel $model): array
    {
        return [
            'id' => $model->id,
            'brand' => $model->brand,
            'model' => $model->model,
            'year_from' => $model->year_from,
            'year_to' => $model->year_to,
            'engine' => $model->engine,
            'engine_displacement' => $model->engine_displacement !== null ? (int) $model->engine_displacement : null,
            'fuel_type' => $model->fuel_type,
            'tank_capacity' => $model->tank_capacity !== null ? Money::normalize($model->tank_capacity) : null,
            'tank_capacity_liters' => $model->tank_capacity !== null ? Money::normalize($model->tank_capacity) : null,
            'tank_capacity_gallons' => $this->tankCapacityGallonsPayload($model),
            'specs_count' => $model->specs_count ?? $model->specs()->count(),
            'rules_count' => $model->rules_count ?? $model->rules()->count(),
        ];
    }

    private function tankCapacityGallonsPayload(VehicleCatalogModel $model): ?string
    {
        if ($model->tank_capacity_gallons !== null) {
            return rtrim(rtrim(Money::normalize($model->tank_capacity_gallons), '0'), '.');
        }

        if ($model->tank_capacity === null) {
            return null;
        }

        return number_format((float) $model->tank_capacity / 3.785411784, 1, '.', '');
    }

    /**
     * @param  Collection<int, VehicleCatalogModel>  $models
     * @return array<int, array<string, mixed>>
     */
    public function payloads(Collection $models): array
    {
        return $models->map(fn (VehicleCatalogModel $model): array => $this->summaryPayload($model))->all();
    }
}
