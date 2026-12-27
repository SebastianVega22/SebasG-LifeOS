<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\VehicleCatalogModel;
use App\Services\VehicleCatalogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class VehicleCatalogController extends Controller
{
    public function __construct(
        private readonly VehicleCatalogService $catalog,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'brand' => ['sometimes', 'nullable', 'string', 'max:80'],
            'q' => ['sometimes', 'nullable', 'string', 'max:80'],
            'year' => ['sometimes', 'nullable', 'integer', 'between:1900,2100'],
        ]);

        return response()->json([
            'data' => $this->catalog->search($filters),
            'brands' => $this->catalog->brands(),
        ]);
    }

    public function show(int $catalogModelId): JsonResponse
    {
        $model = VehicleCatalogModel::query()->findOrFail($catalogModelId);

        return response()->json(['data' => $this->catalog->detailPayload($model)]);
    }
}
