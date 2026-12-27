<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Vehicle;
use App\Services\ServicePredictionService;
use App\Services\VehicleChecklistService;
use App\Services\VehicleHistoryPdfService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class VehicleIntelligenceController extends Controller
{
    public function __construct(
        private readonly ServicePredictionService $predictions,
        private readonly VehicleChecklistService $checklist,
        private readonly VehicleHistoryPdfService $historyPdf,
    ) {}

    public function prediction(Request $request, int $vehicleId): JsonResponse
    {
        $vehicle = $this->vehicle($request, $vehicleId);

        return response()->json(['data' => $this->predictions->predict($vehicle)]);
    }

    public function checklist(Request $request, int $vehicleId): JsonResponse
    {
        $vehicle = $this->vehicle($request, $vehicleId);

        return response()->json(['data' => $this->checklist->generate($vehicle)]);
    }

    public function historyPdf(Request $request, int $vehicleId): Response
    {
        $vehicle = $this->vehicle($request, $vehicleId);
        $pdf = $this->historyPdf->generate($vehicle);
        $filename = 'hoja-de-vida-'.preg_replace('/[^A-Za-z0-9_-]/', '', $vehicle->plate).'.pdf';

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Content-Length' => (string) strlen($pdf),
        ]);
    }

    private function vehicle(Request $request, int $vehicleId): Vehicle
    {
        return $request->user()->vehicles()->findOrFail($vehicleId);
    }
}
