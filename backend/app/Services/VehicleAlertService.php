<?php

namespace App\Services;

use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleDocument;
use App\Notifications\VehicleAlertNotification;
use App\Support\CacheKeys;
use App\Support\Money;
use App\Support\SafeLogger;
use Illuminate\Support\Carbon;

/**
 * Generates vehicle alerts delivered in-app, by email (Resend) and by Telegram
 * for linked users.
 */
final class VehicleAlertService
{
    public function __construct(
        private readonly MaintenanceScheduleService $schedule,
        private readonly FuelConsumptionService $consumption,
        private readonly TireService $tires,
        private readonly TelegramBotService $telegram,
        private readonly PicoPlacaService $picoPlaca,
    ) {}

    public function scanAll(): int
    {
        $created = 0;

        Vehicle::query()->with('user')->chunkById(100, function ($vehicles) use (&$created): void {
            foreach ($vehicles as $vehicle) {
                $created += $this->scanVehicle($vehicle);
            }
        });

        return $created;
    }

    public function scanVehicle(Vehicle $vehicle): int
    {
        $vehicle->loadMissing('user');
        $created = 0;

        $created += $this->scanPicoPlaca($vehicle);
        $created += $this->scanDocuments($vehicle);
        $created += $this->scanMaintenance($vehicle);
        $created += $this->scanConsumptionAnomaly($vehicle);
        $created += $this->scanTireRotation($vehicle);
        $created += $this->scanOdometerReminder($vehicle);
        $created += $this->scanMonthlySummary($vehicle);

        if ($created > 0) {
            CacheKeys::forgetVehicle($vehicle->user_id, $vehicle->id);
        }

        return $created;
    }

    private function scanPicoPlaca(Vehicle $vehicle): int
    {
        $vehicle->loadMissing('user', 'picoPlacaCity');
        $status = $this->picoPlaca->status($vehicle);

        if (! ($status['configured'] ?? false) || ! ($status['restricted'] ?? false)) {
            return 0;
        }

        $date = (string) $status['date'];
        $city = (string) ($status['city']['name'] ?? 'la ciudad configurada');
        $hours = $status['hours'] ?? ['start' => '06:00', 'end' => '20:30'];
        $fingerprint = "pico_placa:{$vehicle->id}:{$date}";

        return $this->createAlert(
            $vehicle,
            $fingerprint,
            'pico_placa',
            'warning',
            "Pico y placa · {$vehicle->brand} {$vehicle->model}",
            "Hoy aplica pico y placa en {$city} entre {$hours['start']} y {$hours['end']}.",
        );
    }

    private function scanDocuments(Vehicle $vehicle): int
    {
        $vehicle->loadMissing('user');
        $settings = $vehicle->user->settingsWithDefaults()['vehicle'] ?? [];
        $warningDays = collect($settings['document_warning_days'] ?? [30, 15, 7])
            ->map(fn ($day): int => (int) $day)
            ->push(0)
            ->unique()
            ->sort()
            ->values();
        $today = Carbon::today();
        $created = 0;

        foreach ($vehicle->documents()->orderBy('expiry_date')->get() as $document) {
            /** @var VehicleDocument $document */
            $days = $this->daysUntil($document->expiry_date, $today);
            $threshold = $days < 0
                ? 0
                : $warningDays->first(fn (int $warning): bool => $days <= $warning);

            if ($threshold === null) {
                continue;
            }

            $fingerprint = "document:{$document->id}:{$threshold}:{$document->expiry_date->toDateString()}";

            if ($days < 0) {
                $message = "El documento {$this->documentLabel($document->type)} venció hace ".abs($days).' día(s).';
                $severity = 'danger';
            } elseif ($days === 0) {
                $message = "El documento {$this->documentLabel($document->type)} vence hoy.";
                $severity = 'danger';
            } else {
                $message = "El documento {$this->documentLabel($document->type)} vence en {$days} día(s).";
                $severity = 'warning';
            }

            $created += $this->createAlert(
                $vehicle,
                $fingerprint,
                'legal_expiry',
                $severity,
                "Vencimiento legal · {$vehicle->brand} {$vehicle->model}",
                $message,
            );
        }

        return $created;
    }

