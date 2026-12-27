<?php

namespace App\Services;

use App\Models\Vehicle;
use App\Models\VehicleDocument;
use App\Support\Money;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

final class VehicleDocumentService
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function store(Vehicle $vehicle, array $data, ?UploadedFile $file = null): VehicleDocument
    {
        $attributes = $this->attributes($data);

        if ($file !== null) {
            $attributes['file_path'] = $file->store("vehicle-documents/{$vehicle->id}", 'local');
            $attributes['file_name'] = $file->getClientOriginalName();
        }

        return $vehicle->documents()->create($attributes);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(Vehicle $vehicle, VehicleDocument $document, array $data, ?UploadedFile $file = null): VehicleDocument
    {
        $attributes = $this->attributes($data, $document);

        if ($file !== null) {
            $this->deleteFile($document);

            $attributes['file_path'] = $file->store("vehicle-documents/{$vehicle->id}", 'local');
            $attributes['file_name'] = $file->getClientOriginalName();
        }

        $document->update($attributes);

        return $document->refresh();
    }

    public function destroy(VehicleDocument $document): void
    {
        $this->deleteFile($document);
        $document->delete();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function statuses(Vehicle $vehicle): array
    {
        $today = Carbon::today();

        return $vehicle->documents()
            ->orderBy('expiry_date')
            ->orderBy('id')
            ->get()
            ->map(fn (VehicleDocument $document): array => $this->payload($document, $today))
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(VehicleDocument $document, ?Carbon $today = null): array
    {
        $today ??= Carbon::today();
        $expiry = $document->expiry_date->copy()->startOfDay();

        if ($expiry->greaterThanOrEqualTo($today)) {
            $daysRemaining = (int) $today->diffInDays($expiry);
        } else {
            $daysRemaining = -(int) $expiry->diffInDays($today);
        }

        $document->loadMissing('vehicle.user');

        $warningDays = collect($document->vehicle?->user?->settingsWithDefaults()['vehicle']['document_warning_days'] ?? [30, 15, 7])
            ->map(fn ($day): int => (int) $day)
            ->sort()
            ->values();

        $maxWarning = (int) ($warningDays->max() ?? 30);

        if ($daysRemaining < 0) {
            $status = 'expired';
            $color = 'red';
        } elseif ($daysRemaining <= $maxWarning) {
            $status = 'due';
            $color = 'yellow';
        } else {
            $status = 'ok';
            $color = 'green';
        }

        return [
            'id' => $document->id,
            'vehicle_id' => $document->vehicle_id,
            'type' => $document->type,
            'issue_date' => $document->issue_date?->toDateString(),
            'expiry_date' => $document->expiry_date->toDateString(),
            'cost' => Money::normalize($document->cost),
            'notes' => $document->notes,
            'has_file' => $document->file_path !== null,
            'file_name' => $document->file_name,
            'days_remaining' => $daysRemaining,
            'status' => $status,
            'color' => $color,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function attributes(array $data, ?VehicleDocument $existing = null): array
    {
        return [
            'type' => $data['type'] ?? $existing?->type,
            'issue_date' => array_key_exists('issue_date', $data) ? $data['issue_date'] : $existing?->issue_date?->toDateString(),
            'expiry_date' => $data['expiry_date'] ?? $existing?->expiry_date?->toDateString(),
            'cost' => Money::normalize($data['cost'] ?? $existing?->cost ?? 0),
            'notes' => array_key_exists('notes', $data) ? $data['notes'] : $existing?->notes,
        ];
    }

    private function deleteFile(VehicleDocument $document): void
    {
        if ($document->file_path !== null) {
            Storage::disk('local')->delete($document->file_path);
        }
    }
}
