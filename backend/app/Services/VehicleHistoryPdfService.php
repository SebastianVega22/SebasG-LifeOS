<?php

namespace App\Services;

use App\Models\MaintenanceItem;
use App\Models\MaintenanceLog;
use App\Models\TireLog;
use App\Models\Vehicle;
use App\Models\VehicleExpense;
use App\Models\VehicleSpec;
use App\Support\Money;
use App\Support\PdfWriter;
use Illuminate\Support\Carbon;

/**
 * "Hoja de Vida del Vehículo" PDF: consolidates vehicle data, specs, legal
 * documents, chronological maintenance with parts, tires and attachments.
 */
final class VehicleHistoryPdfService
{
    public function __construct(
        private readonly FuelConsumptionService $consumption,
        private readonly MaintenanceScheduleService $schedule,
        private readonly VehicleDocumentService $documents,
        private readonly TireService $tires,
    ) {}

    public function generate(Vehicle $vehicle): string
    {
        $vehicle->loadMissing('user');
        $settings = $vehicle->user->settingsWithDefaults();
        $currency = (string) ($settings['currency'] ?? 'COP');
        $metrics = $this->consumption->metrics($vehicle);
        $ruleStatuses = $this->schedule->statuses($vehicle);
        $documents = $this->documents->statuses($vehicle);
        $tireStatus = $this->tires->status($vehicle);

        $pdf = new PdfWriter("Hoja de Vida - {$vehicle->plate}");
        $plate = $vehicle->plate;
        $label = trim("{$vehicle->brand} {$vehicle->model} {$vehicle->year}");

        $pdf->heading('HOJA DE VIDA DEL VEHÍCULO');
        $pdf->paragraph($label.' · Placa '.$plate, 12, true);
        $pdf->paragraph('Generado el '.Carbon::now()->format('d/m/Y H:i').' desde VeyraLife Auto.', 8.5);
        $pdf->spacer(2);

        $pdf->heading('1. Datos del vehículo');
        $pdf->keyValueGrid([
            ['Marca', $vehicle->brand],
            ['Modelo', $vehicle->model],
            ['Año', (string) $vehicle->year],
            ['Placa', $plate],
            ['VIN / Chasis', $vehicle->vin ?? '—'],
            ['Número de motor', $vehicle->engine_number ?? '—'],
            ['Cilindraje', $vehicle->engine_displacement !== null ? $vehicle->engine_displacement.' cc' : '—'],
            ['Combustible', $this->fuelLabel($vehicle->fuel_type)],
            ['Capacidad del tanque', $vehicle->tank_capacity !== null ? $vehicle->tank_capacity.' '.$this->volumeLabel($vehicle->volume_unit) : '—'],
            ['Odómetro actual', Money::normalize($vehicle->current_odometer).' km'],
            ['Ciudad pico y placa', $vehicle->city_pico_placa ?? '—'],
            ['Registrado desde', $vehicle->created_at?->format('d/m/Y') ?? '—'],
        ]);

        $fuelCost = Money::sum($vehicle->fuelLogs()->pluck('total_cost'));
        $maintenanceCost = Money::sum($vehicle->maintenanceLogs()->pluck('total_cost'));
        $documentsCost = Money::sum($vehicle->documents()->pluck('cost'));
        $tiresCost = Money::sum($vehicle->tireLogs()->pluck('cost'));
        $otherExpensesCost = Money::sum($vehicle->expenses()->pluck('amount'));
        $totalVehicleCost = Money::add(
            Money::add(Money::add($fuelCost, $maintenanceCost), Money::add($documentsCost, $tiresCost)),
            $otherExpensesCost,
        );

        $pdf->heading('2. Resumen de uso y costos');
        $pdf->keyValueGrid([
            ['Distancia medida', Money::normalize($metrics['total_distance']).' km'],
            ['Rendimiento real', $metrics['efficiency'] !== null ? $metrics['efficiency'].' '.$metrics['efficiency_unit'] : 'Sin datos suficientes'],
            ['Costo por km', $metrics['cost_per_km'] !== null ? $this->money($metrics['cost_per_km'], $currency) : 'Sin datos suficientes'],
            ['Promedio mensual', $metrics['monthly_km'] !== null ? $metrics['monthly_km'].' km/mes' : 'Sin datos suficientes'],
            ['Total combustible', $this->money($fuelCost, $currency)],
            ['Total mantenimiento', $this->money($maintenanceCost, $currency)],
            ['Documentos legales', $this->money($documentsCost, $currency)],
            ['Llantas', $this->money($tiresCost, $currency)],
            ['Otros gastos', $this->money($otherExpensesCost, $currency)],
            ['Tanqueadas registradas', (string) $vehicle->fuelLogs()->count()],
            ['Mantenimientos registrados', (string) $vehicle->maintenanceLogs()->count()],
            ['Total gastos del vehículo', $this->money($totalVehicleCost, $currency)],
        ]);

        $specs = $vehicle->specs()->orderBy('category')->orderBy('label')->get();
        $pdf->heading('3. Ficha técnica y referencias');
        $pdf->paragraph('Referencias compatibles clonadas del catálogo o personalizadas por el propietario.', 8.5);

        if ($specs->isEmpty()) {
            $pdf->paragraph('Sin referencias registradas.', 9);
        } else {
            $pdf->table(
                ['Categoría', 'Ítem', 'Valor recomendado', 'Notas'],
                $specs->map(fn (VehicleSpec $spec): array => [
                    $this->specCategoryLabel($spec->category),
                    (string) $spec->label,
                    (string) ($spec->value ?? '—'),
                    (string) ($spec->notes ?? ''),
                ])->all(),
                [1.3, 1.6, 2.4, 2.2],
                8.3,
            );
        }

        $pdf->heading('4. Documentos legales y kit de carretera');
        if ($documents === []) {
            $pdf->paragraph('Sin documentos registrados.', 9);
        } else {
            $pdf->table(
                ['Documento', 'Expedición', 'Vencimiento', 'Días', 'Estado', 'Costo', 'Archivo'],
                collect($documents)->map(fn (array $document): array => [
                    $this->documentLabel($document['type']),
                    $document['issue_date'] !== null ? $this->date($document['issue_date']) : '—',
                    $this->date($document['expiry_date']),
                    (string) $document['days_remaining'],
                    $this->documentStatusLabel($document['status']),
                    $this->money($document['cost'], $currency),
                    $document['has_file'] ? (string) ($document['file_name'] ?? 'Sí') : '—',
                ])->all(),
                [1.4, 1.0, 1.0, 0.7, 0.9, 1.1, 1.6],
                8.3,
            );
        }

        $pdf->heading('5. Semáforo de mantenimiento');
        if ($ruleStatuses === []) {
            $pdf->paragraph('Sin reglas de mantenimiento configuradas.', 9);
        } else {
            $pdf->table(
                ['Servicio', 'Intervalo', 'Último', 'Próximo', 'Estado'],
                collect($ruleStatuses)->map(fn (array $rule): array => [
                    (string) $rule['title'],
                    trim(
                        ($rule['interval_km'] !== null ? $rule['interval_km'].' km' : '')
                        .($rule['interval_km'] !== null && $rule['interval_months'] !== null ? ' / ' : '')
                        .($rule['interval_months'] !== null ? $rule['interval_months'].' meses' : '')
                    ),
                    $rule['last_done_date'] !== null ? $this->date($rule['last_done_date']) : '—',
                    trim(
                        ($rule['next_due_date'] !== null ? $this->date($rule['next_due_date']) : '')
                        .($rule['next_due_odometer'] !== null ? ' · '.$rule['next_due_odometer'].' km' : '')
                    ) ?: '—',
                    $this->statusLabel($rule['status']),
                ])->all(),
                [1.8, 1.2, 1.0, 1.7, 0.9],
                8.3,
            );
        }

        $pdf->heading('6. Historial cronológico de mantenimientos');
        $logs = $vehicle->maintenanceLogs()
            ->with('items')
            ->orderBy('date')
            ->orderBy('odometer')
            ->orderBy('id')
            ->get();

        if ($logs->isEmpty()) {
            $pdf->paragraph('Sin mantenimientos registrados.', 9);
        }

        foreach ($logs as $index => $log) {
            /** @var MaintenanceLog $log */
            $pdf->subheading(($index + 1).'. '.$this->date($log->date->toDateString()).' · '.Money::normalize($log->odometer).' km · '.$this->categoryLabel($log->category));
            $pdf->paragraph(
                $this->maintenanceTypeLabel($log->type)
                .' · Taller: '.($log->shop_name ?? 'Hecho en casa')
                .' · Mano de obra y servicios: '.$this->money(Money::add($log->labor_cost, $log->services_cost), $currency)
                .' · Repuestos: '.$this->money($log->parts_cost, $currency)
                .' · Total: '.$this->money($log->total_cost, $currency),
                8.8,
                true,
            );

            if ($log->notes !== null && trim($log->notes) !== '') {
                $pdf->paragraph('Observaciones: '.$log->notes, 8.8);
            }

            if ($log->attachment_path !== null) {
                $pdf->paragraph('Factura adjunta: '.($log->attachment_name ?? basename($log->attachment_path)), 8.8);
            }

            $items = $log->items;

            if ($items->isNotEmpty()) {
                $pdf->table(
                    ['Tipo', 'Ítem', 'Marca', 'Referencia', 'Cant.', 'Unitario', 'Total', 'Garantía'],
                    $items->map(function (MaintenanceItem $item) use ($currency): array {
                        $quantity = bcadd((string) $item->quantity, '0', 2);
                        $unitCost = Money::normalize($item->unit_cost);
                        $total = Money::normalize(bcmul($quantity, $unitCost, 2));
                        $warranty = trim(
                            ($item->warranty_months !== null ? $item->warranty_months.' mes(es) ' : '')
                            .($item->warranty_km !== null ? $item->warranty_km.' km' : '')
                        );

                        return [
                            $item->kind === 'service' ? 'Servicio' : 'Repuesto',
                            (string) $item->part_name,
                            (string) ($item->brand ?? '—'),
                            (string) ($item->part_number ?? '—'),
                            $quantity,
                            $this->money($unitCost, $currency),
                            $this->money($total, $currency),
                            $warranty !== '' ? $warranty : '—',
                        ];
                    })->all(),
                    [0.9, 1.5, 0.9, 1.0, 0.5, 1.0, 1.0, 1.0],
                    8.0,
                );
            } else {
                $pdf->spacer(4);
            }
        }

        $pdf->heading('7. Llantas');
        $tireLogs = $vehicle->tireLogs()
            ->orderBy('date')
            ->orderBy('odometer')
            ->orderBy('id')
            ->get();

        if ($tireStatus['current_tires'] !== null) {
            $current = $tireStatus['current_tires'];
            $pdf->paragraph(
                'Juego actual: '.trim(($current['brand'] ?? 'Sin marca').' '.($current['reference'] ?? ''))
                .' · Medida '.($current['size'] ?? '—')
                .' · Compra '.$this->date($current['purchase_date'])
                .' a '.$current['purchase_odometer'].' km.',
                9,
                true,
            );
        }

        if ($tireStatus['rotation']['km_since'] !== null) {
            $pdf->paragraph(
                'Kilometraje desde la última rotación: '.$tireStatus['rotation']['km_since'].' km'
                .($tireStatus['rotation']['needs_rotation'] ? ' (rotación pendiente).' : '.'),
                8.8,
            );
        }

        if ($tireLogs->isEmpty()) {
            $pdf->paragraph('Sin eventos de llantas registrados.', 9);
        } else {
            $pdf->table(
                ['Fecha', 'Acción', 'Odómetro', 'Llanta', 'Costo', 'Notas'],
                $tireLogs->map(fn (TireLog $tireLog): array => [
                    $this->date($tireLog->date->toDateString()),
                    $this->tireActionLabel($tireLog->action),
                    Money::normalize($tireLog->odometer).' km',
                    trim(implode(' ', array_filter([$tireLog->brand, $tireLog->reference, $tireLog->size]))) ?: '—',
                    $this->money($tireLog->cost, $currency),
                    (string) ($tireLog->notes ?? ''),
                ])->all(),
                [1.0, 1.0, 1.1, 1.8, 1.1, 1.8],
                8.3,
            );
        }

        $pdf->heading('8. Otros gastos del vehículo');
        $expenses = $vehicle->expenses()
            ->orderBy('date')
            ->orderBy('id')
            ->get();

        if ($expenses->isEmpty()) {
            $pdf->paragraph('Sin otros gastos registrados (peajes, parqueadero, lavado, accesorios, multas, etc.).', 9);
        } else {
            $pdf->table(
                ['Fecha', 'Categoría', 'Descripción', 'Odómetro', 'Monto', 'Notas'],
                $expenses->map(fn (VehicleExpense $expense): array => [
                    $this->date($expense->date->toDateString()),
                    $this->expenseCategoryLabel($expense->category),
                    (string) $expense->description,
                    $expense->odometer === null ? '—' : Money::normalize($expense->odometer).' km',
                    $this->money($expense->amount, $currency),
                    (string) ($expense->notes ?? ''),
                ])->all(),
                [1.0, 1.1, 2.0, 1.0, 1.1, 1.8],
                8.3,
            );
        }

        $pdf->heading('9. Facturas y adjuntos');
        $attachments = [];

        foreach ($documents as $document) {
            if ($document['has_file']) {
                $attachments[] = $this->documentLabel($document['type']).': '.($document['file_name'] ?? 'Archivo');
            }
        }

        foreach ($logs as $log) {
            if ($log->attachment_path !== null) {
                $attachments[] = $this->date($log->date->toDateString()).' ('.$this->categoryLabel($log->category).'): '.($log->attachment_name ?? basename($log->attachment_path));
            }
        }

        if ($attachments === []) {
            $pdf->paragraph('Sin archivos adjuntos registrados. Las facturas cargadas en la bóveda legal y en los mantenimientos quedan listadas aquí.', 9);
        } else {
            $pdf->bulletList($attachments, 8.8);
        }

        $pdf->spacer(6);
        $pdf->rule();
        $pdf->paragraph('Documento generado automáticamente por VeyraLife Auto a partir de los registros del propietario. Úsalo como soporte al momento de vender o negociar el vehículo.', 8);

        return $pdf->build();
    }

