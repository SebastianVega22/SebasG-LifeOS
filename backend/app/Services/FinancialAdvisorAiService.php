<?php

namespace App\Services;

use App\Enums\DebtStrategy;
use App\Exceptions\AiNotConfiguredException;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Facades\Http;

/**
 * Adapter for NVIDIA Build (OpenAI-compatible chat completions).
 *
 * The model only extracts and explains; every number is normalized locally so
 * a malformed answer can never write nonsense into the database.
 */
final class FinancialAdvisorAiService
{
    /**
     * @return array<string, mixed>
     *
     * @throws AiNotConfiguredException
     */
    public function analyze(User $user, string $story): array
    {
        $apiKey = (string) config('services.nvidia.key');

        if ($apiKey === '') {
            throw new AiNotConfiguredException;
        }

        $baseUrl = rtrim((string) config('services.nvidia.base_url'), '/');

        $response = Http::withToken($apiKey)
            ->acceptJson()
            ->timeout((int) config('services.nvidia.timeout', 60))
            ->post("{$baseUrl}/chat/completions", [
                'model' => (string) config('services.nvidia.model'),
                'temperature' => 0.2,
                'response_format' => ['type' => 'json_object'],
                'messages' => [
                    ['role' => 'system', 'content' => $this->systemPrompt($user)],
                    ['role' => 'user', 'content' => $story],
                ],
            ]);

        $response->throw();

        $content = (string) data_get($response->json(), 'choices.0.message.content', '');
        $payload = json_decode($content, true);

        if (! is_array($payload)) {
            throw new \RuntimeException('The AI provider returned an invalid JSON payload.');
        }

        return $this->normalize($payload, $user);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function normalize(array $payload, User $user): array
    {
        $profile = is_array($payload['profile'] ?? null) ? $payload['profile'] : [];

        $debts = collect($profile['debts'] ?? [])
            ->filter(fn (mixed $debt): bool => is_array($debt))
            ->values()
            ->map(fn (array $debt): array => [
                'name' => (string) ($debt['name'] ?? 'Debt'),
                'creditor_type' => in_array($debt['creditor_type'] ?? '', ['bank', 'neobank', 'cooperative', 'family', 'informal'], true)
                    ? $debt['creditor_type']
                    : 'bank',
                'current_balance' => Money::normalize($debt['current_balance'] ?? 0),
                'interest_rate_ea' => Money::normalize($debt['interest_rate_ea'] ?? 0),
                'min_payment' => Money::normalize($debt['min_payment'] ?? 0),
                'emotional_stress_level' => max(1, min(5, (int) ($debt['emotional_stress_level'] ?? 1))),
                'keep_after_payoff' => (bool) ($debt['keep_after_payoff'] ?? true),
                'is_flexible' => (bool) ($debt['is_flexible'] ?? false),
            ])
            ->all();

        $expenses = collect($profile['fixed_expenses'] ?? [])
            ->filter(fn (mixed $expense): bool => is_array($expense))
            ->values()
            ->map(fn (array $expense): array => [
                'name' => (string) ($expense['name'] ?? 'Fixed expense'),
                'monthly_limit' => Money::normalize($expense['monthly_limit'] ?? 0),
                'type' => 'fixed_expense',
            ])
            ->all();

        $accounts = collect($profile['accounts'] ?? [])
            ->filter(fn (mixed $account): bool => is_array($account))
            ->values()
            ->map(fn (array $account): array => [
                'name' => (string) ($account['name'] ?? 'Account'),
                'type' => in_array($account['type'] ?? '', ['checking', 'savings', 'cash'], true)
                    ? $account['type']
                    : 'checking',
                'balance' => Money::normalize($account['balance'] ?? 0),
            ])
            ->all();

        $normalized = [
            'monthly_income' => Money::normalize($profile['monthly_income'] ?? 0),
            'extraordinary_income' => Money::normalize($profile['extraordinary_income'] ?? 0),
            'fixed_expenses' => $expenses,
            'accounts' => $accounts,
            'debts' => $debts,
        ];

        $metrics = $this->metrics($normalized, $user);

        $strategy = DebtStrategy::tryFrom((string) ($payload['recommended_method'] ?? ''))
            ?? $this->recommend($normalized, $metrics);

        return [
            'summary_message' => trim((string) ($payload['summary_message'] ?? '')),
            'recommended_method' => $strategy->value,
            'method_reason' => trim((string) ($payload['method_reason'] ?? '')),
            'first_action' => trim((string) ($payload['first_action'] ?? '')),
            'profile' => $normalized,
            'metrics' => $metrics,
        ];
    }

    /**
     * @param  array<string, mixed>  $profile
     * @return array<string, string>
     */
    private function metrics(array $profile, User $user): array
    {
        $fixedExpenses = Money::sum(array_column($profile['fixed_expenses'], 'monthly_limit'));
        $minimumPayments = Money::sum(array_column($profile['debts'], 'min_payment'));
        $totalDebt = Money::sum(array_column($profile['debts'], 'current_balance'));

        $freeCashFlow = Money::subtract(
            Money::subtract(Money::normalize($profile['monthly_income']), $fixedExpenses),
            $minimumPayments,
        );

        $pocketBudget = Money::normalize($user->settingsWithDefaults()['pocket_budget']);

        return [
            'fixed_expenses' => $fixedExpenses,
            'minimum_payments' => $minimumPayments,
            'total_debt' => $totalDebt,
            'free_cash_flow' => $freeCashFlow,
            'pocket_budget' => $pocketBudget,
            'attack_power' => Money::atLeastZero(Money::subtract($freeCashFlow, $pocketBudget)),
        ];
    }

    /**
     * Deterministic fallback when the model omits a valid strategy.
     *
     * @param  array<string, mixed>  $profile
     * @param  array<string, string>  $metrics
     */
    private function recommend(array $profile, array $metrics): DebtStrategy
    {
        $debts = collect($profile['debts']);

        if ($debts->contains(fn (array $debt): bool => $debt['creditor_type'] === 'informal' || $debt['emotional_stress_level'] >= 4)) {
            return DebtStrategy::Tsunami;
        }

        $expensive = $debts->filter(fn (array $debt): bool => bccomp($debt['interest_rate_ea'], '22', 2) > 0);

        if ($expensive->count() >= 2) {
            return DebtStrategy::Consolidation;
        }

        if (bccomp($metrics['free_cash_flow'], '0', 2) < 0) {
            return DebtStrategy::CashFlowIndex;
        }

        $rates = $debts->pluck('interest_rate_ea')->map(fn (string $rate): float => (float) $rate);

        if ($rates->count() > 1 && ($rates->max() - $rates->min()) >= 8) {
            return DebtStrategy::Avalanche;
        }

        return DebtStrategy::Snowball;
    }

    private function systemPrompt(User $user): string
    {
        $currency = $user->settingsWithDefaults()['currency'];

        return <<<PROMPT
Eres el asesor financiero de LifeOS. Analiza la historia del usuario y devuelve SOLO un objeto JSON válido, sin texto adicional ni bloques de código, con esta forma exacta:
{
  "summary_message": "resumen ejecutivo en español, máximo 120 palabras",
  "recommended_method": "snowball|avalanche|tsunami|cash_flow_index|consolidation",
  "method_reason": "por qué ese método encaja con su contexto, máximo 80 palabras",
  "first_action": "primera acción concreta para esta semana",
  "profile": {
    "monthly_income": 0,
    "extraordinary_income": 0,
    "fixed_expenses": [{"name": "", "monthly_limit": 0}],
    "accounts": [{"name": "", "type": "checking|savings|cash", "balance": 0}],
    "debts": [{"name": "", "creditor_type": "bank|neobank|cooperative|family|informal", "current_balance": 0, "interest_rate_ea": 0, "min_payment": 0, "emotional_stress_level": 1, "keep_after_payoff": true, "is_flexible": false}]
  }
}
Reglas: moneda {$currency}; montos como números con dos decimales; no inventes cifras que no aparezcan en la historia, usa 0 cuando falten; emotional_stress_level entre 1 y 5; define keep_after_payoff en true salvo que el usuario diga que quiere cancelar el producto; responde en español neutro.
PROMPT;
    }
}
