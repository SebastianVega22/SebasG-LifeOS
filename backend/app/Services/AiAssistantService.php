<?php

namespace App\Services;

use App\Enums\DebtStrategy;
use App\Models\AiAssistantMessage;
use App\Models\BudgetCategory;
use App\Models\Debt;
use App\Models\FinancialAccount;
use App\Models\InstallmentPlan;
use App\Models\RecurringPayment;
use App\Models\User;
use App\Support\CacheKeys;
use App\Support\Money;
use App\Support\SafeLogger;
use App\Support\TextVectorizer;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Applies natural-language dashboard actions and keeps a vectorized memory of
 * the conversation so the provider receives relevant past context.
 */
final class AiAssistantService
{
    public function __construct(
        private readonly FinancialAdvisorAiService $advisor,
        private readonly FinanceTransactionService $transactions,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function chat(User $user, string $message, ?string $language = null): array
    {
        $message = trim($message);
        $language = in_array($language, ['en', 'es', 'pt'], true) ? $language : 'es';
        $snapshot = $this->snapshot($user);

        $recent = $user->aiAssistantMessages()
            ->orderByDesc('id')
            ->limit(10)
            ->get()
            ->reverse()
            ->values();

        $history = $recent
            ->map(fn (AiAssistantMessage $item): array => [
                'role' => $item->role,
                'content' => $item->content,
            ])
            ->all();

        $memories = $this->recall($user, $message);

        $result = $this->advisor->dashboardAssistant(
            $user,
            $message,
            $history,
            $memories,
            $snapshot,
            $language,
        );

        $actionResults = [];

        foreach ($result['actions'] as $action) {
            try {
                $summary = $this->executeAction($user, $action, $language);
                $actionResults[] = [
                    'type' => $action['type'],
                    'ok' => true,
                    'summary' => $summary,
                ];
            } catch (ValidationException $exception) {
                $actionResults[] = [
                    'type' => $action['type'],
                    'ok' => false,
                    'error' => collect($exception->errors())->flatten()->first() ?: $exception->getMessage(),
                ];
            } catch (\Throwable $exception) {
                SafeLogger::error('Assistant action failed', [
                    'action' => $action['type'] ?? 'unknown',
                    'error' => $exception->getMessage(),
                ]);

                $actionResults[] = [
                    'type' => $action['type'],
                    'ok' => false,
                    'error' => 'No pude completar esta acción en este momento.',
                ];
            }
        }

        if ($actionResults !== []) {
            CacheKeys::forgetFinance($user->id);
        }

        $failedActions = array_filter($actionResults, fn (array $item): bool => ! ($item['ok'] ?? false));
        $successfulActions = array_filter($actionResults, fn (array $item): bool => (bool) ($item['ok'] ?? false));
        $failedErrors = collect($failedActions)->pluck('error')->filter()->implode(' ');
        $asksForAccount = (bool) preg_match('/de\s+qu[eé]\s+cuenta|which\s+account|qual\s+conta|de\s+qual\s+conta/iu', $result['reply']);
        $asksForCard = (bool) preg_match('/qu[eé]\s+tarjeta|con\s+qu[eé]\s+tarjeta|which\s+card|qual\s+cart[aã]o/iu', $result['reply']);
        $missingAccount = str_contains($failedErrors, 'Necesito saber de qué cuenta') || str_contains($failedErrors, 'No encontré la cuenta');
        $missingCard = str_contains($failedErrors, 'Necesito saber con qué tarjeta') || str_contains($failedErrors, 'No encontré la tarjeta');

        $reply = $result['reply'];
        $requestsAccounts = (bool) preg_match('/\b(cuentas?|saldos?|accounts?|balances?|contas?)\b/iu', $message);
        $requestsCards = (bool) preg_match('/\b(tarjetas?|cards?|cart[oõ]es?)\b/iu', $message);
        $requestsDebts = (bool) preg_match('/\b(deudas?|debts?|d[ií]vidas?)\b/iu', $message);

        if ($successfulActions === [] && ($missingAccount || $asksForAccount)) {
            $reply = $this->accountPromptReply($user, $language);
        } elseif ($successfulActions === [] && ($missingCard || $asksForCard)) {
            $reply = $this->cardPromptReply($user, $language);
        } elseif ($actionResults === [] && ($requestsAccounts || $requestsCards || $requestsDebts)) {
            $parts = [];
            if ($requestsAccounts) {
                $parts[] = $this->accountsSummaryReply($user, $language);
            }
            if ($requestsCards) {
                $parts[] = $this->cardsSummaryReply($user, $language);
            }
            if ($requestsDebts) {
                $parts[] = $this->debtsSummaryReply($user, $language);
            }
            $reply = implode("\n", $parts);
        } elseif ($failedActions !== []) {
            $warning = match ($language) {
                'en' => 'Some changes could not be applied; review the details below.',
                'pt' => 'Algumas alterações não puderam ser aplicadas; veja os detalhes abaixo.',
                default => 'Algunos cambios no se pudieron aplicar; revisa el detalle abajo.',
            };
            $reply = trim($reply."\n\n".$warning);
        }

        $actionSummary = collect($actionResults)
            ->map(fn (array $item): string => ($item['ok'] ?? false)
                ? (string) ($item['summary'] ?? $item['type'])
                : (string) ($item['error'] ?? $item['type']))
            ->implode(' | ');

        $user->aiAssistantMessages()->create([
            'role' => 'user',
            'content' => $message,
            'embedding' => TextVectorizer::embed($message),
        ]);

        $user->aiAssistantMessages()->create([
            'role' => 'assistant',
            'content' => $reply,
            'actions' => $actionResults,
            'embedding' => TextVectorizer::embed($reply.' '.$actionSummary),
        ]);

        return [
            'reply' => $reply,
            'actions' => $actionResults,
            'applied' => count(array_filter($actionResults, fn (array $item): bool => (bool) ($item['ok'] ?? false))),
            'errors' => count($failedActions),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function history(User $user, int $limit = 40): array
    {
        return $user->aiAssistantMessages()
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->reverse()
            ->values()
            ->map(fn (AiAssistantMessage $item): array => $this->messagePayload($item))
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function messagePayload(AiAssistantMessage $message): array
    {
        return [
            'id' => $message->id,
            'role' => $message->role,
            'content' => $message->content,
            'actions' => $message->actions ?? [],
            'created_at' => $message->created_at?->toIso8601String(),
        ];
    }

    /**
     * @param  array<int, int>  $excludeIds
     * @return list<array<string, mixed>>
     */
    private function recall(User $user, string $query, array $excludeIds = [], int $limit = 5): array
    {
        $queryVector = TextVectorizer::embed($query);

        return $user->aiAssistantMessages()
            ->when($excludeIds !== [], fn ($builder) => $builder->whereNotIn('id', $excludeIds))
            ->whereNotNull('embedding')
            ->orderByDesc('id')
            ->limit(250)
            ->get()
            ->map(function (AiAssistantMessage $item) use ($queryVector): array {
                $score = TextVectorizer::cosine($queryVector, is_array($item->embedding) ? $item->embedding : []);
                $actionsSummary = collect($item->actions ?? [])
                    ->map(fn (mixed $action): string => is_array($action)
                        ? (string) (($action['ok'] ?? false) ? ($action['summary'] ?? '') : ($action['error'] ?? ''))
                        : '')
                    ->filter()
                    ->implode(' | ');

                return [
                    'role' => $item->role,
                    'content' => $item->content,
                    'actions_summary' => $actionsSummary,
                    'created_at' => $item->created_at?->toDateString() ?? '',
                    'score' => $score,
                ];
            })
            ->filter(fn (array $item): bool => $item['score'] >= 0.06)
            ->sortByDesc('score')
            ->take($limit)
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(User $user): array
    {
        $settings = $user->settingsWithDefaults();

        $accounts = $user->financialAccounts()
            ->orderBy('id')
            ->get()
            ->map(fn (FinancialAccount $account): array => [
                'id' => $account->id,
                'name' => $account->name,
                'type' => $account->type,
                'balance' => Money::normalize($account->balance),
                'is_active' => (bool) $account->is_active,
            ])
            ->all();

        $budgets = $user->budgetCategories()
            ->orderBy('id')
            ->get()
            ->map(fn (BudgetCategory $budget): array => [
                'id' => $budget->id,
                'name' => $budget->name,
                'type' => $budget->type,
                'monthly_limit' => Money::normalize($budget->monthly_limit),
                'alert_pct' => (int) $budget->alert_pct,
            ])
            ->all();

        $debts = $user->debts()
            ->orderBy('priority_order')
            ->orderBy('id')
            ->get()
            ->map(fn (Debt $debt): array => [
                'id' => $debt->id,
                'name' => $debt->name,
                'creditor_type' => $debt->creditor_type,
                'is_credit_card' => (bool) $debt->is_credit_card,
                'credit_limit' => $debt->credit_limit === null ? null : Money::normalize($debt->credit_limit),
                'current_balance' => Money::normalize($debt->current_balance),
                'interest_rate_ea' => Money::normalize($debt->interest_rate_ea),
                'min_payment' => Money::normalize($debt->min_payment),
                'emotional_stress_level' => (int) $debt->emotional_stress_level,
                'keep_after_payoff' => (bool) $debt->keep_after_payoff,
                'is_flexible' => (bool) $debt->is_flexible,
                'status' => $debt->status,
            ])
            ->all();

        $recurring = $user->recurringPayments()
            ->where('is_active', true)
            ->with(['account:id,name', 'cardDebt:id,name', 'debt:id,name'])
            ->orderBy('id')
            ->get()
            ->map(fn (RecurringPayment $payment): array => [
                'id' => $payment->id,
                'name' => $payment->name,
                'type' => $payment->type,
                'amount' => Money::normalize($payment->amount),
                'day_of_month' => $payment->day_of_month === null ? null : (int) $payment->day_of_month,
                'paycheck' => $payment->paycheck === null ? null : (int) $payment->paycheck,
                'payment_method' => $payment->payment_method,
                'account' => $payment->account?->name,
                'card' => $payment->cardDebt?->name,
                'debt' => $payment->debt?->name,
                'installments' => (int) $payment->installments,
            ])
            ->all();

        $plans = $user->installmentPlans()
            ->where('status', 'active')
            ->with('debt:id,name')
            ->orderBy('id')
            ->get()
            ->map(fn (InstallmentPlan $plan): array => [
                'id' => $plan->id,
                'description' => $plan->description,
                'card' => $plan->debt?->name,
                'installment_amount' => Money::normalize($plan->installment_amount),
                'next_amount' => Money::normalize($plan->nextInstallmentAmount()),
                'remaining_installments' => (int) $plan->remaining_installments,
                'remaining_amount' => Money::normalize($plan->remaining_amount),
                'started_month' => $plan->started_month,
                'last_paid_month' => $plan->last_paid_month,
            ])
            ->all();

        $transactions = $user->transactions()
            ->with(['account:id,name', 'debt:id,name'])
            ->orderByDesc('transaction_date')
            ->orderByDesc('id')
            ->limit(12)
            ->get()
            ->map(fn ($transaction): array => [
                'type' => $transaction->type,
                'amount' => Money::normalize($transaction->amount),
                'description' => $transaction->description,
                'transaction_date' => $transaction->transaction_date?->toDateString(),
                'account' => $transaction->account?->name,
                'debt' => $transaction->debt?->name,
                'is_extraordinary' => (bool) $transaction->is_extraordinary,
            ])
            ->all();

        return [
            'today' => now()->toDateString(),
            'current_month' => now()->format('Y-m'),
            'currency' => $settings['currency'],
            'settings' => [
                'occupation' => $settings['occupation'] ?? '',
                'currency' => $settings['currency'],
                'income_cycle' => $settings['income_cycle'],
                'paydays' => $settings['paydays'] ?? [],
                'debt_strategy' => $settings['debt_strategy'],
                'pocket_budget' => Money::normalize($settings['pocket_budget'] ?? 0),
                'extra_income_rule' => $settings['extra_income_rule'] ?? [],
                'points_by_level' => $settings['points_by_level'] ?? [],
                'grace_window' => $settings['grace_window'] ?? [],
                'streak' => $settings['streak'] ?? [],
                'debt_engine' => $settings['debt_engine'] ?? [],
            ],
            'accounts' => $accounts,
            'budgets' => $budgets,
            'debts' => $debts,
            'recurring_payments' => $recurring,
            'installment_plans' => $plans,
            'recent_transactions' => $transactions,
        ];
    }

    /**
     * @param  array{type: string, target: ?string, data: array<string, mixed>}  $action
     */
    private function executeAction(User $user, array $action, string $language): string
    {
        return match ($action['type']) {
            'record_transaction' => $this->recordTransaction($user, $action['data']),
            'update_account' => $this->updateAccount($user, $action['target'], $action['data']),
            'create_account' => $this->createAccount($user, $action['data']),
            'update_budget' => $this->updateBudget($user, $action['target'], $action['data']),
            'create_budget' => $this->createBudget($user, $action['data']),
            'update_debt' => $this->updateDebt($user, $action['target'], $action['data']),
            'create_debt' => $this->createDebt($user, $action['data']),
            'update_settings' => $this->updateSettings($user, $action['data']),
            'create_recurring_payment' => $this->createRecurringPayment($user, $action['data']),
            'update_recurring_payment' => $this->updateRecurringPayment($user, $action['target'], $action['data']),
            'delete_recurring_payment' => $this->deleteRecurringPayment($user, $action['target']),
            'pay_recurring' => $this->payRecurring($user, $action['target'], $action['data']),
            'pay_installment' => $this->payInstallment($user, $action['target'], $action['data']),
            default => throw ValidationException::withMessages([
                'action' => "Unsupported action: {$action['type']}",
            ]),
        };
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function recordTransaction(User $user, array $data): string
    {
        $data = $this->validateActionData($data, [
            'type' => ['required', 'in:income,expense,debt_payment'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:9999999999999'],
            'description' => ['required', 'string', 'max:255'],
            'transaction_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'is_extraordinary' => ['sometimes', 'boolean'],
            'account' => ['sometimes', 'nullable', 'string'],
            'card' => ['sometimes', 'nullable', 'string'],
            'debt' => ['sometimes', 'nullable', 'string'],
            'category' => ['sometimes', 'nullable', 'string'],
            'installments' => ['sometimes', 'integer', 'between:1,60'],
        ]);

        $type = (string) $data['type'];
        $payload = [
            'type' => $type,
            'amount' => Money::normalize($data['amount']),
            'description' => trim((string) $data['description']),
            'transaction_date' => $data['transaction_date'] ?? now()->toDateString(),
            'is_extraordinary' => (bool) ($data['is_extraordinary'] ?? false),
        ];

        if (! empty($data['category'])) {
            $category = $this->findBudget($user, $data['category']);
            if ($category !== null) {
                $payload['category_id'] = $category->id;
            }
        }

        if ($type === 'income') {
            $account = $this->resolveAccount($user, $data['account'] ?? null);
            $payload['account_id'] = $account->id;
        } elseif ($type === 'debt_payment') {
            $debt = $this->resolveDebt($user, $data['debt'] ?? null);
            $payload['debt_id'] = $debt->id;
            $account = $this->resolveAccount($user, $data['account'] ?? null);
            $payload['account_id'] = $account->id;
        } elseif (! empty($data['card'])) {
            $card = $this->resolveCard($user, $data['card']);
            $payload['card_id'] = $card->id;
            $payload['installments'] = max(1, min(60, (int) ($data['installments'] ?? 1)));
        } else {
            $account = $this->resolveAccount($user, $data['account'] ?? null);
            $payload['account_id'] = $account->id;
        }

        $result = $this->transactions->record($user, $payload);
        $amount = Money::normalize($payload['amount']);
        $description = $payload['description'];

        return match ($type) {
            'income' => "Ingreso registrado: {$description} · {$amount}.",
            'debt_payment' => "Pago de deuda registrado: {$description} · {$amount}.",
            default => "Gasto registrado: {$description} · {$amount}.",
        };
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function updateAccount(User $user, ?string $target, array $data): string
    {
        $account = $this->resolveAccount($user, $target);
        $data = $this->validateActionData($data, [
            'name' => ['sometimes', 'string', 'max:255'],
            'type' => ['sometimes', 'in:checking,savings,cash'],
            'balance' => ['sometimes', 'numeric', 'min:0', 'max:9999999999999'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        if ($data === []) {
            throw ValidationException::withMessages(['data' => 'Indica qué valor de la cuenta quieres actualizar.']);
        }

        if (array_key_exists('name', $data)) {
            $data['name'] = trim((string) $data['name']);
        }
        if (array_key_exists('balance', $data)) {
            $data['balance'] = Money::normalize($data['balance']);
        }

        $account->update($data);

        return "Cuenta actualizada: {$account->name}.".(array_key_exists('balance', $data) ? " Saldo: {$data['balance']}." : '');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function createAccount(User $user, array $data): string
    {
        $data = $this->validateActionData($data, [
            'name' => ['required', 'string', 'max:255'],
            'type' => ['required', 'in:checking,savings,cash'],
            'balance' => ['sometimes', 'numeric', 'min:0', 'max:9999999999999'],
        ]);

        $account = $user->financialAccounts()->create([
            'name' => trim((string) $data['name']),
            'type' => $data['type'],
            'balance' => Money::normalize($data['balance'] ?? 0),
            'is_active' => true,
        ]);

        return "Cuenta creada: {$account->name}.";
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function updateBudget(User $user, ?string $target, array $data): string
    {
        $budget = $this->findBudget($user, $target);
        if ($budget === null) {
            throw ValidationException::withMessages(['target' => 'No encontré ese presupuesto.']);
        }

        $data = $this->validateActionData($data, [
            'name' => ['sometimes', 'string', 'max:255'],
            'type' => ['sometimes', 'in:fixed_expense,variable_expense,leisure_rewards'],
            'monthly_limit' => ['sometimes', 'numeric', 'min:0', 'max:9999999999999'],
            'alert_pct' => ['sometimes', 'integer', 'between:1,100'],
        ]);

        if ($data === []) {
            throw ValidationException::withMessages(['data' => 'Indica qué valor del presupuesto quieres actualizar.']);
        }

        if (array_key_exists('name', $data)) {
            $data['name'] = trim((string) $data['name']);
        }
        if (array_key_exists('monthly_limit', $data)) {
            $data['monthly_limit'] = Money::normalize($data['monthly_limit']);
        }

        $budget->update($data);

        return "Presupuesto actualizado: {$budget->name}.";
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function createBudget(User $user, array $data): string
    {
        $data = $this->validateActionData($data, [
            'name' => ['required', 'string', 'max:255'],
            'type' => ['required', 'in:fixed_expense,variable_expense,leisure_rewards'],
            'monthly_limit' => ['required', 'numeric', 'min:0', 'max:9999999999999'],
            'alert_pct' => ['sometimes', 'integer', 'between:1,100'],
        ]);

        $budget = $user->budgetCategories()->create([
            'name' => trim((string) $data['name']),
            'type' => $data['type'],
            'monthly_limit' => Money::normalize($data['monthly_limit']),
            'alert_pct' => $data['alert_pct'] ?? 80,
        ]);

        return "Presupuesto creado: {$budget->name}.";
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function updateDebt(User $user, ?string $target, array $data): string
    {
        $debt = $this->findDebt($user, $target);
        if ($debt === null) {
            throw ValidationException::withMessages(['target' => 'No encontré esa deuda.']);
        }

        $data = $this->validateActionData($data, $this->debtRules(partial: true));

        if ($data === []) {
            throw ValidationException::withMessages(['data' => 'Indica qué valor de la deuda quieres actualizar.']);
        }

        $data = $this->normalizeDebtData($data);

        $resultingBalance = array_key_exists('current_balance', $data)
            ? Money::normalize($data['current_balance'])
            : Money::normalize($debt->current_balance);
        $resultingStatus = array_key_exists('status', $data) ? (string) $data['status'] : (string) $debt->status;

        if (Money::isPositive($resultingBalance) && $resultingStatus !== 'active') {
            $data['status'] = 'active';
        } elseif (
            ! Money::isPositive($resultingBalance)
            && array_key_exists('current_balance', $data)
            && ! array_key_exists('status', $data)
            && $debt->status === 'active'
        ) {
            $data['status'] = 'paid_off';
        }

        $debt->update($data);

        return "Deuda actualizada: {$debt->name}.".(array_key_exists('current_balance', $data)
            ? " Saldo: {$debt->current_balance}. Estado: {$debt->status}."
            : '');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function createDebt(User $user, array $data): string
    {
        $data = $this->validateActionData($data, $this->debtRules(partial: false));
        $data = $this->normalizeDebtData($data);

        if (Money::isPositive(Money::normalize($data['current_balance']))) {
            $data['status'] = 'active';
        }

        $debt = $user->debts()->create($data + [
            'name' => trim((string) $data['name']),
            'initial_balance' => Money::normalize($data['current_balance']),
            'current_balance' => Money::normalize($data['current_balance']),
            'status' => 'active',
            'priority_order' => (int) $user->debts()->max('priority_order') + 1,
        ]);

        return "Deuda creada: {$debt->name}.";
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function updateSettings(User $user, array $data): string
    {
        $data = $this->validateActionData($data, [
            'occupation' => ['sometimes', 'nullable', 'string', 'max:255'],
            'currency' => ['sometimes', 'string', 'size:3', 'uppercase'],
            'income_cycle' => ['sometimes', 'in:monthly,biweekly,weekly'],
            'paydays' => ['sometimes', 'array', 'max:2'],
            'paydays.*' => ['integer', 'between:1,31'],
            'debt_strategy' => ['sometimes', 'in:'.implode(',', DebtStrategy::values())],
            'pocket_budget' => ['sometimes', 'numeric', 'min:0', 'max:999999999'],
            'extra_income_rule' => ['sometimes', 'array'],
            'extra_income_rule.debt_pct' => ['sometimes', 'integer', 'between:0,100'],
            'extra_income_rule.leisure_pct' => ['sometimes', 'integer', 'between:0,100'],
            'debt_engine' => ['sometimes', 'array'],
            'debt_engine.consolidation_threshold_ea' => ['sometimes', 'numeric', 'between:0,100'],
            'debt_engine.consolidation_rate_ea' => ['sometimes', 'numeric', 'between:0,100'],
            'debt_engine.max_projection_months' => ['sometimes', 'integer', 'between:1,1200'],
            'points_by_level' => ['sometimes', 'array', 'size:4'],
            'points_by_level.*' => ['integer', 'between:0,10000'],
            'grace_window' => ['sometimes', 'array'],
            'grace_window.enabled' => ['sometimes', 'boolean'],
            'grace_window.until' => ['sometimes', 'date_format:H:i'],
            'streak' => ['sometimes', 'array'],
            'streak.days' => ['sometimes', 'integer', 'between:1,365'],
            'streak.min_completion_pct' => ['sometimes', 'integer', 'between:0,100'],
            'streak.multiplier' => ['sometimes', 'numeric', 'between:1,5'],
        ]);

        if ($data === []) {
            throw ValidationException::withMessages(['data' => 'Indica qué configuración quieres actualizar.']);
        }

        if (array_key_exists('pocket_budget', $data)) {
            $normalized = Money::normalize($data['pocket_budget']);
            $data['pocket_budget'] = str_ends_with($normalized, '.00') ? (int) $normalized : $normalized;
        }

        $current = $user->settingsWithDefaults();
        $settings = array_replace_recursive($current, $data);

        if (array_key_exists('paydays', $data)) {
            $settings['paydays'] = array_values(array_map('intval', $data['paydays']));
        }

        $cycle = (string) ($settings['income_cycle'] ?? 'monthly');

        if ($cycle === 'biweekly') {
            $rawPaydays = is_array($settings['paydays'] ?? null) ? $settings['paydays'] : [];
            $paydays = [];

            foreach ($rawPaydays as $day) {
                $day = (int) $day;
                if ($day >= 1 && $day <= 31 && ! in_array($day, $paydays, true)) {
                    $paydays[] = $day;
                }
            }

            $existingPaydays = is_array($current['paydays'] ?? null) ? $current['paydays'] : [];
            $paydays[0] ??= (int) ($existingPaydays[0] ?? 15);
            $paydays[1] ??= (int) ($existingPaydays[1] ?? 30);
            $settings['paydays'] = array_slice(array_values($paydays), 0, 2);
        } else {
            $settings['paydays'] = [];

            if ($user->recurringPayments()->whereNotNull('paycheck')->exists()) {
                $user->recurringPayments()->whereNotNull('paycheck')->update(['paycheck' => null]);
            }
        }

        $user->forceFill(['settings' => $settings])->save();

        return 'Configuración actualizada.';
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function createRecurringPayment(User $user, array $data): string
    {
        $data = $this->validateActionData($data, [
            'name' => ['required', 'string', 'max:255'],
            'type' => ['sometimes', 'in:expense,debt_payment'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:9999999999999'],
            'day_of_month' => ['sometimes', 'nullable', 'integer', 'between:1,31'],
            'paycheck' => ['sometimes', 'nullable', 'integer', 'in:1,2'],
            'payment_method' => ['sometimes', 'in:account,credit_card'],
            'account' => ['sometimes', 'nullable', 'string'],
            'card' => ['sometimes', 'nullable', 'string'],
            'debt' => ['sometimes', 'nullable', 'string'],
            'installments' => ['sometimes', 'integer', 'between:1,60'],
        ]);

        $incomeCycle = (string) ($user->settingsWithDefaults()['income_cycle'] ?? 'monthly');
        $paycheck = null;

        if ($incomeCycle === 'biweekly') {
            if (! in_array((int) ($data['paycheck'] ?? 0), [1, 2], true)) {
                throw ValidationException::withMessages([
                    'paycheck' => 'Necesito saber a qué quincena corresponde este pago.',
                ]);
            }

            $paycheck = (int) $data['paycheck'];
        }

        $type = ($data['type'] ?? 'expense') === 'debt_payment' ? 'debt_payment' : 'expense';
        $method = $type === 'debt_payment'
            ? 'account'
            : ((($data['payment_method'] ?? 'account') === 'credit_card') ? 'credit_card' : 'account');

        $accountId = null;
        $cardDebtId = null;
        $debtId = null;

        if ($type === 'debt_payment') {
            $debt = $this->resolveDebt($user, $data['debt'] ?? null);
            $account = $this->resolveAccount($user, $data['account'] ?? null);
            $debtId = $debt->id;
            $accountId = $account->id;
        } elseif ($method === 'credit_card') {
            $card = $this->resolveCard($user, $data['card'] ?? null);
            $cardDebtId = $card->id;
        } else {
            $account = $this->resolveAccount($user, $data['account'] ?? null);
            $accountId = $account->id;
        }

        $template = $user->recurringPayments()->create([
            'name' => trim((string) $data['name']),
            'type' => $type,
            'amount' => Money::normalize($data['amount']),
            'day_of_month' => $data['day_of_month'] ?? null,
            'paycheck' => $paycheck,
            'payment_method' => $method,
            'account_id' => $accountId,
            'card_debt_id' => $cardDebtId,
            'debt_id' => $debtId,
            'installments' => max(1, min(60, (int) ($data['installments'] ?? 1))),
            'is_active' => true,
        ]);

        return "Pago recurrente creado: {$template->name}.";
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function updateRecurringPayment(User $user, ?string $target, array $data): string
    {
        $template = $this->findRecurring($user, $target);
        if ($template === null) {
            throw ValidationException::withMessages(['target' => 'No encontré ese pago recurrente.']);
        }

        $data = $this->validateActionData($data, [
            'name' => ['sometimes', 'string', 'max:255'],
            'type' => ['sometimes', 'in:expense,debt_payment'],
            'amount' => ['sometimes', 'numeric', 'gt:0', 'max:9999999999999'],
            'day_of_month' => ['sometimes', 'nullable', 'integer', 'between:1,31'],
            'paycheck' => ['sometimes', 'nullable', 'integer', 'in:1,2'],
            'payment_method' => ['sometimes', 'in:account,credit_card'],
            'account' => ['sometimes', 'nullable', 'string'],
            'card' => ['sometimes', 'nullable', 'string'],
            'debt' => ['sometimes', 'nullable', 'string'],
            'installments' => ['sometimes', 'integer', 'between:1,60'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        if ($data === []) {
            throw ValidationException::withMessages(['data' => 'Indica qué valor del pago recurrente quieres actualizar.']);
        }

        $updates = [];

        $incomeCycle = (string) ($user->settingsWithDefaults()['income_cycle'] ?? 'monthly');
        if ($incomeCycle === 'biweekly') {
            $effectivePaycheck = array_key_exists('paycheck', $data)
                ? (int) $data['paycheck']
                : (int) ($template->paycheck ?? 0);

            if (! in_array($effectivePaycheck, [1, 2], true)) {
                throw ValidationException::withMessages([
                    'paycheck' => 'Necesito saber a qué quincena corresponde este pago.',
                ]);
            }

            $updates['paycheck'] = $effectivePaycheck;
        } elseif (array_key_exists('paycheck', $data) || $template->paycheck !== null) {
            $updates['paycheck'] = null;
        }

        if (array_key_exists('name', $data)) {
            $updates['name'] = trim((string) $data['name']);
        }
        if (array_key_exists('amount', $data)) {
            $updates['amount'] = Money::normalize($data['amount']);
        }
        if (array_key_exists('day_of_month', $data)) {
            $updates['day_of_month'] = $data['day_of_month'];
        }
        if (array_key_exists('installments', $data)) {
            $updates['installments'] = max(1, min(60, (int) $data['installments']));
        }
        if (array_key_exists('is_active', $data)) {
            $updates['is_active'] = (bool) $data['is_active'];
        }

        $type = $data['type'] ?? $template->type;
        $method = $type === 'debt_payment'
            ? 'account'
            : ($data['payment_method'] ?? $template->payment_method);

        if (array_key_exists('type', $data)) {
            $updates['type'] = $type;
        }
        if ($type === 'debt_payment') {
            $updates['payment_method'] = 'account';
            if (array_key_exists('debt', $data) || ! $template->debt_id) {
                $debt = $this->resolveDebt($user, $data['debt'] ?? null);
                $updates['debt_id'] = $debt->id;
            }
            if (array_key_exists('account', $data) || ! $template->account_id) {
                $account = $this->resolveAccount($user, $data['account'] ?? null);
                $updates['account_id'] = $account->id;
            }
            $updates['card_debt_id'] = null;
        } elseif ($method === 'credit_card') {
            $updates['payment_method'] = 'credit_card';
            if (array_key_exists('card', $data) || ! $template->card_debt_id) {
                $card = $this->resolveCard($user, $data['card'] ?? null);
                $updates['card_debt_id'] = $card->id;
            }
            $updates['account_id'] = null;
            $updates['debt_id'] = null;
        } else {
            $updates['payment_method'] = 'account';
            if (array_key_exists('account', $data) || ! $template->account_id) {
                $account = $this->resolveAccount($user, $data['account'] ?? null);
                $updates['account_id'] = $account->id;
            }
            $updates['card_debt_id'] = null;
            $updates['debt_id'] = null;
        }

        $template->update($updates);

        return "Pago recurrente actualizado: {$template->name}.";
    }

    private function deleteRecurringPayment(User $user, ?string $target): string
    {
        $template = $this->findRecurring($user, $target);
        if ($template === null) {
            throw ValidationException::withMessages(['target' => 'No encontré ese pago recurrente.']);
        }

        $name = $template->name;
        $template->delete();

        return "Pago recurrente eliminado: {$name}.";
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function payRecurring(User $user, ?string $target, array $data): string
    {
        $template = $this->findRecurring($user, $target);
        if ($template === null) {
            throw ValidationException::withMessages(['target' => 'No encontré ese pago recurrente.']);
        }

        $data = $this->validateActionData($data, [
            'month' => ['sometimes', 'nullable', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'amount' => ['sometimes', 'numeric', 'gt:0', 'max:9999999999999'],
            'installments' => ['sometimes', 'integer', 'between:1,60'],
            'account' => ['sometimes', 'nullable', 'string'],
        ]);

        $month = (string) ($data['month'] ?? now()->format('Y-m'));
        $account = $this->resolveAccount($user, $data['account'] ?? null);
        $accountId = $account->id;

        $this->transactions->payRecurring(
            $user,
            $template,
            $month,
            isset($data['amount']) ? Money::normalize($data['amount']) : null,
            isset($data['installments']) ? (int) $data['installments'] : null,
            $accountId,
        );

        return "Pago marcado como pagado: {$template->name} ({$month}).";
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function payInstallment(User $user, ?string $target, array $data): string
    {
        $plans = $user->installmentPlans()
            ->where('status', 'active')
            ->orderBy('id')
            ->get();

        $plan = null;
        $target = trim((string) $target);

        if ($target !== '' && ctype_digit($target)) {
            $plan = $plans->firstWhere('id', (int) $target);
        }

        if ($plan === null && $target !== '') {
            $normalized = $this->normalizeName($target);
            $plan = $plans->first(fn (InstallmentPlan $item): bool => $this->normalizeName($item->description) === $normalized)
                ?? $plans->first(fn (InstallmentPlan $item): bool => str_contains($this->normalizeName($item->description), $normalized));
        }

        if ($plan === null) {
            throw ValidationException::withMessages(['target' => 'No encontré ese plan de cuotas activo.']);
        }

        $data = $this->validateActionData($data, [
            'month' => ['sometimes', 'nullable', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'account' => ['sometimes', 'nullable', 'string'],
        ]);

        $month = (string) ($data['month'] ?? now()->format('Y-m'));
        $account = $this->resolveAccount($user, $data['account'] ?? null);

        $this->transactions->payInstallment($user, $plan->id, $month, $account->id);

        return "Cuota pagada: {$plan->description} ({$month}).";
    }

    /**
     * @param  array<string, mixed>  $rules
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function validateActionData(array $data, array $rules): array
    {
        $validator = Validator::make($data, $rules);

        if ($validator->fails()) {
            throw ValidationException::withMessages($validator->errors()->toArray());
        }

        return $validator->validated();
    }

    /**
     * @return array<string, mixed>
     */
    private function debtRules(bool $partial): array
    {
        $required = $partial ? 'sometimes' : 'required';

        return [
            'name' => [$required, 'string', 'max:255'],
            'creditor_type' => [$required, 'in:bank,neobank,cooperative,family,informal'],
            'is_credit_card' => ['sometimes', 'boolean'],
            'credit_limit' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:9999999999999'],
            'current_balance' => [$required, 'numeric', 'min:0', 'max:9999999999999'],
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
        if (array_key_exists('name', $data)) {
            $data['name'] = trim((string) $data['name']);
        }

        foreach (['current_balance', 'interest_rate_ea', 'min_payment', 'credit_limit'] as $key) {
            if (array_key_exists($key, $data)) {
                $data[$key] = $data[$key] === null ? null : Money::normalize($data[$key]);
            }
        }

        return $data;
    }

    private function accountsSummaryReply(User $user, string $language): string
    {
        $currency = (string) $user->settingsWithDefaults()['currency'];
        $accounts = $user->financialAccounts()
            ->where('is_active', true)
            ->orderBy('id')
            ->get();

        if ($accounts->isEmpty()) {
            return match ($language) {
                'en' => 'You do not have any registered accounts yet. Use "Register accounts" to add your first one.',
                'pt' => 'Você ainda não tem contas registradas. Use "Registrar contas" para adicionar a primeira.',
                default => 'Aún no tienes cuentas registradas. Usa "Registrar cuentas" para agregar la primera.',
            };
        }

        $items = $accounts
            ->map(fn (FinancialAccount $account): string => "{$account->name}: {$this->formatAmount($account->balance, $language, $currency)}")
            ->implode('; ');
        $total = $this->formatAmount(Money::sum($accounts->pluck('balance')), $language, $currency);

        return match ($language) {
            'en' => "Your registered accounts are: {$items}. Total liquidity: {$total}.",
            'pt' => "Suas contas registradas são: {$items}. Liquidez total: {$total}.",
            default => "Tus cuentas registradas son: {$items}. Liquidez total: {$total}.",
        };
    }

    private function cardsSummaryReply(User $user, string $language): string
    {
        $currency = (string) $user->settingsWithDefaults()['currency'];
        $cards = $user->debts()
            ->where('status', 'active')
            ->where('is_credit_card', true)
            ->orderBy('priority_order')
            ->orderBy('id')
            ->get();

        if ($cards->isEmpty()) {
            return match ($language) {
                'en' => 'You do not have any registered credit cards yet.',
                'pt' => 'Você ainda não tem cartões de crédito registrados.',
                default => 'Aún no tienes tarjetas de crédito registradas.',
            };
        }

        $items = $cards
            ->map(function (Debt $card) use ($language, $currency): string {
                $parts = ["{$card->name}: saldo {$this->formatAmount($card->current_balance, $language, $currency)}"];
                if ($card->credit_limit !== null) {
                    $parts[] = "cupo {$this->formatAmount($card->credit_limit, $language, $currency)}";
                }

                return implode(', ', $parts);
            })
            ->implode('; ');

        return match ($language) {
            'en' => "Your registered credit cards are: {$items}.",
            'pt' => "Seus cartões de crédito registrados são: {$items}.",
            default => "Tus tarjetas de crédito registradas son: {$items}.",
        };
    }

    private function debtsSummaryReply(User $user, string $language): string
    {
        $currency = (string) $user->settingsWithDefaults()['currency'];
        $debts = $user->debts()
            ->where('status', '!=', 'closed')
            ->orderBy('priority_order')
            ->orderBy('id')
            ->get();

        if ($debts->isEmpty()) {
            return match ($language) {
                'en' => 'You do not have any registered debts.',
                'pt' => 'Você não tem dívidas registradas.',
                default => 'No tienes deudas registradas.',
            };
        }

        $items = $debts
            ->map(function (Debt $debt) use ($language, $currency): string {
                $parts = [
                    "{$debt->name}: saldo {$this->formatAmount($debt->current_balance, $language, $currency)}",
                    "mínimo {$this->formatAmount($debt->min_payment, $language, $currency)}",
                ];
                if ($debt->credit_limit !== null) {
                    $parts[] = "cupo {$this->formatAmount($debt->credit_limit, $language, $currency)}";
                }

                return implode(' · ', $parts);
            })
            ->implode('; ');
        $totalDebt = $this->formatAmount(Money::sum($debts->pluck('current_balance')), $language, $currency);
        $totalMinimum = $this->formatAmount(Money::sum($debts->pluck('min_payment')), $language, $currency);

        return match ($language) {
            'en' => "Your registered debts are: {$items}. Total debt: {$totalDebt}. Total minimum payments: {$totalMinimum}.",
            'pt' => "Suas dívidas registradas são: {$items}. Dívida total: {$totalDebt}. Total de pagamentos mínimos: {$totalMinimum}.",
            default => "Tus deudas registradas son: {$items}. Deuda total: {$totalDebt}. Total de pagos mínimos: {$totalMinimum}.",
        };
    }

    private function accountPromptReply(User $user, string $language): string
    {
        $currency = (string) $user->settingsWithDefaults()['currency'];
        $accounts = $user->financialAccounts()
            ->where('is_active', true)
            ->orderBy('id')
            ->get();

        if ($accounts->isEmpty()) {
            return match ($language) {
                'en' => 'No accounts are registered yet. Use "Register accounts" to add one before registering movements.',
                'pt' => 'Ainda não há contas registradas. Use "Registrar contas" para adicionar uma antes de registrar movimentos.',
                default => 'Aún no tienes cuentas registradas. Usa "Registrar cuentas" para agregar una antes de registrar movimientos.',
            };
        }

        $items = $accounts
            ->map(fn (FinancialAccount $account): string => "{$account->name} ({$this->formatAmount($account->balance, $language, $currency)})")
            ->implode(', ');

        return match ($language) {
            'en' => "Which account should I debit? These are your registered accounts: {$items}.",
            'pt' => "De qual conta devo debitar? Estas são suas contas registradas: {$items}.",
            default => "¿De qué cuenta debita? Estas son tus cuentas registradas: {$items}.",
        };
    }

    private function cardPromptReply(User $user, string $language): string
    {
        $currency = (string) $user->settingsWithDefaults()['currency'];
        $cards = $user->debts()
            ->where('status', 'active')
            ->where('is_credit_card', true)
            ->orderBy('priority_order')
            ->orderBy('id')
            ->get();

        if ($cards->isEmpty()) {
            return match ($language) {
                'en' => 'No credit cards are registered yet. Add your card in Finance before paying with credit.',
                'pt' => 'Ainda não há cartões de crédito registrados. Adicione seu cartão em Finanças antes de pagar com crédito.',
                default => 'Aún no tienes tarjetas de crédito registradas. Agrega tu tarjeta en Finanzas antes de pagar con crédito.',
            };
        }

        $items = $cards
            ->map(function (Debt $card) use ($language, $currency): string {
                $parts = ["{$card->name} · saldo {$this->formatAmount($card->current_balance, $language, $currency)}"];
                if ($card->credit_limit !== null) {
                    $parts[] = "cupo {$this->formatAmount($card->credit_limit, $language, $currency)}";
                }

                return implode(' · ', $parts);
            })
            ->implode('; ');

        return match ($language) {
            'en' => "Which credit card should I use? These are your registered cards: {$items}.",
            'pt' => "Qual cartão de crédito devo usar? Estes são seus cartões registrados: {$items}.",
            default => "¿Con qué tarjeta de crédito se paga? Estas son tus tarjetas registradas: {$items}.",
        };
    }

    private function formatAmount(string $amount, string $language, string $currency): string
    {
        $normalized = Money::normalize($amount);
        [$integer, $decimals] = explode('.', $normalized);
        $thousands = $language === 'en' ? ',' : '.';
        $decimal = $language === 'en' ? '.' : ',';
        $integer = (string) preg_replace('/\B(?=(\d{3})+(?!\d))/', $thousands, $integer);

        return "{$currency} {$integer}{$decimal}{$decimals}";
    }

    private function resolveAccount(User $user, ?string $target, bool $allowDefault = false): FinancialAccount
    {
        $accounts = $user->financialAccounts()->orderBy('id')->get();
        $account = $this->matchRecord($accounts, $target);

        if ($account === null && ($target === null || trim($target) === '') && $allowDefault) {
            $account = $accounts->first(fn (FinancialAccount $item): bool => (bool) $item->is_active) ?? $accounts->first();
        }

        if (! $account instanceof FinancialAccount) {
            throw ValidationException::withMessages([
                'account' => $target ? "No encontré la cuenta \"{$target}\"." : 'Necesito saber de qué cuenta debita el movimiento.',
            ]);
        }

        return $account;
    }

    private function resolveCard(User $user, ?string $target, bool $allowDefault = false): Debt
    {
        $cards = $user->debts()
            ->where('status', 'active')
            ->where('is_credit_card', true)
            ->orderBy('id')
            ->get();

        $card = $this->matchRecord($cards, $target);

        if ($card === null && ($target === null || trim($target) === '') && $allowDefault) {
            $card = $cards->count() === 1 ? $cards->first() : null;
        }

        if (! $card instanceof Debt) {
            throw ValidationException::withMessages([
                'card' => $target ? "No encontré la tarjeta \"{$target}\"." : 'Necesito saber con qué tarjeta de crédito se paga el movimiento.',
            ]);
        }

        return $card;
    }

    private function resolveDebt(User $user, ?string $target, bool $allowDefault = false): Debt
    {
        $debts = $user->debts()->orderBy('priority_order')->orderBy('id')->get();
        $debt = $this->matchRecord($debts, $target);

        if ($debt === null && ($target === null || trim($target) === '') && $allowDefault) {
            $active = $debts->where('status', 'active')->values();
            $debt = $active->count() === 1 ? $active->first() : null;
        }

        if (! $debt instanceof Debt) {
            throw ValidationException::withMessages([
                'debt' => $target ? "No encontré la deuda \"{$target}\"." : 'Necesito saber a qué deuda corresponde el pago.',
            ]);
        }

        return $debt;
    }

    private function findDebt(User $user, ?string $target): ?Debt
    {
        return $this->matchRecord($user->debts()->orderBy('priority_order')->orderBy('id')->get(), $target);
    }

    private function findBudget(User $user, ?string $target): ?BudgetCategory
    {
        return $this->matchRecord($user->budgetCategories()->orderBy('id')->get(), $target);
    }

    private function findRecurring(User $user, ?string $target): ?RecurringPayment
    {
        return $this->matchRecord($user->recurringPayments()->orderBy('id')->get(), $target);
    }

    /**
     * @template TModel of Model
     *
     * @param  Collection<int, TModel>  $items
     * @return TModel|null
     */
    private function matchRecord(Collection $items, ?string $target): ?Model
    {
        $target = trim((string) $target);
        if ($target === '') {
            return null;
        }

        if (ctype_digit($target)) {
            $byId = $items->firstWhere('id', (int) $target);
            if ($byId !== null) {
                return $byId;
            }
        }

        $targetKey = $this->normalizeName($target);
        if ($targetKey === '') {
            return null;
        }

        $exact = $items->first(fn (Model $item): bool => $this->normalizeName((string) $item->getAttribute('name')) === $targetKey);
        if ($exact !== null) {
            return $exact;
        }

        $partial = $items->filter(function (Model $item) use ($targetKey): bool {
            $name = $this->normalizeName((string) $item->getAttribute('name'));

            return $name !== '' && (str_contains($name, $targetKey) || str_contains($targetKey, $name));
        });

        return $partial->count() === 1 ? $partial->first() : null;
    }

    private function normalizeName(string $value): string
    {
        return trim((string) preg_replace('/\s+/', ' ', mb_strtolower(Str::ascii($value), 'UTF-8')));
    }
}