    private function scanMaintenance(Vehicle $vehicle): int
    {
        $created = 0;

        foreach ($this->schedule->statuses($vehicle) as $rule) {
            if ($rule['status'] === 'ok') {
                continue;
            }

            $fingerprint = "maintenance:{$rule['id']}:{$rule['status']}:{$rule['next_due_odometer']}:{$rule['next_due_date']}";
            $isOverdue = $rule['status'] === 'overdue';
            $parts = [];

            if ($rule['km_remaining'] !== null) {
                $parts[] = bccomp((string) $rule['km_remaining'], '0', 2) < 0
                    ? 'excedido por '.ltrim((string) $rule['km_remaining'], '-').' km'
                    : "faltan {$rule['km_remaining']} km";
            }

            if ($rule['days_remaining'] !== null) {
                $parts[] = $rule['days_remaining'] < 0
                    ? 'vencido hace '.abs((int) $rule['days_remaining']).' día(s)'
                    : "faltan {$rule['days_remaining']} día(s)";
            }

            $message = trim(($isOverdue ? 'Mantenimiento vencido: ' : 'Mantenimiento próximo: ').$rule['title'].'. '.implode(', ', $parts));

            $created += $this->createAlert(
                $vehicle,
                $fingerprint,
                'maintenance_due',
                $isOverdue ? 'danger' : 'warning',
                "Mantenimiento · {$vehicle->brand} {$vehicle->model}",
                $message,
            );
        }

        return $created;
    }

    private function scanConsumptionAnomaly(Vehicle $vehicle): int
    {
        $metrics = $this->consumption->metrics($vehicle);
        $segments = $metrics['segments'];

        if (count($segments) < 2) {
            return 0;
        }

        $latest = $segments[count($segments) - 1];
        $previous = array_slice($segments, 0, -1);
        $previousDistance = '0.00';
        $previousVolume = '0.000';

        foreach ($previous as $segment) {
            $previousDistance = bcadd($previousDistance, (string) $segment['distance'], 2);
            $previousVolume = bcadd($previousVolume, (string) $segment['volume'], 3);
        }

        if (bccomp($previousVolume, '0', 3) <= 0 || bccomp($previousDistance, '0', 2) <= 0) {
            return 0;
        }

        $settings = $vehicle->user->settingsWithDefaults()['vehicle'] ?? [];
        $anomalyPct = (float) ($settings['consumption_anomaly_pct'] ?? 20);
        $previousAverage = bcdiv($previousDistance, $previousVolume, 4);
        $threshold = bcmul($previousAverage, (string) (1 - $anomalyPct / 100), 4);

        if (bccomp((string) $latest['efficiency'], $threshold, 2) >= 0) {
            return 0;
        }

        $fingerprint = "consumption_anomaly:{$vehicle->id}:{$latest['to_date']}:{$latest['to_odometer']}:{$latest['efficiency']}";
        $dropPct = round((1 - ((float) $latest['efficiency'] / (float) $previousAverage)) * 100, 1);

        return $this->createAlert(
            $vehicle,
            $fingerprint,
            'consumption_anomaly',
            'warning',
            "Consumo anómalo · {$vehicle->brand} {$vehicle->model}",
            "Tu rendimiento bajó {$dropPct}% en el último tramo: {$latest['efficiency']} {$metrics['efficiency_unit']}.",
        );
    }

    private function scanTireRotation(Vehicle $vehicle): int
    {
        $status = $this->tires->status($vehicle);

        if (! $status['rotation']['needs_rotation'] || $status['rotation']['baseline_id'] === null) {
            return 0;
        }

        $baselineId = $status['rotation']['baseline_id'];
        $baselineOdometer = $status['rotation']['baseline_odometer'];
        $interval = $status['rotation_interval_km'];
        $fingerprint = "tire_rotation:{$vehicle->id}:{$baselineId}:{$baselineOdometer}:{$interval}";

        return $this->createAlert(
            $vehicle,
            $fingerprint,
            'tire_rotation',
            'warning',
            "Rotación de llantas · {$vehicle->brand} {$vehicle->model}",
            "Toca rotar las llantas: llevas {$status['rotation']['km_since']} km desde el último servicio (intervalo {$interval} km).",
        );
    }

