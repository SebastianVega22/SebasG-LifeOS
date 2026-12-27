<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;

class VehicleNotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = $request->user()
            ->notifications()
            ->orderByDesc('created_at');

        if ($request->filled('vehicle_id')) {
            $query->where('data->vehicle_id', (int) $request->query('vehicle_id'));
        }

        $notifications = $query->limit(50)->get();

        return response()->json([
            'data' => $notifications
                ->map(fn (DatabaseNotification $notification): array => $this->payload($notification))
                ->all(),
        ]);
    }

    public function markRead(Request $request, string $notificationId): JsonResponse
    {
        /** @var DatabaseNotification $notification */
        $notification = $request->user()->notifications()->findOrFail($notificationId);
        $notification->markAsRead();

        return response()->json(['data' => $this->payload($notification->refresh())]);
    }

    public function markAllRead(Request $request): JsonResponse
    {
        $request->user()->unreadNotifications()->update(['read_at' => now()]);

        return response()->json(['data' => ['ok' => true]]);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(DatabaseNotification $notification): array
    {
        /** @var array<string, mixed> $data */
        $data = $notification->data;

        return [
            'id' => $notification->id,
            'type' => $data['type'] ?? null,
            'severity' => $data['severity'] ?? 'info',
            'title' => $data['title'] ?? '',
            'message' => $data['message'] ?? '',
            'vehicle_id' => $data['vehicle_id'] ?? null,
            'vehicle_label' => $data['vehicle_label'] ?? null,
            'read_at' => $notification->read_at?->toIso8601String(),
            'created_at' => $notification->created_at?->toIso8601String(),
        ];
    }
}
