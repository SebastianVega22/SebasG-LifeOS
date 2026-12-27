<?php

namespace App\Services;

use App\Models\PicoPlacaCity;
use App\Models\Vehicle;
use Illuminate\Support\Carbon;

final class PicoPlacaService
{
    /**
     * @return array<string, mixed>
     */
    public function status(Vehicle $vehicle, ?string $date = null): array
    {
        $vehicle->loadMissing('picoPlacaCity');
        $city = $vehicle->picoPlacaCity;

        if ($city === null && filled($vehicle->city_pico_placa)) {
            $city = PicoPlacaCity::query()
                ->where('is_active', true)
                ->whereRaw('LOWER(name) = ?', [mb_strtolower(trim((string) $vehicle->city_pico_placa))])
                ->first();
        }

        if ($city === null) {
            return [
                'configured' => false,
                'city' => null,
                'date' => $date ?? Carbon::today()->toDateString(),
                'restricted' => false,
                'currently_restricted' => false,
                'message' => 'Selecciona la ciudad de pico y placa del vehículo para consultar la restricción.',
                'next_restriction' => null,
                'source_url' => null,
                'verified_at' => null,
            ];
        }

        $timezone = $city->timezone ?: 'America/Bogota';
        $target = $date !== null
            ? Carbon::createFromFormat('Y-m-d', $date, $timezone)->startOfDay()
            : Carbon::now($timezone)->startOfDay();
        $now = Carbon::now($timezone);
        $weekday = (string) $target->dayOfWeek; // 0 = Sunday
        $digitsByDay = $city->digits_by_weekday ?? [];
        $digitsToday = array_map('intval', (array) ($digitsByDay[$weekday] ?? []));
        $lastDigit = (int) ($vehicle->plate_last_digit ?? -1);
        $holidays = array_map(static fn ($item): string => (string) $item, (array) ($city->holidays ?? []));
        $isHoliday = in_array($target->toDateString(), $holidays, true);
        $hours = $city->active_hours ?? ['start' => '06:00', 'end' => '20:30'];
        $start = (string) ($hours['start'] ?? '06:00');
        $end = (string) ($hours['end'] ?? '20:30');
        $restrictedDate = ! $isHoliday && in_array($lastDigit, $digitsToday, true);
        $withinHours = $this->withinHours($now, $start, $end);
        $isToday = $target->isSameDay($now->copy()->startOfDay());
        $currentlyRestricted = $restrictedDate && $withinHours && $isToday;
        $nextRestriction = $this->nextRestriction($city, $vehicle, $target, $target->copy()->addDays(21));

        return [
            'configured' => true,
            'city' => [
                'id' => $city->id,
                'name' => $city->name,
                'slug' => $city->slug,
                'department' => $city->department,
                'timezone' => $timezone,
            ],
            'date' => $target->toDateString(),
            'weekday' => $target->dayOfWeekIso,
            'last_digit' => $lastDigit,
            'restricted_digits_today' => $digitsToday,
            'hours' => ['start' => $start, 'end' => $end],
            'is_holiday' => $isHoliday,
            'restricted' => $restrictedDate,
            'currently_restricted' => $currentlyRestricted,
            'within_hours' => $withinHours,
            'message' => $this->message($restrictedDate, $isHoliday, $currentlyRestricted, $isToday, $start, $end, $nextRestriction, $target->toDateString()),
            'next_restriction' => $nextRestriction,
            'source_url' => $city->source_url,
            'verified_at' => $city->verified_at?->toIso8601String(),
            'disclaimer' => 'Información orientativa sujeta a cambios de la autoridad de movilidad. Verifica siempre la norma vigente.',
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function nextRestriction(PicoPlacaCity $city, Vehicle $vehicle, Carbon $from, Carbon $until): ?array
    {
        $digitsByDay = $city->digits_by_weekday ?? [];
        $holidays = array_map(static fn ($item): string => (string) $item, (array) ($city->holidays ?? []));
        $hours = $city->active_hours ?? [];
        $start = (string) ($hours['start'] ?? '06:00');
        $end = (string) ($hours['end'] ?? '20:30');
        $lastDigit = (int) ($vehicle->plate_last_digit ?? -1);

        for ($cursor = $from->copy()->addDay(); $cursor->lte($until); $cursor->addDay()) {
            if (in_array($cursor->toDateString(), $holidays, true)) {
                continue;
            }

            $digits = array_map('intval', (array) ($digitsByDay[(string) $cursor->dayOfWeek] ?? []));

            if (in_array($lastDigit, $digits, true)) {
                return [
                    'date' => $cursor->toDateString(),
                    'weekday' => $cursor->dayOfWeekIso,
                    'start' => $start,
                    'end' => $end,
                ];
            }
        }

        return null;
    }

    private function withinHours(Carbon $now, string $start, string $end): bool
    {
        $current = $now->format('H:i');
        $start = substr($start, 0, 5);
        $end = substr($end, 0, 5);

        return $current >= $start && $current <= $end;
    }

    /**
     * @param  array<string, mixed>|null  $next
     */
    private function message(
        bool $restricted,
        bool $holiday,
        bool $currentlyRestricted,
        bool $isToday,
        string $start,
        string $end,
        ?array $next,
        string $targetDate,
    ): string {
        if ($holiday) {
            return 'Ese día es festivo: no aplica pico y placa.';
        }

        if ($restricted && $isToday && $currentlyRestricted) {
            return "Hoy tienes pico y placa entre {$start} y {$end}.";
        }

        if ($restricted && $isToday) {
            return "Hoy aplica pico y placa para tu placa, pero estás fuera del horario ({$start}–{$end}).";
        }

        if ($restricted) {
            return "El {$targetDate} aplica pico y placa para tu placa ({$start}–{$end}).";
        }

        if ($next !== null) {
            return 'No tienes pico y placa ese día. Próxima restricción: '.$next['date']." ({$next['start']}–{$next['end']}).";
        }

        return 'No se encontró una próxima restricción en los siguientes 21 días.';
    }
}