    private function scanOdometerReminder(Vehicle $vehicle): int
    {
        $settings = $vehicle->user->settingsWithDefaults()['vehicle'] ?? [];
        $reminderDays = (int) ($settings['odometer_reminder_days'] ?? 15);
        $today = Carbon::today();

        $lastFuel = $vehicle->fuelLogs()->max('date');
        $lastMaintenance = $vehicle->maintenanceLogs()->max('date');
        $dates = array_values(array_filter([$lastFuel, $lastMaintenance], fn ($date): bool => $date !== null && $date !== ''));

        if ($dates === []) {
            return 0;
        }

        sort($dates);
        $lastDate = Carbon::parse((string) end($dates))->startOfDay();
        $daysSince = $lastDate->greaterThan($today) ? 0 : (int) $lastDate->diffInDays($today);

        if ($daysSince < $reminderDays) {
            return 0;
        }

        $fingerprint = "odometer_reminder:{$vehicle->id}:{$lastDate->toDateString()}";

        return $this->createAlert(
            $vehicle,
            $fingerprint,
            'odometer_reminder',
            'info',
            "Recordatorio de odómetro · {$vehicle->brand} {$vehicle->model}",
            "Llevas {$daysSince} día(s) sin registrar una tanqueada o mantenimiento.",
        );
    }

    private function scanMonthlySummary(Vehicle $vehicle): int
    {
        $now = Carbon::today();

        if ($now->day !== 1) {
            return 0;
        }

        $start = $now->copy()->subMonthNoOverflow()->startOfMonth()->toDateString();
        $end = $now->copy()->subMonthNoOverflow()->endOfMonth()->toDateString();

        $fuelLogs = $vehicle->fuelLogs()->whereBetween('date', [$start, $end])->get();
        $maintenanceLogs = $vehicle->maintenanceLogs()->whereBetween('date', [$start, $end])->get();

        if ($fuelLogs->isEmpty() && $maintenanceLogs->isEmpty()) {
            return 0;
        }

        $fuelCost = Money::sum($fuelLogs->pluck('total_cost'));
        $maintenanceCost = Money::sum($maintenanceLogs->pluck('total_cost'));
        $period = $now->copy()->subMonthNoOverflow()->format('Y-m');
        $fingerprint = "monthly_summary:{$vehicle->id}:{$period}";

        return $this->createAlert(
            $vehicle,
            $fingerprint,
            'monthly_summary',
            'info',
            "Resumen mensual · {$vehicle->brand} {$vehicle->model}",
            "Periodo {$period}: combustible ".Money::normalize($fuelCost).' en '.$fuelLogs->count().' tanqueada(s), mantenimiento '.Money::normalize($maintenanceCost).' en '.$maintenanceLogs->count().' registro(s).',
        );
    }

    private function createAlert(
        Vehicle $vehicle,
        string $fingerprint,
        string $type,
        string $severity,
        string $title,
        string $message,
    ): int {
        $user = $vehicle->user;

        if ($user === null) {
            return 0;
        }

        $exists = $user->notifications()
            ->where('data->fingerprint', $fingerprint)
            ->exists();

        if ($exists) {
            return 0;
        }

        $user->notify(new VehicleAlertNotification([
            'fingerprint' => $fingerprint,
            'type' => $type,
            'severity' => $severity,
            'title' => $title,
            'message' => $message,
            'vehicle_id' => $vehicle->id,
            'vehicle_label' => trim("{$vehicle->brand} {$vehicle->model} {$vehicle->plate}"),
        ]));

        $this->sendTelegramAlert($user, $vehicle, $title, $message);

        return 1;
    }

    private function sendTelegramAlert(User $user, Vehicle $vehicle, string $title, string $message): void
    {
        $chatId = trim((string) ($user->telegram_chat_id ?? ''));

        if ($chatId === '' || ! $this->telegram->configured()) {
            return;
        }

        try {
            $this->telegram->sendMessage(
                $chatId,
                "🚗 VeyraLife Auto · {$vehicle->plate}\n*{$title}*\n{$message}",
            );
        } catch (\Throwable $exception) {
            SafeLogger::warning('Telegram vehicle alert failed', [
                'user_id' => $user->id,
                'vehicle_id' => $vehicle->id,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    private function daysUntil(Carbon $date, Carbon $today): int
    {
        $target = $date->copy()->startOfDay();

        if ($target->greaterThanOrEqualTo($today)) {
            return (int) $today->diffInDays($target);
        }

        return -(int) $target->diffInDays($today);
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
