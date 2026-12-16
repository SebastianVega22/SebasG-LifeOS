<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\LifePillar;
use App\Models\ScheduleTemplate;
use App\Services\CheckInService;
use App\Support\CacheKeys;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ScheduleController extends Controller
{
    public function __construct(
        private readonly CheckInService $checkIns,
    ) {}

    public function weekTemplate(Request $request): JsonResponse
    {
        $user = $request->user();

        $blocks = Cache::remember(
            CacheKeys::weekTemplate($user->id),
            CacheKeys::WEEK_TTL,
            fn () => $user->scheduleTemplates()
                ->with('pillar:id,name,color_hex,icon')
                ->orderBy('day_of_week')
                ->orderBy('start_time')
                ->get()
                ->map(fn (ScheduleTemplate $template): array => $this->templatePayload($template))
                ->all(),
        );

        return response()->json(['data' => $blocks]);
    }

    public function updateWeekTemplate(Request $request): JsonResponse
    {
        $user = $request->user();

        $data = $request->validate([
            'blocks' => ['present', 'array', 'max:200'],
            'blocks.*.pillar_id' => [
                'required',
                'integer',
                Rule::exists('life_pillars', 'id')->where('user_id', $user->id),
            ],
            'blocks.*.title' => ['required', 'string', 'max:255'],
            'blocks.*.day_of_week' => ['required', 'integer', 'between:0,6'],
            'blocks.*.start_time' => ['required', 'date_format:H:i'],
            'blocks.*.end_time' => ['required', 'date_format:H:i'],
            'blocks.*.difficulty_level' => ['required', 'integer', 'between:1,4'],
            'blocks.*.custom_points' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:10000'],
            'blocks.*.is_frog' => ['sometimes', 'boolean'],
            'blocks.*.is_active' => ['sometimes', 'boolean'],
        ]);

        DB::transaction(function () use ($user, $data): void {
            $user->scheduleTemplates()->delete();

            foreach ($data['blocks'] as $block) {
                $user->scheduleTemplates()->create([
                    'pillar_id' => $block['pillar_id'],
                    'title' => $block['title'],
                    'day_of_week' => $block['day_of_week'],
                    'start_time' => $block['start_time'],
                    'end_time' => $block['end_time'],
                    'difficulty_level' => $block['difficulty_level'],
                    'custom_points' => $block['custom_points'] ?? null,
                    'is_frog' => (bool) ($block['is_frog'] ?? false),
                    'is_active' => (bool) ($block['is_active'] ?? true),
                ]);
            }
        });

        CacheKeys::forgetSchedule($user->id);

        $blocks = $user->scheduleTemplates()
            ->with('pillar:id,name,color_hex,icon')
            ->orderBy('day_of_week')
            ->orderBy('start_time')
            ->get()
            ->map(fn (ScheduleTemplate $template): array => $this->templatePayload($template))
            ->all();

        return response()->json(['data' => $blocks]);
    }

    public function daily(Request $request, string $date): JsonResponse
    {
        $user = $request->user();

        abort_unless(
            preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1,
            422,
            'The date must use the YYYY-MM-DD format.',
        );

        $day = Cache::remember(
            CacheKeys::dailyTasks($user->id, $date),
            CacheKeys::TASKS_TTL,
            fn (): array => $this->checkIns->day($user, $date),
        );

        return response()->json(['data' => $day]);
    }

    public function toggleCheck(Request $request, int $taskId): JsonResponse
    {
        $user = $request->user();
        $task = $user->dailyTasks()->findOrFail($taskId);

        $day = $this->checkIns->toggle($user, $task);

        return response()->json([
            'data' => $day + [
                'wallet_points' => (int) $user->refresh()->wallet_points,
                'current_streak' => (int) $user->current_streak,
                'longest_streak' => (int) $user->longest_streak,
            ],
        ]);
    }

    public function pillars(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'data' => $user->lifePillars()->orderBy('id')->get([
                'id', 'name', 'color_hex', 'icon', 'weekly_target_minutes',
            ])->map(fn (LifePillar $pillar): array => [
                'id' => $pillar->id,
                'name' => $pillar->name,
                'color_hex' => $pillar->color_hex,
                'icon' => $pillar->icon,
                'weekly_target_minutes' => (int) $pillar->weekly_target_minutes,
            ])->all(),
        ]);
    }

    public function storePillar(Request $request): JsonResponse
    {
        $user = $request->user();

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'color_hex' => ['required', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'icon' => ['required', 'string', 'max:40'],
            'weekly_target_minutes' => ['sometimes', 'integer', 'min:0', 'max:10080'],
        ]);

        $pillar = $user->lifePillars()->firstOrCreate(
            ['name' => $data['name']],
            [
                'color_hex' => $data['color_hex'],
                'icon' => $data['icon'],
                'weekly_target_minutes' => $data['weekly_target_minutes'] ?? 0,
            ],
        );

        CacheKeys::forgetSchedule($user->id);

        return response()->json([
            'data' => [
                'id' => $pillar->id,
                'name' => $pillar->name,
                'color_hex' => $pillar->color_hex,
                'icon' => $pillar->icon,
                'weekly_target_minutes' => (int) $pillar->weekly_target_minutes,
            ],
        ], 201);
    }

    /**
     * @return array<string, mixed>
     */
    private function templatePayload(ScheduleTemplate $template): array
    {
        return [
            'id' => $template->id,
            'pillar_id' => $template->pillar_id,
            'title' => $template->title,
            'day_of_week' => (int) $template->day_of_week,
            'start_time' => substr((string) $template->start_time, 0, 5),
            'end_time' => substr((string) $template->end_time, 0, 5),
            'difficulty_level' => (int) $template->difficulty_level,
            'custom_points' => $template->custom_points === null ? null : (int) $template->custom_points,
            'is_frog' => (bool) $template->is_frog,
            'is_active' => (bool) $template->is_active,
            'pillar' => $template->pillar === null ? null : [
                'id' => $template->pillar->id,
                'name' => $template->pillar->name,
                'color_hex' => $template->pillar->color_hex,
                'icon' => $template->pillar->icon,
            ],
        ];
    }
}
