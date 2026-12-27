<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Vehicle;
use App\Models\VehicleDocument;
use App\Services\VehicleDocumentService;
use App\Support\CacheKeys;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class VehicleDocumentController extends Controller
{
    public function __construct(
        private readonly VehicleDocumentService $documents,
    ) {}

    public function index(Request $request, int $vehicleId): JsonResponse
    {
        $vehicle = $this->vehicle($request, $vehicleId);

        return response()->json(['data' => $this->documents->statuses($vehicle)]);
    }

    public function store(Request $request, int $vehicleId): JsonResponse
    {
        $vehicle = $this->vehicle($request, $vehicleId);
        $data = $request->validate($this->rules($request, partial: false));

        $document = $this->documents->store($vehicle, $data, $request->file('file'));

        CacheKeys::forgetVehicle($request->user()->id, $vehicle->id);

        return response()->json(['data' => $this->documents->payload($document)], 201);
    }

    public function update(Request $request, int $vehicleId, int $documentId): JsonResponse
    {
        $vehicle = $this->vehicle($request, $vehicleId);
        $document = $vehicle->documents()->findOrFail($documentId);
        $data = $request->validate($this->rules($request, partial: true));

        $document = $this->documents->update($vehicle, $document, $data, $request->file('file'));

        CacheKeys::forgetVehicle($request->user()->id, $vehicle->id);

        return response()->json(['data' => $this->documents->payload($document)]);
    }

    public function destroy(Request $request, int $vehicleId, int $documentId): JsonResponse|Response
    {
        $vehicle = $this->vehicle($request, $vehicleId);
        $document = $vehicle->documents()->findOrFail($documentId);

        $this->documents->destroy($document);

        CacheKeys::forgetVehicle($request->user()->id, $vehicle->id);

        return response()->noContent();
    }

    public function download(Request $request, int $vehicleId, int $documentId)
    {
        $vehicle = $this->vehicle($request, $vehicleId);
        $document = $vehicle->documents()->findOrFail($documentId);

        if ($document->file_path === null || ! Storage::disk('local')->exists($document->file_path)) {
            abort(404);
        }

        return Storage::disk('local')->download(
            $document->file_path,
            $document->file_name ?? basename($document->file_path),
        );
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
        $types = $request->user()->settingsWithDefaults()['vehicle']['document_types'] ?? ['soat', 'rtm', 'tax', 'insurance', 'extinguisher'];

        return [
            'type' => [$required, 'string', Rule::in($types)],
            'issue_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'expiry_date' => [$required, 'date_format:Y-m-d'],
            'cost' => ['sometimes', 'numeric', 'min:0', 'max:9999999999'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'file' => ['sometimes', 'nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
        ];
    }
}
