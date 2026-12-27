<?php

namespace App\Services;

use App\Models\MaintenanceLog;
use App\Models\Vehicle;
use App\Support\Money;
use Illuminate\Support\Carbon;

/**
 * "Antes de viajar": automatic alerts derived from the real history of the
 * vehicle plus a configurable visual inspection checklist.
 */
final class VehicleChecklistService
{
    public function __construct(
        private readonly MaintenanceScheduleService $schedule,
        private readonly VehicleDocumentService $documents,
        private readonly TireService $tires,
        private readonly PicoPlacaService $picoPlaca,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function generate(Vehicle $vehicle): array
    {
        $vehicle->loadMissing('user');
        $settings = $vehicle->user->settingsWithDefaults()['vehicle'] ?? [];
        $today = Carbon::today();
        $alerts = [];

        $pico = $this->picoPlaca->status($vehicle, $today->toDateString());

        if (($pico['configured'] ?? false) && ($pico['restricted'] ?? false)) {
            $hours = $pico['hours'] ?? ['start' => '06:00', 'end' => '20:30'];
            $alerts[] = [
                'type' => 'pico_placa',
                'severity' => 'warning',
                'icon' => '🚗',
                'message' => "Hoy aplica pico y placa en {$pico['city']['name']} entre {$hours['start']} y {$hours['end']}.",
                'reference_id' => null,
            ];
        }

        // Legal documents and extinguisher.
        foreach ($this->documents->statuses($vehicle) as $document) {
            if ($document['status'] === 'ok') {
                continue;
            }

            $label = $this->documentLabel($document['type']);
            $days = (int) $document['days_remaining'];

            if ($document['status'] === 'expired') {
                $alerts[] = [
                    'type' => 'document',
                    'severity' => 'danger',
                    'icon' => '🔴',
                    'message' => "{$label} vencido hace ".abs($days).' día(s).',
                    'reference_id' => $document['id'],
                ];
            } else {
                $alerts[] = [
                    'type' => 'document',
                    'severity' => 'warning',
                    'icon' => '🔴',
                    'message' => $days === 0
                        ? "{$label} vence hoy."
                        : "{$label} próximo a vencer en {$days} día(s).",
                    'reference_id' => $document['id'],
                ];
            }
        }

        // Maintenance traffic light.
        foreach ($this->schedule->statuses($vehicle) as $rule) {
            if ($rule['status'] === 'ok') {
                continue;
            }

            $detail = [];

            if ($rule['km_remaining'] !== null) {
                $detail[] = bccomp((string) $rule['km_remaining'], '0', 2) < 0
                    ? 'excedido por '.ltrim((string) $rule['km_remaining'], '-').' km'
                    : "faltan {$rule['km_remaining']} km";
            }

            if ($rule['days_remaining'] !== null) {
                $detail[] = $rule['days_remaining'] < 0
                    ? 'vencido hace '.abs((int) $rule['days_remaining']).' día(s)'
                    : "faltan {$rule['days_remaining']} día(s)";
            }

            $alerts[] = [
                'type' => 'maintenance',
                'severity' => $rule['status'] === 'overdue' ? 'danger' : 'warning',
                'icon' => $rule['status'] === 'overdue' ? '🔴' : '⚠️',
                'message' => "{$rule['title']}: ".implode(', ', $detail).'.',
                'reference_id' => $rule['id'],
            ];
        }

        // Engine oil level based on the last oil/filter service.
        $this->oilAlert($vehicle, $settings, $alerts);

        // Tire rotation.
        $tireStatus = $this->tires->status($vehicle);

        if ($tireStatus['rotation']['needs_rotation']) {
            $alerts[] = [
                'type' => 'tire_rotation',
                'severity' => 'warning',
                'icon' => '⚠️',
                'message' => "Llantas sin rotar hace {$tireStatus['rotation']['km_since']} km (intervalo {$tireStatus['rotation_interval_km']} km).",
                'reference_id' => $tireStatus['rotation']['baseline_id'],
            ];
        }

        $manualItems = collect($settings['checklist_items'] ?? [])
            ->map(fn ($item): string => trim((string) $item))
            ->filter(fn (string $item): bool => $item !== '')
            ->values()
            ->map(fn (string $label, int $index): array => [
                'key' => 'item_'.($index + 1),
                'label' => $label,
            ])
            ->all();

        $severityRank = ['danger' => 0, 'warning' => 1, 'info' => 2];
        usort($alerts, fn (array $a, array $b): int => ($severityRank[$a['severity']] ?? 9) <=> ($severityRank[$b['severity']] ?? 9));

        return [
            'date' => $today->toDateString(),
            'current_odometer' => Money::normalize($vehicle->current_odometer),
            'alerts' => $alerts,
            'manual_items' => $manualItems,
            'ready' => ! collect($alerts)->contains(fn (array $alert): bool => $alert['severity'] === 'danger'),
        ];
    }

    /**
     * @param  array<string, mixed>  $settings
     * @param  array<int, array<string, mixed>>  $alerts
     */
    private function oilAlert(Vehicle $vehicle, array $settings, array &$alerts): void
    {
        $lastOilChange = $vehicle->maintenanceLogs()
            ->where('category', 'oil_filters')
            ->orderByDesc('date')
            ->orderByDesc('odometer')
            ->orderByDesc('id')
            ->first();

        if (! $lastOilChange instanceof MaintenanceLog) {
            return;
        }

        $current = Money::normalize($vehicle->current_odometer);
        $lastOdometer = Money::normalize($lastOilChange->odometer);
        $kmSince = bcsub($current, $lastOdometer, 2);

        if (bccomp($kmSince, '0', 2) <= 0) {
            return;
        }

        $rule = $vehicle->maintenanceRules()->where('category', 'oil_filters')->orderBy('id')->first();
        $thresholdKm = $rule !== null && $rule->interval_km !== null
            ? bcmul((string) $rule->interval_km, '0.8', 2)
            : Money::normalize($settings['checklist_oil_km'] ?? 5000);

        if (bccomp($kmSince, $thresholdKm, 2) < 0) {
            return;
        }

        $alerts[] = [
            'type' => 'oil_level',
            'severity' => 'warning',
            'icon' => '⚠️',
            'message' => "Revisar nivel de aceite (llevas {$kmSince} km desde el último cambio).",
            'reference_id' => $lastOilChange->id,
        ];
    }

    private function documentLabel(string $type): string
    {
        return match ($type) {
            'soat' => 'SOAT',
            'rtm' => 'RTM',
            'tax' => 'Impuesto vehicular',
            'insurance' => 'Póliza todo riesgo',
            'extinguisher' => 'Extintor / kit de carretera',
            default => $type,
        };
    }
}
