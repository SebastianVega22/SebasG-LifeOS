<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\AiNotConfiguredException;
use App\Http\Controllers\Controller;
use App\Models\AiAnalysis;
use App\Models\User;
use App\Services\AiAssistantService;
use App\Services\FinancialAdvisorAiService;
use App\Services\ModuleGuideAiService;
use App\Support\CacheKeys;
use App\Support\Money;
use App\Support\SafeLogger;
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
        private readonly AiAssistantService $assistant,
        private readonly ModuleGuideAiService $guides,
    ) {}

    public function autoGuide(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'section' => ['required', 'in:vehicle,documents'],
            'text' => ['required', 'string', 'min:3', 'max:3000'],
            'context' => ['sometimes', 'array'],
        ]);

        try {
            $result = $this->guides->extractAuto(
                $user,
                (string) $data['section'],
                (string) $data['text'],
                is_array($data['context'] ?? null) ? $data['context'] : [],
            );
        } catch (\Throwable $exception) {
            return $this->aiFailure($exception);
        }

        return response()->json(['data' => $result]);
    }

    public function calendarGuide(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'section' => ['required', 'in:pillars,week'],
            'text' => ['required', 'string', 'min:3', 'max:3000'],
            'context' => ['sometimes', 'array'],
        ]);

        try {
            $result = $this->guides->extractCalendar(
                $user,
                (string) $data['section'],
                (string) $data['text'],
                is_array($data['context'] ?? null) ? $data['context'] : [],
            );
        } catch (\Throwable $exception) {
            return $this->aiFailure($exception);
        }

        return response()->json(['data' => $result]);
    }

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

    public function assistant(Request $request): JsonResponse
    {
        $user = $request->user();

        $data = $request->validate([
            'message' => ['required', 'string', 'min:1', 'max:3000'],
            'language' => ['sometimes', 'in:en,es,pt'],
        ]);

        try {
            $result = $this->assistant->chat(
                $user,
                (string) $data['message'],
                $data['language'] ?? null,
            );
        } catch (\Throwable $exception) {
            return $this->aiFailure($exception);
        }

        return response()->json(['data' => $result]);
    }

    public function assistantHistory(Request $request): JsonResponse
    {
        return response()->json([
            'data' => $this->assistant->history($request->user()),
        ]);
    }

    public function guideExtract(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($locked = $this->guideLockedResponse($user)) {
            return $locked;
        }

        $data = $request->validate([
            'section' => ['required', 'in:income,expenses,debts,accounts,payments'],
            'text' => ['required', 'string', 'min:3', 'max:3000'],
            'context' => ['sometimes', 'array'],
            'history' => ['sometimes', 'array', 'max:40'],
            'history.*.role' => ['required', 'in:user,assistant'],
            'history.*.content' => ['required', 'string', 'max:3000'],
        ]);

        try {
            $result = $this->advisor->extractSection(
                $user,
                (string) $data['section'],
                (string) $data['text'],
                is_array($data['context'] ?? null) ? $data['context'] : [],
                is_array($data['history'] ?? null) ? $data['history'] : [],
            );
        } catch (\Throwable $exception) {
            return $this->aiFailure($exception);
        }

        return response()->json(['data' => $result]);
    }

    public function guideRecommend(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($locked = $this->guideLockedResponse($user)) {
            return $locked;
        }

        $data = $request->validate($this->profileRules());
        $result = $this->advisor->recommendProfile($user, $data['profile']);

        $analysis = $user->aiAnalyses()->create([
            'raw_story' => 'Perfil capturado en la Guía: '.json_encode($result['profile'], JSON_UNESCAPED_UNICODE),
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

        return response()->json(['data' => $this->payload($analysis)], 201);
    }

    public function commit(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($locked = $this->guideLockedResponse($user)) {
            return $locked;
        }

        $rules = $this->profileRules();
        $rules['analysis_id'] = [
            'required',
            'integer',
            Rule::exists('ai_analyses', 'id')->where('user_id', $user->id),
        ];

        $data = $request->validate($rules);

        $analysis = $user->aiAnalyses()->findOrFail($data['analysis_id']);

        if ($analysis->is_applied) {
            throw ValidationException::withMessages([
                'analysis_id' => 'This analysis was already applied.',
            ]);
        }

        $counts = DB::transaction(function () use ($user, $analysis, $data): array {
            $profile = $data['profile'];

            $settings = $user->settingsWithDefaults();
            $settingsChanged = false;

            if (array_key_exists('occupation', $profile)) {
                $settings['occupation'] = trim((string) ($profile['occupation'] ?? ''));
                $settingsChanged = true;
            }

            if (array_key_exists('income_cycle', $profile)) {
                $settings['income_cycle'] = (string) $profile['income_cycle'];
                $settingsChanged = true;
            }

            if (
                array_key_exists('income_cycle', $profile)
                || array_key_exists('payday_first', $profile)
                || array_key_exists('payday_second', $profile)
            ) {
                $cycle = (string) ($settings['income_cycle'] ?? 'monthly');
                if ($cycle === 'biweekly') {
                    $existingPaydays = is_array($settings['paydays'] ?? null) ? $settings['paydays'] : [];
                    $first = (int) ($profile['payday_first'] ?? ($existingPaydays[0] ?? 15));
                    $second = (int) ($profile['payday_second'] ?? ($existingPaydays[1] ?? 30));
                    $settings['paydays'] = [$first, $second];
                } else {
                    $settings['paydays'] = [];
                }
                $settingsChanged = true;
            }

            if ($settingsChanged) {
                $user->forceFill(['settings' => $settings])->save();
            }

            $incomeCycle = (string) ($settings['income_cycle'] ?? 'monthly');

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
                        'is_credit_card' => (bool) ($debt['is_credit_card'] ?? false),
                        'credit_limit' => isset($debt['credit_limit']) && is_numeric($debt['credit_limit'])
                            ? Money::normalize($debt['credit_limit'])
                            : null,
                        'emotional_stress_level' => (int) ($debt['emotional_stress_level'] ?? 3),
                        'is_flexible' => (bool) ($debt['is_flexible'] ?? false),
                        'keep_after_payoff' => (bool) ($debt['keep_after_payoff'] ?? true),
                        'priority_order' => $index + 1,
                        'status' => 'active',
                    ],
                );

                $debts++;
            }

            $recurrings = 0;
            $defaultAccount = $user->financialAccounts()->orderBy('id')->first();

            foreach ($data['recurring_payments'] ?? [] as $template) {
                $type = ($template['type'] ?? 'expense') === 'debt_payment' ? 'debt_payment' : 'expense';
                $method = $type === 'debt_payment'
                    ? 'account'
                    : ((($template['payment_method'] ?? 'account') === 'credit_card') ? 'credit_card' : 'account');

                $accountId = null;
                $cardDebtId = null;
                $debtId = null;

                if ($type === 'debt_payment') {
                    $targetDebt = $user->debts()->where('name', (string) ($template['debt_name'] ?? ''))->first();

                    if ($targetDebt === null) {
                        throw ValidationException::withMessages([
                            'recurring_payments' => 'Debt not found for payment "'.($template['name'] ?? '').'".',
                        ]);
                    }

                    $debtId = $targetDebt->id;
                    $account = $defaultAccount;

                    if (! empty($template['account_name'])) {
                        $account = $user->financialAccounts()->where('name', $template['account_name'])->first() ?? $account;
                    }

                    if ($account === null) {
                        throw ValidationException::withMessages([
                            'recurring_payments' => 'An account is required to pay "'.($template['name'] ?? '').'".',
                        ]);
                    }

                    $accountId = $account->id;
                } elseif ($method === 'credit_card') {
                    $card = $user->debts()
                        ->where('is_credit_card', true)
                        ->where('name', (string) ($template['card_name'] ?? ''))
                        ->first();

                    if ($card === null) {
                        throw ValidationException::withMessages([
                            'recurring_payments' => 'Credit card not found for payment "'.($template['name'] ?? '').'".',
                        ]);
                    }

                    $cardDebtId = $card->id;
                } else {
                    $account = $defaultAccount;

                    if (! empty($template['account_name'])) {
                        $account = $user->financialAccounts()->where('name', $template['account_name'])->first() ?? $account;
                    }

                    if ($account === null) {
                        throw ValidationException::withMessages([
                            'recurring_payments' => 'An account is required to pay "'.($template['name'] ?? '').'".',
                        ]);
                    }

                    $accountId = $account->id;
                }

                $categoryId = null;

                if (isset($template['category_id']) && is_numeric($template['category_id'])) {
                    $categoryId = $user->budgetCategories()->whereKey((int) $template['category_id'])->value('id');
                }

                $categoryName = trim((string) ($template['category_name'] ?? ''));

                if ($categoryId === null && $categoryName !== '') {
                    $categoryId = $user->budgetCategories()->where('name', $categoryName)->value('id');
                }

                $paycheck = null;

                if ($incomeCycle === 'biweekly') {
                    $paycheck = (int) ($template['paycheck'] ?? 0);

                    if (! in_array($paycheck, [1, 2], true)) {
                        throw ValidationException::withMessages([
                            'recurring_payments' => 'Select the paycheck for payment "'.($template['name'] ?? '').'".',
                        ]);
                    }
                }

                $user->recurringPayments()->updateOrCreate(
                    ['name' => $template['name']],
                    [
                        'type' => $type,
                        'amount' => Money::normalize($template['amount']),
                        'category_id' => $categoryId,
                        'day_of_month' => $template['day_of_month'] ?? $template['due_day'] ?? null,
                        'paycheck' => $paycheck,
                        'payment_method' => $method,
                        'account_id' => $accountId,
                        'card_debt_id' => $cardDebtId,
                        'debt_id' => $debtId,
                        'installments' => max(1, min(60, (int) ($template['installments'] ?? 1))),
                        'is_active' => true,
                    ],
                );

                $recurrings++;
            }

            $analysis->update(['is_applied' => true]);

            return [
                'accounts' => $accounts,
                'budgets' => $budgets,
                'debts' => $debts,
                'recurring_payments' => $recurrings,
            ];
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

    /**
     * @return array<string, mixed>
     */
    private function profileRules(): array
    {
        return [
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
            'profile.income_cycle' => ['sometimes', 'in:monthly,biweekly,weekly'],
            'profile.payday_first' => ['sometimes', 'nullable', 'integer', 'between:1,31'],
            'profile.payday_second' => ['sometimes', 'nullable', 'integer', 'between:1,31'],
            'profile.debts' => ['sometimes', 'array', 'max:100'],
            'profile.debts.*.name' => ['required_with:profile.debts', 'string', 'max:255'],
            'profile.debts.*.creditor_type' => ['required_with:profile.debts', 'in:bank,neobank,cooperative,family,informal'],
            'profile.debts.*.is_credit_card' => ['sometimes', 'boolean'],
            'profile.debts.*.credit_limit' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:9999999999999'],
            'profile.debts.*.current_balance' => ['sometimes', 'numeric', 'min:0', 'max:9999999999999'],
            'profile.debts.*.interest_rate_ea' => ['sometimes', 'nullable', 'numeric', 'between:0,100'],
            'profile.debts.*.min_payment' => ['sometimes', 'numeric', 'min:0', 'max:9999999999999'],
            'profile.debts.*.emotional_stress_level' => ['sometimes', 'integer', 'between:1,5'],
            'profile.debts.*.keep_after_payoff' => ['sometimes', 'boolean'],
            'profile.debts.*.is_flexible' => ['sometimes', 'boolean'],
            'recurring_payments' => ['sometimes', 'array', 'max:60'],
            'recurring_payments.*.name' => ['required_with:recurring_payments', 'string', 'max:255'],
            'recurring_payments.*.type' => ['sometimes', 'in:expense,debt_payment'],
            'recurring_payments.*.amount' => ['required_with:recurring_payments', 'numeric', 'gt:0', 'max:9999999999999'],
            'recurring_payments.*.category_id' => ['sometimes', 'nullable', 'integer'],
            'recurring_payments.*.day_of_month' => ['sometimes', 'nullable', 'integer', 'between:1,31'],
            'recurring_payments.*.due_day' => ['sometimes', 'nullable', 'integer', 'between:1,31'],
            'recurring_payments.*.paycheck' => ['sometimes', 'nullable', 'integer', 'in:1,2'],
            'recurring_payments.*.payment_method' => ['sometimes', 'in:account,credit_card'],
            'recurring_payments.*.category_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'recurring_payments.*.account_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'recurring_payments.*.card_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'recurring_payments.*.debt_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'recurring_payments.*.installments' => ['sometimes', 'integer', 'between:1,60'],
        ];
    }

    private function guideLockedResponse(User $user): ?JsonResponse
    {
        if ($user->financialAccounts()->exists()) {
            return response()->json([
                'message' => 'The initial Guide is locked because your financial profile is already loaded.',
            ], 409);
        }

        return null;
    }

    private function aiFailure(\Throwable $exception): JsonResponse
    {
        SafeLogger::error('AI request failed', [
            'exception' => $exception::class,
            'status' => $exception instanceof RequestException ? $exception->response->status() : null,
            'error' => $exception->getMessage(),
        ]);

        if ($exception instanceof AiNotConfiguredException) {
            return response()->json([
                'message' => 'El asistente de IA no está disponible en este momento. Intenta más tarde.',
            ], 503);
        }

        if ($exception instanceof ConnectionException) {
            return response()->json([
                'message' => 'El asistente de IA tardó demasiado en responder. Intenta de nuevo en unos minutos.',
            ], 504);
        }

        if ($exception instanceof RequestException) {
            return response()->json([
                'message' => 'No pude procesar tu solicitud con IA en este momento. Intenta de nuevo en unos minutos.',
            ], 502);
        }

        if ($exception instanceof \RuntimeException) {
            return response()->json([
                'message' => 'No pude procesar tu solicitud con IA en este momento. Intenta de nuevo en unos minutos.',
            ], 502);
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
