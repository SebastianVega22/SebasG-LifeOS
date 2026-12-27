<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\DebtStrategy;
use App\Http\Controllers\Controller;
use App\Models\Debt;
use App\Models\Transaction;
use App\Services\DebtProjectionService;
use App\Services\DebtSettlementService;
use App\Services\FinanceRecommendationService;
use App\Services\FinanceSummaryService;
use App\Services\FinanceTransactionService;
use App\Support\CacheKeys;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class FinanceController extends Controller
{
    public function __construct(
        private readonly FinanceSummaryService $summary,
        private readonly DebtProjectionService $projections,
        private readonly DebtSettlementService $settlements,
        private readonly FinanceTransactionService $transactions,
    ) {}

    public function dashboard(Request $request): JsonResponse
    {
        $user = $request->user();

        $data = Cache::remember(
            CacheKeys::dashboard($user->id),
            CacheKeys::DASHBOARD_TTL,
            fn (): array => $this->summary->summary($user),
        );

        return response()->json(['data' => $data]);
    }

    public function recommendations(Request $request, FinanceRecommendationService $recommendations): JsonResponse
    {
        return response()->json([
            'data' => $recommendations->forUser($request->user()),
        ]);
    }

    public function debts(Request $request): JsonResponse
    {
        $user = $request->user();
        $settings = $user->settingsWithDefaults();
        $strategy = $this->strategy($settings);
        $summary = $this->summary->summary($user);
        $debts = $user->debts()->orderBy('priority_order')->orderBy('id')->get();

        $projection = $this->projections->project(
            $debts,
            $summary['attack_power'],
            $strategy,
            $settings['debt_engine'] ?? [],
        );

        $rank = [];

        foreach ($projection['order'] as $index => $item) {
            if ($item['id'] !== null) {
                $rank[$item['id']] = $index + 1;
            }
        }

        return response()->json([
            'data' => [
                'strategy' => $strategy->value,
                'attack_power' => $summary['attack_power'],
                'total_balance' => $summary['debt']['total_balance'],
                'debts' => $debts->map(
                    fn (Debt $debt): array => $this->debtPayload($debt) + [
                        'projection_rank' => $rank[$debt->id] ?? null,
                    ],
                )->all(),
            ],
        ]);
    }

    public function storeDebt(Request $request): JsonResponse
    {
        $user = $request->user();

        $data = $request->validate($this->debtRules());

        $debt = $user->debts()->create($this->normalizeDebtData($data) + [
            'initial_balance' => Money::normalize($data['current_balance']),
            'current_balance' => Money::normalize($data['current_balance']),
            'status' => 'active',
            'priority_order' => $data['priority_order']
                ?? (int) $user->debts()->max('priority_order') + 1,
        ]);

        CacheKeys::forgetFinance($user->id);

        return response()->json(['data' => $this->debtPayload($debt)], 201);
    }

    public function updateDebt(Request $request, int $debtId): JsonResponse
    {
        $user = $request->user();
        $debt = $user->debts()->findOrFail($debtId);

        $data = $request->validate($this->debtRules(partial: true));

        $debt->update($this->normalizeDebtData($data));

        CacheKeys::forgetFinance($user->id);

        return response()->json(['data' => $this->debtPayload($debt->refresh())]);
    }

    public function destroyDebt(Request $request, int $debtId): JsonResponse|Response
    {
        $user = $request->user();
        $debt = $user->debts()->findOrFail($debtId);

        $debt->delete();

        CacheKeys::forgetFinance($user->id);

        return response()->noContent();
    }

    public function projection(Request $request): JsonResponse
    {
        $user = $request->user();
        $settings = $user->settingsWithDefaults();

        $data = $request->validate([
            'strategy' => ['sometimes', Rule::in(DebtStrategy::values())],
            'attack_power' => ['sometimes', 'numeric', 'min:0', 'max:9999999999999'],
        ]);

        $strategy = DebtStrategy::tryFrom((string) ($data['strategy'] ?? $settings['debt_strategy']))
            ?? DebtStrategy::Snowball;

        $attackPower = isset($data['attack_power'])
            ? Money::normalize($data['attack_power'])
            : $this->summary->summary($user)['attack_power'];

        $project = fn (): array => $this->projections->project(
            $user->debts()->get(),
            $attackPower,
            $strategy,
            $settings['debt_engine'] ?? [],
        );

        $projection = isset($data['attack_power'])
            ? $project()
            : Cache::remember(
                CacheKeys::projection($user->id, $strategy->value),
                CacheKeys::PROJECTION_TTL,
                $project,
            );

        return response()->json(['data' => $projection]);
    }

    public function closeProtocol(Request $request, int $debtId): JsonResponse
    {
        $user = $request->user();
        $debt = $user->debts()->findOrFail($debtId);

        if ($debt->keep_after_payoff) {
            throw ValidationException::withMessages([
                'debt' => 'This product is marked to stay open after payoff.',
            ]);
        }

        if (Money::isPositive(Money::normalize($debt->current_balance))) {
            throw ValidationException::withMessages([
                'debt' => 'Pay the full balance before closing the product.',
            ]);
        }

        $task = DB::transaction(function () use ($user, $debt) {
            $debt->update(['status' => 'closed']);

            return $this->settlements->registerCloseProtocol($user, $debt);
        });

        CacheKeys::forgetFinance($user->id);

        return response()->json([
            'data' => $this->debtPayload($debt->refresh()) + [
                'close_protocol_task' => $task?->only(['id', 'title', 'task_date', 'status']),
            ],
        ]);
    }

    public function storeTransaction(Request $request): JsonResponse
    {
        $user = $request->user();

        $data = $request->validate([
            'account_id' => [
                'nullable',
                'integer',
                Rule::exists('financial_accounts', 'id')->where('user_id', $user->id),
            ],
            'card_id' => [
                'nullable',
                'integer',
                Rule::exists('debts', 'id')->where('user_id', $user->id),
            ],
            'category_id' => [
                'nullable',
                'integer',
                Rule::exists('budget_categories', 'id')->where('user_id', $user->id),
            ],
            'debt_id' => [
                'nullable',
                'integer',
                Rule::exists('debts', 'id')->where('user_id', $user->id),
            ],
            'type' => ['required', 'in:income,expense,debt_payment'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:9999999999999'],
            'transaction_date' => ['required', 'date_format:Y-m-d'],
            'description' => ['required', 'string', 'max:255'],
            'is_extraordinary' => ['sometimes', 'boolean'],
            'installments' => ['sometimes', 'integer', 'between:1,60'],
        ]);

        if ($data['type'] === 'income' && empty($data['account_id'])) {
            throw ValidationException::withMessages([
                'account_id' => 'An account is required for income and expenses.',
            ]);
        }

        if ($data['type'] === 'expense') {
            if (empty($data['account_id']) && empty($data['card_id'])) {
                throw ValidationException::withMessages([
                    'account_id' => 'An account is required for income and expenses.',
                ]);
            }

            if (! empty($data['account_id']) && ! empty($data['card_id'])) {
                throw ValidationException::withMessages([
                    'card_id' => 'Choose either an account or a credit card, not both.',
                ]);
            }
        }

        if ($data['type'] === 'debt_payment' && empty($data['debt_id'])) {
            throw ValidationException::withMessages([
                'debt_id' => 'A debt is required for debt payments.',
            ]);
        }

        if ($data['type'] !== 'expense') {
            unset($data['card_id'], $data['installments']);
        }

        $result = $this->transactions->record($user, $data);

        CacheKeys::forgetFinance($user->id);

        return response()->json([
            'data' => [
                'transaction' => $this->transactionPayload($result['transaction']),
                'account' => $result['account'] === null ? null : [
                    'id' => $result['account']->id,
                    'balance' => Money::normalize($result['account']->balance),
                ],
                'debt' => $result['debt'] === null ? null : $this->debtPayload($result['debt']),
                'installment_plan' => $result['plan'] === null ? null : [
                    'id' => $result['plan']->id,
                    'description' => $result['plan']->description,
                    'total_amount' => Money::normalize($result['plan']->total_amount),
                    'installments_count' => (int) $result['plan']->installments_count,
                    'installment_amount' => Money::normalize($result['plan']->installment_amount),
                    'remaining_installments' => (int) $result['plan']->remaining_installments,
                    'started_month' => $result['plan']->started_month,
                ],
                'close_protocol_task' => $result['task']?->only(['id', 'title', 'task_date', 'status']),
            ],
        ], 201);
    }

    public function transactions(Request $request): JsonResponse
    {
        $user = $request->user();

        $transactions = $user->transactions()
            ->with(['account:id,name', 'category:id,name', 'debt:id,name'])
            ->orderByDesc('transaction_date')
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        return response()->json([
            'data' => $transactions->map(fn (Transaction $transaction): array => $this->transactionPayload($transaction) + [
                'account' => $transaction->account?->only(['id', 'name']),
                'category' => $transaction->category?->only(['id', 'name']),
                'debt' => $transaction->debt?->only(['id', 'name']),
            ])->all(),
        ]);
    }

    public function storeAccount(Request $request): JsonResponse
    {
        $user = $request->user();

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'type' => ['required', 'in:checking,savings,cash'],
            'balance' => ['sometimes', 'numeric', 'max:9999999999999'],
        ]);

        $account = $user->financialAccounts()->create([
            'name' => $data['name'],
            'type' => $data['type'],
            'balance' => Money::normalize($data['balance'] ?? 0),
            'is_active' => true,
        ]);

        CacheKeys::forgetFinance($user->id);

        return response()->json([
            'data' => [
                'id' => $account->id,
                'name' => $account->name,
                'type' => $account->type,
                'balance' => Money::normalize($account->balance),
                'is_active' => (bool) $account->is_active,
            ],
        ], 201);
    }

    public function storeBudget(Request $request): JsonResponse
    {
        $user = $request->user();

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'type' => ['required', 'in:fixed_expense,variable_expense,leisure_rewards'],
            'monthly_limit' => ['required', 'numeric', 'min:0', 'max:9999999999999'],
            'alert_pct' => ['sometimes', 'integer', 'between:1,100'],
        ]);

        $category = $user->budgetCategories()->create([
            'name' => $data['name'],
            'type' => $data['type'],
            'monthly_limit' => Money::normalize($data['monthly_limit']),
            'alert_pct' => $data['alert_pct'] ?? 80,
        ]);

        CacheKeys::forgetFinance($user->id);

        return response()->json([
            'data' => [
                'id' => $category->id,
                'name' => $category->name,
                'type' => $category->type,
                'monthly_limit' => Money::normalize($category->monthly_limit),
                'alert_pct' => (int) $category->alert_pct,
            ],
        ], 201);
    }

    /**
     * @return array<string, mixed>
     */
    private function debtRules(bool $partial = false): array
    {
        $required = $partial ? 'sometimes' : 'required';

        return [
            'name' => [$required, 'string', 'max:255'],
            'creditor_type' => [$required, 'in:bank,neobank,cooperative,family,informal'],
            'is_credit_card' => ['sometimes', 'boolean'],
            'credit_limit' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:9999999999999'],
            'current_balance' => [$required, 'numeric', 'min:0', 'max:9999999999999'],
            'initial_balance' => ['sometimes', 'numeric', 'min:0', 'max:9999999999999'],
            'interest_rate_ea' => ['sometimes', 'numeric', 'between:0,100'],
            'min_payment' => ['sometimes', 'numeric', 'min:0', 'max:9999999999999'],
            'due_day' => ['sometimes', 'nullable', 'integer', 'between:1,31'],
            'emotional_stress_level' => ['sometimes', 'integer', 'between:1,5'],
            'is_flexible' => ['sometimes', 'boolean'],
            'keep_after_payoff' => ['sometimes', 'boolean'],
            'priority_order' => ['sometimes', 'integer', 'min:1'],
            'status' => ['sometimes', 'in:active,paid_off,closed'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normalizeDebtData(array $data): array
    {
        $money = ['current_balance', 'initial_balance', 'interest_rate_ea', 'min_payment', 'credit_limit'];

        foreach ($money as $key) {
            if (array_key_exists($key, $data)) {
                $data[$key] = $data[$key] === null ? null : Money::normalize($data[$key]);
            }
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function debtPayload(Debt $debt): array
    {
        return [
            'id' => $debt->id,
            'name' => $debt->name,
            'creditor_type' => $debt->creditor_type,
            'is_credit_card' => (bool) $debt->is_credit_card,
            'credit_limit' => $debt->credit_limit === null ? null : Money::normalize($debt->credit_limit),
            'initial_balance' => Money::normalize($debt->initial_balance),
            'current_balance' => Money::normalize($debt->current_balance),
            'interest_rate_ea' => Money::normalize($debt->interest_rate_ea),
            'min_payment' => Money::normalize($debt->min_payment),
            'due_day' => $debt->due_day === null ? null : (int) $debt->due_day,
            'emotional_stress_level' => (int) $debt->emotional_stress_level,
            'is_flexible' => (bool) $debt->is_flexible,
            'keep_after_payoff' => (bool) $debt->keep_after_payoff,
            'priority_order' => (int) $debt->priority_order,
            'status' => $debt->status,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function transactionPayload(Transaction $transaction): array
    {
        return [
            'id' => $transaction->id,
            'type' => $transaction->type,
            'amount' => Money::normalize($transaction->amount),
            'transaction_date' => $transaction->transaction_date->toDateString(),
            'description' => $transaction->description,
            'is_extraordinary' => (bool) $transaction->is_extraordinary,
            'account_id' => $transaction->account_id,
            'category_id' => $transaction->category_id,
            'debt_id' => $transaction->debt_id,
            'installments' => (int) $transaction->installments,
        ];
    }

    private function strategy(array $settings): DebtStrategy
    {
        return DebtStrategy::tryFrom((string) $settings['debt_strategy']) ?? DebtStrategy::Snowball;
    }
}