    private function money(string $value, string $currency): string
    {
        return $currency.' '.number_format((float) $value, 2, ',', '.');
    }

    private function date(string $value): string
    {
        return Carbon::parse($value)->format('d/m/Y');
    }

    private function fuelLabel(string $fuelType): string
    {
        return match ($fuelType) {
            'gasoline' => 'Gasolina',
            'diesel' => 'Diésel',
            'hybrid' => 'Híbrido',
            'gas' => 'Gas',
            'electric' => 'Eléctrico',
            default => $fuelType,
        };
    }

    private function volumeLabel(string $unit): string
    {
        return $unit === 'l' ? 'L' : 'gal';
    }

    private function categoryLabel(string $category): string
    {
        return match ($category) {
            'oil_filters' => 'Aceite y filtros',
            'brakes' => 'Frenos',
            'suspension' => 'Suspensión',
            'timing_belt' => 'Correas / repartición',
            'tires' => 'Llantas',
            'electrical' => 'Electricidad',
            'bodywork' => 'Carrocería',
            'other' => 'Otros',
            default => $category,
        };
    }

    private function specCategoryLabel(string $category): string
    {
        return match ($category) {
            'oil' => 'Aceite',
            'oil_filter' => 'Filtro de aceite',
            'air_filter' => 'Filtro de aire',
            'fuel_filter' => 'Filtro de combustible',
            'cabin_filter' => 'Filtro de cabina (A/C)',
            'spark_plugs' => 'Bujías',
            'timing_belt' => 'Kit de distribución',
            'coolant' => 'Refrigerante',
            'battery' => 'Batería',
            'tires' => 'Llantas',
            'tire_pressure' => 'Presión de llantas',
            'bulbs' => 'Bombillos',
            default => $category,
        };
    }

    private function maintenanceTypeLabel(string $type): string
    {
        return $type === 'corrective' ? 'Correctivo' : 'Preventivo';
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

    private function documentStatusLabel(string $status): string
    {
        return match ($status) {
            'expired' => 'Vencido',
            'due' => 'Próximo',
            default => 'Al día',
        };
    }

    private function statusLabel(string $status): string
    {
        return match ($status) {
            'overdue' => 'Vencido',
            'near' => 'Próximo',
            default => 'Al día',
        };
    }

    private function tireActionLabel(string $action): string
    {
        return match ($action) {
            'purchase' => 'Compra',
            'rotation' => 'Rotación',
            'alignment' => 'Alineación',
            'balancing' => 'Balanceo',
            default => $action,
        };
    }

    private function expenseCategoryLabel(string $category): string
    {
        return match ($category) {
            'tolls' => 'Peajes',
            'parking' => 'Parqueadero',
            'car_wash' => 'Lavado',
            'accessories' => 'Accesorios',
            'fines' => 'Multas',
            'insurance' => 'Seguro',
            'tax' => 'Impuestos',
            'other' => 'Otros',
            default => $category,
        };
    }
}
