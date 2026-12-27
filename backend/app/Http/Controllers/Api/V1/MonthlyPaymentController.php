<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\InstallmentPlan;
use App\Models\RecurringPayment;
use App\Models\Transaction;
use App\Services\FinanceTransactionService;
use App\Support\CacheKeys;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class MonthlyPaymentController extends Controller
{
    public function __construct(
        private readonly FinanceTransactionService $transactions,
    ) {}

    public function paymentMethods(Request $request): JsonResponse
    {
        $user = $request->user();

        $accounts = $user->financialAccounts()
            ->where('is_active', true)
            ->orderBy('id')
            ->get()
            ->map(fn ($account): array => [
                'id' => $account->id,
                'name' => $account->name,
                'type' => $account->type,
                'balance' => Money::normalize($account->balance),
            ])
            ->all();

        $cards = $user->debts()
            ->where('status', 'active')
            ->where('is_credit_card', true)
            ->orderBy('id')
            ->get()
            ->map(function ($card): array {
                $limit = $card->credit_limit === null ? null : Money::normalize($card->credit_limit);
                $balance = Money::normalize($card->current_balance);
                $available = null;

                if ($limit !== null && bccomp($limit, '0', 2) > 0) {
                    $available = Money::atLeastZero(Money::subtract($limit, $balance));
                }

                return [
                    'id' => $card->id,
                    'name' => $card->name,
                    'balance' => $balance,
                    'credit_limit' => $limit,
                    'available_credit' => $available,
                    'interest_rate_ea' => Money::normalize($card->interest_rate_ea),
                    'min_payment' => Money::normalize($card->min_payment),
                ];
            })
            ->all();

        return response()->json([
            'data' => [
                'accounts' => $accounts,
                'cards' => $cards,
            ],
        ]);
    }

    public function storeRecurringPayment(Request $request): JsonResponse
    {
        $user = $request->user();

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'type' => ['sometimes', 'in:expense,debt_payment'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:9999999999999'],
            'category_id' => ['sometimes', 'nullable', 'integer'],
            'day_of_month' => ['sometimes', 'nullable', 'integer', 'between:1,31'],
            'paycheck' => ['sometimes', 'nullable', 'integer', 'in:1,2'],
            'payment_method' => ['sometimes', 'in:account,credit_card'],
            'account_id' => ['sometimes', 'nullable', 'integer'],
            'card_id' => ['sometimes', 'nullable', 'integer'],
            'debt_id' => ['sometimes', 'nullable', 'integer'],
            'installments' => ['sometimes', 'integer', 'between:1,60'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $type = ($data['type'] ?? 'expense') === 'debt_payment' ? 'debt_payment' : 'expense';
        $method = $type === 'debt_payment'
            ? 'account'
            : ((($data['payment_method'] ?? 'account') === 'credit_card') ? 'credit_card' : 'account');

        $incomeCycle = (string) ($user->settingsWithDefaults()['income_cycle'] ?? 'monthly');
        $paycheck = null;

        if ($incomeCycle === 'biweekly') {
            if (! in_array((int) ($data['paycheck'] ?? 0), [1, 2], true)) {
                throw ValidationException::withMessages([
                    'paycheck' => 'Select the paycheck for this payment.',
                ]);
            }

            $paycheck = (int) $data['paycheck'];
        }

        $accountId = null;
        $cardDebtId = null;
        $debtId = null;

        if ($type === 'debt_payment') {
            $debt = $user->debts()->find($data['debt_id'] ?? null);

            if ($debt === null) {
                throw ValidationException::withMessages(['debt_id' => 'Select a valid debt.']);
            }

            $account = $user->financialAccounts()->find($data['account_id'] ?? null);

            if ($account === null) {
                throw ValidationException::withMessages(['account_id' => 'Select an account to pay this debt.']);
            }

            $debtId = $debt->id;
            $accountId = $account->id;
        } elseif ($method === 'credit_card') {
            $card = $user->debts()->where('is_credit_card', true)->find($data['card_id'] ?? null);

            if ($card === null) {
                throw ValidationException::withMessages(['card_id' => 'Select a valid credit card.']);
            }

            $cardDebtId = $card->id;
        } else {
            $account = $user->financialAccounts()->find($data['account_id'] ?? null);

            if ($account === null) {
                throw ValidationException::withMessages(['account_id' => 'Select a valid account.']);
            }

            $accountId = $account->id;
        }

        $template = $user->recurringPayments()->create([
            'name' => $data['name'],
            'type' => $type,
            'amount' => Money::normalize($data['amount']),
            'category_id' => $data['category_id'] ?? null,
            'day_of_month' => $data['day_of_month'] ?? null,
            'paycheck' => $paycheck,
            'payment_method' => $method,
            'account_id' => $accountId,
            'card_debt_id' => $cardDebtId,
            'debt_id' => $debtId,
            'installments' => max(1, min(60, (int) ($data['installments'] ?? 1))),
            'is_active' => $data['is_active'] ?? true,
        ]);

        CacheKeys::forgetFinance($user->id);

        $template->load(['account:id,name', 'cardDebt:id,name', 'debt:id,name']);

        return response()->json(['data' => $this->recurringPayload($template)], 201);
    }

    public function destroyRecurringPayment(Request $request, int $templateId): JsonResponse|Response
    {
        $user = $request->user();
        $template = $user->recurringPayments()->findOrFail($templateId);

        $template->delete();

        CacheKeys::forgetFinance($user->id);

        return response()->noContent();
    }

    public function updateRecurringPayment(Request $request, int $templateId): JsonResponse
    {
        $user = $request->user();
        $template = $user->recurringPayments()->findOrFail($templateId);

        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'amount' => ['sometimes', 'numeric', 'gt:0', 'max:9999999999999'],
            'day_of_month' => ['sometimes', 'nullable', 'integer', 'between:1,31'],
            'paycheck' => ['sometimes', 'nullable', 'integer', 'in:1,2'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        if ($data === []) {
            throw ValidationException::withMessages([
                'data' => 'Indicate which value of the recurring payment you want to update.',
            ]);
        }

        $updates = [];

        if (array_key_exists('name', $data)) {
            $updates['name'] = trim((string) $data['name']);
        }
        if (array_key_exists('amount', $data)) {
            $updates['amount'] = Money::normalize($data['amount']);
        }
        if (array_key_exists('day_of_month', $data)) {
            $updates['day_of_month'] = $data['day_of_month'];
        }
        if (array_key_exists('is_active', $data)) {
            $updates['is_active'] = (bool) $data['is_active'];
        }

        $incomeCycle = (string) ($user->settingsWithDefaults()['income_cycle'] ?? 'monthly');

        if ($incomeCycle === 'biweekly') {
            $effectivePaycheck = array_key_exists('paycheck', $data)
                ? (int) ($data['paycheck'] ?? 0)
                : (int) ($template->paycheck ?? 0);

            if (! in_array($effectivePaycheck, [1, 2], true)) {
                throw ValidationException::withMessages([
                    'paycheck' => 'Select the paycheck for this payment.',
                ]);
            }

            $updates['paycheck'] = $effectivePaycheck;
        } else {
            $updates['paycheck'] = null;
        }

        $template->update($updates);

        CacheKeys::forgetFinance($user->id);

        $template->load(['account:id,name', 'cardDebt:id,name', 'debt:id,name']);

        return response()->json(['data' => $this->recurringPayload($template)]);
    }

    public function check(Request $request): JsonResponse
    {
        $user = $request->user();

        $data = $request->validate([
            'month' => ['sometimes', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
        ]);

        $month = (string) ($data['month'] ?? now()->format('Y-m'));

        $templates = $user->recurringPayments()
            ->where('is_active', true)
            ->with(['account:id,name', 'cardDebt:id,name', 'debt:id,name', 'category:id,name'])
            ->orderBy('id')
            ->get();

        $logs = $user->recurringPaymentLogs()
            ->where('period', $month)
            ->get()
            ->keyBy('recurring_payment_id');

        $plans = $user->installmentPlans()
            ->where('status', 'active')
            ->where('started_month', '<=', $month)
            ->with('debt:id,name')
            ->orderBy('id')
            ->get();

        $settings = $user->settingsWithDefaults();

        return response()->json([
            'data' => [
                'month' => $month,
                'income_cycle' => $settings['income_cycle'] ?? 'monthly',
                'paydays' => array_values(array_map(
                    'intval',
                    is_array($settings['paydays'] ?? null) ? $settings['paydays'] : [],
                )),
                'templates' => $templates->map(function (RecurringPayment $template) use ($logs): array {
                    $log = $logs->get($template->id);

                    return $this->recurringPayload($template) + [
                        'is_paid' => $log !== null,
                        'paid_at' => $log?->paid_at?->toIso8601String(),
                        'paid_transaction_id' => $log?->transaction_id,
                        'paid_amount' => $log === null ? null : Money::normalize($log->amount),
                    ];
                })->all(),
                'installment_plans' => $plans->map(function (InstallmentPlan $plan) use ($month): array {
                    return [
                        'id' => $plan->id,
                        'description' => $plan->description,
                        'debt_id' => $plan->debt_id,
                        'card_name' => $plan->debt?->name,
                        'total_amount' => Money::normalize($plan->total_amount),
                        'installments_count' => (int) $plan->installments_count,
                        'installment_amount' => Money::normalize($plan->installment_amount),
                        'next_amount' => Money::normalize($plan->nextInstallmentAmount()),
                        'remaining_installments' => (int) $plan->remaining_installments,
                        'remaining_amount' => Money::normalize($plan->remaining_amount),
                        'paid_count' => (int) $plan->installments_count - (int) $plan->remaining_installments,
                        'started_month' => $plan->started_month,
                        'paid_this_month' => $plan->last_paid_month === $month,
                    ];
                })->all(),
            ],
        ]);
    }

    public function payRecurring(Request $request, int $templateId): JsonResponse
    {
        $user = $request->user();

        $data = $request->validate([
            'month' => ['required', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'amount' => ['sometimes', 'numeric', 'gt:0', 'max:9999999999999'],
            'installments' => ['sometimes', 'integer', 'between:1,60'],
            'account_id' => ['sometimes', 'nullable', 'integer'],
        ]);

        $template = $user->recurringPayments()->findOrFail($templateId);

        $result = $this->transactions->payRecurring(
            $user,
            $template,
            (string) $data['month'],
            isset($data['amount']) ? Money::normalize($data['amount']) : null,
            isset($data['installments']) ? (int) $data['installments'] : null,
            isset($data['account_id']) ? (int) $data['account_id'] : null,
        );

        CacheKeys::forgetFinance($user->id);

        return response()->json([
            'data' => [
                'transaction' => $this->transactionPayload($result['transaction']),
                'installment_plan' => $result['plan'] === null ? null : $this->planPayload($result['plan']),
                'account' => $result['account'] === null ? null : [
                    'id' => $result['account']->id,
                    'balance' => Money::normalize($result['account']->balance),
                ],
                'debt' => $result['debt'] === null ? null : [
                    'id' => $result['debt']->id,
                    'current_balance' => Money::normalize($result['debt']->current_balance),
                    'status' => $result['debt']->status,
                ],
                'close_protocol_task' => $result['task']?->only(['id', 'title', 'task_date', 'status']),
            ],
        ], 201);
    }

    public function payInstallment(Request $request, int $planId): JsonResponse
    {
        $user = $request->user();

        $data = $request->validate([
            'month' => ['required', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'account_id' => ['required', 'integer'],
        ]);

        $result = $this->transactions->payInstallment(
            $user,
            $planId,
            (string) $data['month'],
            (int) $data['account_id'],
        );

        CacheKeys::forgetFinance($user->id);

        return response()->json([
            'data' => [
                'transaction' => $this->transactionPayload($result['transaction']),
                'installment_plan' => $this->planPayload($result['plan']),
                'account' => $result['account'] === null ? null : [
                    'id' => $result['account']->id,
                    'balance' => Money::normalize($result['account']->balance),
                ],
                'debt' => $result['debt'] === null ? null : [
                    'id' => $result['debt']->id,
                    'current_balance' => Money::normalize($result['debt']->current_balance),
                    'status' => $result['debt']->status,
                ],
                'close_protocol_task' => $result['task']?->only(['id', 'title', 'task_date', 'status']),
            ],
        ], 201);
    }

    /**
     * @return array<string, mixed>
     */
    private function recurringPayload(RecurringPayment $template): array
    {
        return [
            'id' => $template->id,
            'name' => $template->name,
            'type' => $template->type,
            'amount' => Money::normalize($template->amount),
            'category_id' => $template->category_id,
            'category_name' => $template->category?->name,
            'day_of_month' => $template->day_of_month === null ? null : (int) $template->day_of_month,
            'paycheck' => $template->paycheck === null ? null : (int) $template->paycheck,
            'payment_method' => $template->payment_method,
            'account_id' => $template->account_id,
            'account_name' => $template->account?->name,
            'card_id' => $template->card_debt_id,
            'card_name' => $template->cardDebt?->name,
            'debt_id' => $template->debt_id,
            'debt_name' => $template->debt?->name,
            'installments' => (int) $template->installments,
            'is_active' => (bool) $template->is_active,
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

    /**
     * @return array<string, mixed>
     */
    private function planPayload(InstallmentPlan $plan): array
    {
        return [
            'id' => $plan->id,
            'description' => $plan->description,
            'debt_id' => $plan->debt_id,
            'total_amount' => Money::normalize($plan->total_amount),
            'installments_count' => (int) $plan->installments_count,
            'installment_amount' => Money::normalize($plan->installment_amount),
            'remaining_amount' => Money::normalize($plan->remaining_amount),
            'remaining_installments' => (int) $plan->remaining_installments,
            'started_month' => $plan->started_month,
            'last_paid_month' => $plan->last_paid_month,
            'status' => $plan->status,
        ];
    }
}
