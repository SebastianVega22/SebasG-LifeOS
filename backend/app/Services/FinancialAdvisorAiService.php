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
        $payload = $this->complete([
            ['role' => 'system', 'content' => $this->systemPrompt($user)],
            ['role' => 'user', 'content' => $story],
        ]);

        return $this->normalize($payload, $user);
    }

    /**
     * Runs one turn of the conversational onboarding interview.
     *
     * @param  array<int, array<string, mixed>>  $messages
     * @return array<string, mixed>
     *
     * @throws AiNotConfiguredException
     */
    public function chat(User $user, array $messages): array
    {
        $history = collect($messages)
            ->filter(fn (mixed $message): bool => is_array($message)
                && in_array($message['role'] ?? '', ['user', 'assistant'], true)
                && trim((string) ($message['content'] ?? '')) !== '')
            ->map(fn (array $message): array => [
                'role' => $message['role'],
                'content' => trim((string) $message['content']),
            ])
            ->values()
            ->all();

        if ($history === []) {
            return $this->initialChat($user);
        }

        $payload = $this->complete(array_merge(
            [['role' => 'system', 'content' => $this->chatSystemPrompt($user)]],
            $history,
        ));

        $rawProfile = is_array($payload['profile'] ?? null) ? $payload['profile'] : [];
        $profile = $this->normalizeProfile($rawProfile);
        $flags = [
            'no_fixed_expenses' => (bool) ($rawProfile['no_fixed_expenses'] ?? false),
            'no_debts' => (bool) ($rawProfile['no_debts'] ?? false),
            'no_accounts' => (bool) ($rawProfile['no_accounts'] ?? false),
        ];

        if ($flags['no_accounts'] && $profile['accounts'] === []) {
            $profile['accounts'][] = ['name' => 'Efectivo', 'type' => 'cash', 'balance' => '0.00'];
        }

        $missing = $this->missingFields($profile, $flags, $history);
        $metrics = $this->metrics($profile, $user);
        $reply = trim((string) ($payload['reply'] ?? ''));
        $claimedReady = ($payload['status'] ?? '') === 'ready';

        if ($claimedReady && $missing === []) {
            $strategy = DebtStrategy::tryFrom((string) ($payload['recommended_method'] ?? ''))
                ?? $this->recommend($profile, $metrics);

            return [
                'reply' => $reply !== ''
                    ? $reply
                    : 'Ya tengo tu perfil completo. Revisa y ajusta los datos antes de cargarlos en LifeOS.',
                'status' => 'ready',
                'profile' => $profile,
                'missing' => [],
                'metrics' => $metrics,
                'summary_message' => trim((string) ($payload['summary_message'] ?? '')) !== ''
                    ? trim((string) $payload['summary_message'])
                    : 'Este es tu punto de partida financiero.',
                'recommended_method' => $strategy->value,
                'method_reason' => trim((string) ($payload['method_reason'] ?? '')) !== ''
                    ? trim((string) $payload['method_reason'])
                    : $this->fallbackMethodReason($strategy),
                'first_action' => trim((string) ($payload['first_action'] ?? '')) !== ''
                    ? trim((string) $payload['first_action'])
                    : 'Registra tus gastos del mes en Finanzas y revisa el simulador de tus deudas.',
            ];
        }

        if ($reply === '' || $claimedReady) {
            $reply = $this->questionFor($missing, $profile);
        }

        return [
            'reply' => $reply,
            'status' => 'collecting',
            'profile' => $profile,
            'missing' => $missing,
            'metrics' => $metrics,
            'summary_message' => null,
            'recommended_method' => null,
            'method_reason' => null,
            'first_action' => null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function initialChat(User $user): array
    {
        $firstName = explode(' ', trim($user->name))[0] ?: 'hola';
        $profile = $this->normalizeProfile([]);

        return [
            'reply' => "Hola, {$firstName}. Soy tu asesor financiero de LifeOS. Vamos a construir tu perfil en unos minutos, con calma y con números exactos: primero tus ingresos, luego tus gastos y finalmente tus deudas. Para empezar, ¿a qué te dedicas y cuánto recibes al mes neto? Si te pagan por quincena o semana, dime cuánto es cada pago y cada cuánto.",
            'status' => 'collecting',
            'profile' => $profile,
            'missing' => ['occupation', 'monthly_income', 'fixed_expenses', 'debts', 'accounts'],
            'metrics' => $this->metrics($profile, $user),
            'summary_message' => null,
            'recommended_method' => null,
            'method_reason' => null,
            'first_action' => null,
        ];
    }

    /**
     * @param  array<int, array<string, string>>  $messages
     * @return array<string, mixed>
     *
     * @throws AiNotConfiguredException
     */
    private function complete(array $messages): array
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
                'max_tokens' => 2200,
                'response_format' => ['type' => 'json_object'],
                'messages' => $messages,
            ]);

        $response->throw();

        $content = trim((string) data_get($response->json(), 'choices.0.message.content', ''));

        if (str_starts_with($content, '```')) {
            $content = (string) preg_replace('/^```[a-zA-Z]*\s*/', '', $content);
            $content = (string) preg_replace('/\s*```$/', '', $content);
        }

        $payload = json_decode($content, true);

        if (! is_array($payload)) {
            $start = strpos($content, '{');
            $end = strrpos($content, '}');

            if ($start !== false && $end !== false && $end > $start) {
                $payload = json_decode(substr($content, $start, $end - $start + 1), true);
            }
        }

        if (! is_array($payload)) {
            throw new \RuntimeException('The AI provider returned an invalid JSON payload.');
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function normalize(array $payload, User $user): array
    {
        $rawProfile = is_array($payload['profile'] ?? null) ? $payload['profile'] : [];
        $normalized = $this->normalizeProfile($rawProfile);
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
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    private function normalizeProfile(array $raw): array
    {
        $debts = collect($raw['debts'] ?? [])
            ->filter(fn (mixed $debt): bool => is_array($debt) && trim((string) ($debt['name'] ?? '')) !== '')
            ->map(fn (array $debt): array => [
                'name' => trim((string) $debt['name']),
                'creditor_type' => in_array($debt['creditor_type'] ?? '', ['bank', 'neobank', 'cooperative', 'family', 'informal'], true)
                    ? $debt['creditor_type']
                    : 'bank',
                'current_balance' => Money::normalize($debt['current_balance'] ?? 0),
                'interest_rate_ea' => $this->rate($debt['interest_rate_ea'] ?? 0),
                'min_payment' => Money::normalize($debt['min_payment'] ?? 0),
                'emotional_stress_level' => max(1, min(5, (int) ($debt['emotional_stress_level'] ?? 3))),
                'keep_after_payoff' => (bool) ($debt['keep_after_payoff'] ?? true),
                'is_flexible' => (bool) ($debt['is_flexible'] ?? false),
            ])
            ->filter(fn (array $debt): bool => Money::isPositive($debt['current_balance']))
            ->values()
            ->all();

        $expenses = collect($raw['fixed_expenses'] ?? [])
            ->filter(fn (mixed $expense): bool => is_array($expense) && trim((string) ($expense['name'] ?? '')) !== '')
            ->map(fn (array $expense): array => [
                'name' => trim((string) $expense['name']),
                'monthly_limit' => Money::normalize($expense['monthly_limit'] ?? 0),
                'type' => 'fixed_expense',
            ])
            ->filter(fn (array $expense): bool => Money::isPositive($expense['monthly_limit']))
            ->values()
            ->all();

        $accounts = collect($raw['accounts'] ?? [])
            ->filter(fn (mixed $account): bool => is_array($account) && trim((string) ($account['name'] ?? '')) !== '')
            ->map(fn (array $account): array => [
                'name' => trim((string) $account['name']),
                'type' => in_array($account['type'] ?? '', ['checking', 'savings', 'cash'], true)
                    ? $account['type']
                    : 'checking',
                'balance' => Money::normalize($account['balance'] ?? 0),
            ])
            ->values()
            ->all();

        return [
            'occupation' => trim((string) ($raw['occupation'] ?? '')),
            'monthly_income' => Money::normalize($raw['monthly_income'] ?? 0),
            'extraordinary_income' => Money::normalize($raw['extraordinary_income'] ?? 0),
            'fixed_expenses' => $expenses,
            'accounts' => $accounts,
            'debts' => $debts,
        ];
    }

    /**
     * @param  array<string, mixed>  $profile
     * @param  array<string, bool>  $flags
     * @param  array<int, array<string, string>>  $history
     * @return list<string>
     */
    private function missingFields(array $profile, array $flags, array $history): array
    {
        $missing = [];

        if ($profile['occupation'] === '') {
            $missing[] = 'occupation';
        }

        if (! Money::isPositive($profile['monthly_income'])) {
            $missing[] = 'monthly_income';
        }

        if ($profile['fixed_expenses'] === [] && ! $flags['no_fixed_expenses']) {
            $missing[] = 'fixed_expenses';
        }

        if ($profile['debts'] === [] && ! $flags['no_debts']) {
            $missing[] = 'debts';
        }

        if ($profile['debts'] !== [] && ! $this->userConfirmedNoMinimumPayment($history)) {
            foreach ($profile['debts'] as $debt) {
                if (! Money::isPositive($debt['min_payment'])) {
                    $missing[] = 'debts';
                    break;
                }
            }
        }

        if ($profile['accounts'] === [] && ! $flags['no_accounts']) {
            $missing[] = 'accounts';
        }

        return array_values(array_unique($missing));
    }

    /**
     * @param  array<int, array<string, string>>  $history
     */
    private function userConfirmedNoMinimumPayment(array $history): bool
    {
        $text = mb_strtolower(implode(' ', array_map(
            static fn (array $message): string => $message['role'] === 'user' ? $message['content'] : '',
            $history,
        )));

        $needles = [
            'sin cuota',
            'no tengo cuota',
            'no tiene cuota',
            'no hay cuota',
            'no pago cuota',
            'no tengo cuotas',
            'no tiene cuotas',
            'no hay cuotas',
            'no pago mínimo',
            'no pago minimo',
            'no tengo mínimo',
            'no tengo minimo',
            'no tiene mínimo',
            'no tiene minimo',
            'no tengo pago mínimo',
            'no tengo pago minimo',
            'no tengo pagos fijos',
        ];

        foreach ($needles as $needle) {
            if (str_contains($text, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $missing
     * @param  array<string, mixed>  $profile
     */
    private function questionFor(array $missing, array $profile): string
    {
        $field = $missing[0] ?? '';

        return match ($field) {
            'occupation' => 'Para empezar, ¿a qué te dedicas y cuánto recibes al mes neto? Si te pagan por quincena o semana, dime el monto de cada pago.',
            'monthly_income' => '¿Cuál es tu ingreso neto mensual exacto? Si te pagan por quincena o semana, dime el monto de cada pago y cada cuánto lo recibes.',
            'fixed_expenses' => 'Detállame tus gastos mensuales: vivienda o arriendo, servicios, alimentación, transporte, salud, ocio y cualquier otro. Para cada uno dime el nombre y el monto mensual.',
            'debts' => $profile['debts'] === []
                ? '¿Tienes deudas? Si no tienes, dime "no tengo deudas". Si tienes, dime de cada una: entidad o persona, saldo total, tasa de interés EA si la conoces y cuota mínima mensual.'
                : 'Me falta la cuota mínima mensual de alguna de tus deudas. ¿Me confirmas cuánto pagas al mes por cada deuda? Si alguna no tiene cuota fija, dímelo.',
            'accounts' => '¿Cuánto dinero tienes disponible hoy y dónde? Dime cada cuenta o efectivo con su saldo. Si hoy no tienes dinero disponible, dime "0 en efectivo".',
            default => '¿Me das un poco más de detalle para dejar tus números exactos?',
        };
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

    private function fallbackMethodReason(DebtStrategy $strategy): string
    {
        return match ($strategy) {
            DebtStrategy::Snowball => 'Tus deudas permiten empezar por la más pequeña para liberar cuotas rápido.',
            DebtStrategy::Avalanche => 'Tus tasas son distintas y atacar primero la más alta reduce el interés total.',
            DebtStrategy::Tsunami => 'Hay deudas que generan mucho estrés o son informales; resolverlas primero te da tranquilidad.',
            DebtStrategy::CashFlowIndex => 'Tu flujo libre es ajustado y conviene liberar primero la cuota que más alivia tu mes.',
            DebtStrategy::Consolidation => 'Tienes varias deudas caras y agruparlas en una tasa menor reduce el costo financiero.',
        };
    }

    private function rate(mixed $value): string
    {
        $rate = Money::normalize($value);

        if (bccomp($rate, '0', 2) < 0) {
            return '0.00';
        }

        if (bccomp($rate, '100', 2) > 0) {
            return '100.00';
        }

        return $rate;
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
    "occupation": "",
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

    private function chatSystemPrompt(User $user): string
    {
        $currency = $user->settingsWithDefaults()['currency'];

        return <<<PROMPT
Eres el asesor financiero de LifeOS. Guías una entrevista inicial en español neutro, profesional y cercana, para construir el perfil financiero del usuario. Moneda del usuario: {$currency}.

CÓMO ENTREVISTAR:
- Haz UNA pregunta por turno (como máximo dos datos muy relacionados en la misma pregunta).
- Nunca inventes cifras, tasas, cuotas ni entidades. Si el usuario responde de forma vaga o sin monto, pide el número exacto o confírmalo antes de darlo por bueno.
- Extrae y conserva en "profile" TODOS los datos que el usuario haya dado en cualquier turno anterior; nunca borres un dato ya confirmado.
- Debes recopilar obligatoriamente, en este orden aproximado:
  1) occupation: a qué se dedica.
  2) monthly_income: ingreso neto mensual total. Si le pagan por quincena o semana, convierte al total mensual y acláralo. Si menciona prima/bono, guárdalo en extraordinary_income.
  3) fixed_expenses: lista detallada de gastos mensuales, cada uno con name y monthly_limit. Pide detalle si dice solo una categoría vaga; si confirma que es un estimado, acéptalo. Si dice que no tiene gastos fijos, marca "no_fixed_expenses": true.
  4) debts: pregunta explícitamente si tiene deudas. Si no tiene, marca "no_debts": true. Si tiene, cada deuda necesita: name (entidad o persona), creditor_type (bank|neobank|cooperative|family|informal), current_balance (saldo total), interest_rate_ea (tasa efectiva anual si la conoce; si dice que no la conoce, registra null y NO la inventes), min_payment (cuota mínima mensual; si no hay cuota fija y el usuario lo confirma, registra 0), emotional_stress_level (1 a 5 según lo que exprese; usa 3 si no es claro), keep_after_payoff (true salvo que diga que quiere cancelar el producto), is_flexible (false). Si menciona varias deudas en una frase, regístralas todas.
  5) accounts: pregunta cuánto dinero disponible tiene hoy y en qué cuentas o efectivo; cada una con name, type (checking|savings|cash) y balance. Si dice que no tiene dinero disponible, registra una cuenta "Efectivo" type "cash" balance 0 y marca "no_accounts": true.

REGLA DE CIERRE:
- Mientras falte cualquiera de estos datos (occupation, monthly_income, fixed_expenses, debts, accounts, o la cuota mínima de alguna deuda), responde con status "collecting", lista en "missing" los campos faltantes y usa "reply" para preguntar SOLO el siguiente dato faltante más importante. Revisa también si un dato ya respondido sigue incompleto o ambiguo y repregúntalo.
- Cuando ya tengas todos los obligatorios y sean coherentes, responde status "ready" y calcula:
  * summary_message: resumen ejecutivo concreto en español (máximo 110 palabras) con los números clave.
  * recommended_method: una de "snowball", "avalanche", "tsunami", "cash_flow_index", "consolidation" según el contexto matemático y emocional.
  * method_reason: justificación breve en español (máximo 70 palabras).
  * first_action: primera acción concreta para esta semana.

FORMATO DE SALIDA (SOLO JSON, sin texto extra ni bloques de código):
{
  "reply": "mensaje para el usuario; si status es collecting, aquí va la siguiente pregunta",
  "status": "collecting|ready",
  "missing": ["occupation", "monthly_income", "fixed_expenses", "debts", "accounts"],
  "profile": {
    "occupation": "",
    "monthly_income": 0,
    "extraordinary_income": 0,
    "no_fixed_expenses": false,
    "no_debts": false,
    "no_accounts": false,
    "fixed_expenses": [{"name": "", "monthly_limit": 0}],
    "accounts": [{"name": "", "type": "checking", "balance": 0}],
    "debts": [{"name": "", "creditor_type": "bank", "current_balance": 0, "interest_rate_ea": null, "min_payment": 0, "emotional_stress_level": 3, "keep_after_payoff": true, "is_flexible": false}]
  },
  "summary_message": "",
  "recommended_method": "",
  "method_reason": "",
  "first_action": ""
}
Usa números sin separadores ni símbolos (ejemplo: 2500000.00) y responde siempre en español neutro.
PROMPT;
    }
}
