<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\UserGuide;
use App\Services\UserGuideService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class GuideController extends Controller
{
    public function __construct(
        private readonly UserGuideService $guides,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $statuses = $user->guides()->pluck('status', 'module')->all();

        return response()->json([
            'data' => [
                'modules' => $user->enabledModules(),
                'definitions' => config('modules.definitions', []),
                'guides' => collect($user->enabledModules())
                    ->mapWithKeys(fn (string $module): array => [
                        $module => $statuses[$module] ?? 'pending',
                    ])
                    ->all(),
            ],
        ]);
    }

    public function complete(Request $request, string $module): JsonResponse
    {
        $user = $request->user();
        $guide = $this->guides->updateStatus($user, $module, 'completed');

        return response()->json([
            'data' => [
                'guide' => $this->payload($guide),
                'user' => UserResource::make($user->fresh())->resolve($request),
            ],
        ]);
    }

    public function skip(Request $request, string $module): JsonResponse
    {
        $user = $request->user();
        $guide = $this->guides->updateStatus($user, $module, 'skipped');

        return response()->json([
            'data' => [
                'guide' => $this->payload($guide),
                'user' => UserResource::make($user->fresh())->resolve($request),
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(UserGuide $guide): array
    {
        return [
            'module' => $guide->module,
            'status' => $guide->status,
            'completed_at' => $guide->completed_at?->toIso8601String(),
        ];
    }
}
