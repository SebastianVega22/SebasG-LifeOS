<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\AiNotConfiguredException;
use App\Http\Controllers\Controller;
use App\Models\AiAnalysis;
use App\Services\FinancialAdvisorAiService;
use App\Support\CacheKeys;
use App\Support\Money;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AiController extends Controller
{
    public function __construct(
        private readonly FinancialAdvisorAiService $advisor,
    ) {}

    public function analyze(Request $request): JsonResponse
    {
        $user = $request->user();

        $data = $request->validate([
            'story' => ['required', 'string', 'min:20', 'max:8000'],
        ]);

        try {
            $result = $this->advisor->analyze($user, $data['story']);
        } catch (\Throwable $exception) {
            return $this->aiFailure($exception);
        }

        $analysis = $user->aiAnalyses()->create([
            'raw_story' => $data['story'],
            'summary_message' => $result['summary_message'] !== ''
                ? $result['summary_message']
                : 'Análisis financiero generado a partir de tu relato.',
            'recommended_method' => $result['recommended_method'],
            'method_reason' => $result['method_reason'],
            'first_action' => $result['first_action'],
            'extracted_payload' => [
                'profile' => $result['profile'],
                'metrics' => $result['metrics'],
            ],
            'is_applied' => false,
        ]);

        return response()->json([
            'data' => $this->payload($analysis) + [
                'profile' => $result['profile'],
                'metrics' => $result['metrics'],
            ],
        ], 201);
    }

    public function chat(Request $request): JsonResponse
    {
        $user = $request->user();

        $data = $request->validate([
            'messages' => ['present', 'array', 'max:80'],
            'messages.*.role' => ['required', 'in:assistant,user'],
            'messages.*.content' => ['required', 'string', 'max:4000'],
        ]);

        try {
            $result = $this->advisor->chat($user, $data['messages']);
        } catch (\Throwable $exception) {
            return $this->aiFailure($exception);
        }

        $analysisPayload = null;

        if ($result['status'] === 'ready') {
            $transcript = collect($data['messages'])
                ->map(fn (array $message): string => ($message['role'] === 'user' ? 'Usuario' : 'Asesor').': '.$message['content'])
                ->implode("\n\n");

            $analysis = $user->aiAnalyses()->create([
                'raw_story' => $transcript,
                'summary_message' => $result['summary_message'],
                'recommended_method' => $result['recommended_method'],
                'method_reason' => $result['method_reason'],
                'first_action' => $result['first_action'],
                'extracted_payload' => [
                    'profile' => $result['profile'],
                    'metrics' => $result['metrics'],
                ],
                'is_applied' => false,
            ]);

            $analysisPayload = $this->payload($analysis);
        }

        return response()->json([
            'data' => [
                'reply' => $result['reply'],
                'status' => $result['status'],
                'profile' => $result['profile'],
                'missing' => $result['missing'],
                'metrics' => $result['metrics'],
                'analysis' => $analysisPayload,
            ],
        ]);
    }

    public function commit(Request $request): JsonResponse
    {
        $user = $request->user();

        $data = $request->validate([
            'analysis_id' => [
                'required',
                'integer',
                Rule::exists('ai_analyses', 'id')->where('user_id', $user->id),
            ],
            'profile' => ['required', 'array'],
            'profile.occupation' => ['sometimes', 'nullable', 'string', 'max:255'],
            'profile.monthly_income' => ['sometimes', 'numeric', 'min:0', 'max:9999999999999'],
            'profile.extraordinary_income' => ['sometimes', 'numeric', 'min:0', 'max:9999999999999'],
            'profile.accounts' => ['sometimes', 'array', 'max:30'],
            'profile.accounts.*.name' => ['required_with:profile.accounts', 'string', 'max:255'],
            'profile.accounts.*.type' => ['required_with:profile.accounts', 'in:checking,savings,cash'],
            'profile.accounts.*.balance' => ['sometimes', 'numeric', 'max:9999999999999'],
            'profile.fixed_expenses' => ['sometimes', 'array', 'max:100'],
            'profile.fixed_expenses.*.name' => ['required_with:profile.fixed_expenses', 'string', 'max:255'],
            'profile.fixed_expenses.*.monthly_limit' => ['sometimes', 'numeric', 'min:0', 'max:9999999999999'],
            'profile.debts' => ['sometimes', 'array', 'max:100'],
            'profile.debts.*.name' => ['required_with:profile.debts', 'string', 'max:255'],
            'profile.debts.*.creditor_type' => ['required_with:profile.debts', 'in:bank,neobank,cooperative,family,informal'],
            'profile.debts.*.current_balance' => ['sometimes', 'numeric', 'min:0', 'max:9999999999999'],
            'profile.debts.*.interest_rate_ea' => ['sometimes', 'nullable', 'numeric', 'between:0,100'],
            'profile.debts.*.min_payment' => ['sometimes', 'numeric', 'min:0', 'max:9999999999999'],
            'profile.debts.*.emotional_stress_level' => ['sometimes', 'integer', 'between:1,5'],
            'profile.debts.*.keep_after_payoff' => ['sometimes', 'boolean'],
            'profile.debts.*.is_flexible' => ['sometimes', 'boolean'],
        ]);

        $analysis = $user->aiAnalyses()->findOrFail($data['analysis_id']);

        if ($analysis->is_applied) {
            throw ValidationException::withMessages([
                'analysis_id' => 'This analysis was already applied.',
            ]);
        }

        $counts = DB::transaction(function () use ($user, $analysis, $data): array {
            $profile = $data['profile'];

            if (array_key_exists('occupation', $profile)) {
                $settings = $user->settingsWithDefaults();
                $settings['occupation'] = trim((string) ($profile['occupation'] ?? ''));
                $user->forceFill(['settings' => $settings])->save();
            }

            $accounts = 0;
            $accountRows = $profile['accounts'] ?? [];

            if ($accountRows === []) {
                $accountRows = [['name' => 'Efectivo', 'type' => 'cash', 'balance' => 0]];
            }

            foreach ($accountRows as $account) {
                $user->financialAccounts()->updateOrCreate(
                    ['name' => $account['name']],
                    [
                        'type' => $account['type'],
                        'balance' => Money::normalize($account['balance'] ?? 0),
                        'is_active' => true,
                    ],
                );

                $accounts++;
            }

            $budgets = 0;

            foreach ($profile['fixed_expenses'] ?? [] as $expense) {
                $user->budgetCategories()->updateOrCreate(
                    ['name' => $expense['name']],
                    [
                        'type' => 'fixed_expense',
                        'monthly_limit' => Money::normalize($expense['monthly_limit'] ?? 0),
                        'alert_pct' => 80,
                    ],
                );

                $budgets++;
            }

            $debts = 0;

            foreach ($profile['debts'] ?? [] as $index => $debt) {
                $balance = Money::normalize($debt['current_balance'] ?? 0);

                $user->debts()->updateOrCreate(
                    ['name' => $debt['name']],
                    [
                        'creditor_type' => $debt['creditor_type'],
                        'initial_balance' => $balance,
                        'current_balance' => $balance,
                        'interest_rate_ea' => Money::normalize($debt['interest_rate_ea'] ?? 0),
                        'min_payment' => Money::normalize($debt['min_payment'] ?? 0),
                        'emotional_stress_level' => (int) ($debt['emotional_stress_level'] ?? 1),
                        'is_flexible' => (bool) ($debt['is_flexible'] ?? false),
                        'keep_after_payoff' => (bool) ($debt['keep_after_payoff'] ?? true),
                        'priority_order' => $index + 1,
                        'status' => 'active',
                    ],
                );

                $debts++;
            }

            $analysis->update(['is_applied' => true]);

            return ['accounts' => $accounts, 'budgets' => $budgets, 'debts' => $debts];
        });

        CacheKeys::forgetFinance($user->id);

        return response()->json([
            'data' => [
                'analysis' => $this->payload($analysis->refresh()),
                'applied' => $counts,
            ],
        ]);
    }

    public function history(Request $request): JsonResponse
    {
        $analyses = $request->user()
            ->aiAnalyses()
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(20)
            ->get();

        return response()->json([
            'data' => $analyses->map(fn (AiAnalysis $analysis): array => $this->payload($analysis))->all(),
        ]);
    }

    private function aiFailure(\Throwable $exception): JsonResponse
    {
        if ($exception instanceof AiNotConfiguredException) {
            return response()->json([
                'message' => 'The AI advisor is not configured. Add NVIDIA_API_KEY to the backend environment.',
            ], 503);
        }

        if ($exception instanceof ConnectionException) {
            return response()->json([
                'message' => 'The AI provider did not respond in time. Try again in a moment.',
            ], 504);
        }

        if ($exception instanceof RequestException) {
            return response()->json([
                'message' => 'The AI provider rejected the request.',
                'status' => $exception->response->status(),
            ], 502);
        }

        if ($exception instanceof \RuntimeException) {
            return response()->json(['message' => $exception->getMessage()], 502);
        }

        throw $exception;
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(AiAnalysis $analysis): array
    {
        return [
            'id' => $analysis->id,
            'summary_message' => $analysis->summary_message,
            'recommended_method' => $analysis->recommended_method?->value,
            'method_label' => $analysis->recommended_method?->label(),
            'method_reason' => $analysis->method_reason,
            'first_action' => $analysis->first_action,
            'is_applied' => (bool) $analysis->is_applied,
            'created_at' => $analysis->created_at?->toIso8601String(),
            'profile' => data_get($analysis->extracted_payload, 'profile'),
            'metrics' => data_get($analysis->extracted_payload, 'metrics'),
        ];
    }
}
