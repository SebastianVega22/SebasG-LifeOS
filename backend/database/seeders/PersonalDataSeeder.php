<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\BudgetCategory;
use App\Models\Debt;
use App\Models\FinancialAccount;
use App\Models\LifePillar;
use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

/**
 * Personal starting point for Sebastian: cash flow, debts, life pillars,
 * weekly schedule and rewards catalog.
 *
 * Money is stored as NUMERIC(15,2) strings and transaction amounts are always
 * positive; the sign comes from the transaction type.
 */
class PersonalDataSeeder extends Seeder
{
    use WithoutModelEvents;

    private const EMAIL = 'sebasyolo2005@gmail.com';

    private const NAME = 'Sebastian Galvis';

    public function run(): void
    {
        $user = $this->seedUser();
        $accounts = $this->seedAccounts($user);
        $categories = $this->seedBudgetCategories($user);
        $debts = $this->seedDebts($user);
        $this->seedTransactions($user, $accounts, $categories, $debts);
        $pillars = $this->seedLifePillars($user);
        $this->seedScheduleTemplates($user, $pillars);
        $this->seedRewards($user);

        $this->command?->info("Personal data ready for {$user->email}.");
    }

    private function seedUser(): User
    {
        $user = User::firstOrCreate(
            ['email' => self::EMAIL],
            [
                'name' => self::NAME,
                'password' => self::EMAIL,
                'wallet_points' => 0,
                'current_streak' => 0,
                'longest_streak' => 0,
                'role' => UserRole::SuperAdmin->value,
                'is_active' => true,
                'settings' => [
                    'currency' => 'COP',
                    'income_cycle' => 'monthly',
                    'debt_strategy' => 'snowball',
                    'pocket_budget' => 240000,
                    'extra_income_rule' => [
                        'debt_pct' => 90,
                        'leisure_pct' => 10,
                    ],
                    'points_by_level' => [10, 25, 50, 100],
                    'grace_window' => [
                        'enabled' => true,
                        'until' => '10:00',
                    ],
                    'streak' => [
                        'days' => 7,
                        'min_completion_pct' => 80,
                        'multiplier' => 1.2,
                    ],
                ],
            ],
        );

        if (! $user->isSuperAdmin() || ! $user->is_active) {
            $user->forceFill([
                'role' => UserRole::SuperAdmin->value,
                'is_active' => true,
            ])->save();
        }

        return $user;
    }

    /**
     * @return array<string, FinancialAccount>
     */
    private function seedAccounts(User $user): array
    {
        $rows = [
            ['name' => 'Cuenta Nómina / Principal', 'type' => 'checking', 'balance' => '2600000.00'],
            ['name' => 'Fondo Prima Diciembre', 'type' => 'savings', 'balance' => '1500000.00'],
            ['name' => 'Aportes Sociales Corvinde', 'type' => 'savings', 'balance' => '0.00'],
        ];

        $accounts = [];

        foreach ($rows as $row) {
            $accounts[$row['name']] = $user->financialAccounts()->firstOrCreate(
                ['name' => $row['name']],
                ['type' => $row['type'], 'balance' => $row['balance'], 'is_active' => true],
            );
        }

        return $accounts;
    }

    /**
     * @return array<string, BudgetCategory>
     */
    private function seedBudgetCategories(User $user): array
    {
        $rows = [
            ['name' => 'Cuota Vehículo', 'type' => 'fixed_expense', 'monthly_limit' => '1200000.00', 'alert_pct' => 100],
            ['name' => 'Servicios Públicos (Agua, Luz, Internet)', 'type' => 'fixed_expense', 'monthly_limit' => '300000.00', 'alert_pct' => 90],
            ['name' => 'Aportes Cooperativa Corvinde', 'type' => 'fixed_expense', 'monthly_limit' => '90000.00', 'alert_pct' => 100],
            ['name' => 'Bolsillo / Gasolina / Comida Diaria', 'type' => 'variable_expense', 'monthly_limit' => '240000.00', 'alert_pct' => 80],
            ['name' => 'Ocio y Recompensas (Bonos)', 'type' => 'leisure_rewards', 'monthly_limit' => '200000.00', 'alert_pct' => 80],
        ];

        $categories = [];

        foreach ($rows as $row) {
            $categories[$row['name']] = $user->budgetCategories()->firstOrCreate(
                ['name' => $row['name']],
                [
                    'type' => $row['type'],
                    'monthly_limit' => $row['monthly_limit'],
                    'alert_pct' => $row['alert_pct'],
                ],
            );
        }

        return $categories;
    }

    /**
     * @return array<string, Debt>
     */
    private function seedDebts(User $user): array
    {
        $rows = [
            [
                'name' => 'Deuda Mamá',
                'creditor_type' => 'family',
                'current_balance' => '1400000.00',
                'emotional_stress_level' => 5,
                'interest_rate_ea' => '0.00',
                'min_payment' => '500000.00',
                'is_flexible' => false,
                'keep_after_payoff' => false,
                'priority_order' => 1,
            ],
            [
                'name' => 'Deuda Papá',
                'creditor_type' => 'family',
                'current_balance' => '400000.00',
                'emotional_stress_level' => 4,
                'interest_rate_ea' => '0.00',
                'min_payment' => '100000.00',
                'is_flexible' => true,
                'keep_after_payoff' => false,
                'priority_order' => 2,
            ],
            [
                'name' => 'Tarjeta de Crédito Nu',
                'creditor_type' => 'neobank',
                'current_balance' => '1656615.69',
                'emotional_stress_level' => 3,
                'interest_rate_ea' => '28.50',
                'min_payment' => '185000.00',
                'is_flexible' => false,
                'keep_after_payoff' => false,
                'priority_order' => 3,
            ],
            [
                'name' => 'Corviexpress Libre Inversión + Tarjeta',
                'creditor_type' => 'cooperative',
                'current_balance' => '3346358.00',
                'emotional_stress_level' => 2,
                'interest_rate_ea' => '16.50',
                'min_payment' => '200000.00',
                'is_flexible' => true,
                'keep_after_payoff' => true,
                'priority_order' => 4,
            ],
            [
                'name' => 'Crédito Vehículo',
                'creditor_type' => 'bank',
                'current_balance' => '48000000.00',
                'emotional_stress_level' => 1,
                'interest_rate_ea' => '14.00',
                'min_payment' => '1200000.00',
                'is_flexible' => false,
                'keep_after_payoff' => true,
                'priority_order' => 5,
            ],
        ];

        $debts = [];

        foreach ($rows as $row) {
            $debts[$row['name']] = $user->debts()->firstOrCreate(
                ['name' => $row['name']],
                [
                    'creditor_type' => $row['creditor_type'],
                    'initial_balance' => $row['current_balance'],
                    'current_balance' => $row['current_balance'],
                    'interest_rate_ea' => $row['interest_rate_ea'],
                    'min_payment' => $row['min_payment'],
                    'emotional_stress_level' => $row['emotional_stress_level'],
                    'is_flexible' => $row['is_flexible'],
                    'keep_after_payoff' => $row['keep_after_payoff'],
                    'priority_order' => $row['priority_order'],
                    'status' => 'active',
                ],
            );
        }

        return $debts;
    }

    /**
     * @param  array<string, FinancialAccount>  $accounts
     * @param  array<string, BudgetCategory>  $categories
     * @param  array<string, Debt>  $debts
     */
    private function seedTransactions(User $user, array $accounts, array $categories, array $debts): void
    {
        $date = now()->startOfMonth()->toDateString();
        $account = $accounts['Cuenta Nómina / Principal'];

        $rows = [
            [
                'description' => 'Prima de diciembre',
                'type' => 'income',
                'amount' => '1500000.00',
                'is_extraordinary' => true,
                'account_id' => $account->id,
                'category_id' => null,
                'debt_id' => null,
            ],
            [
                'description' => 'Liquidación total deuda mamá con prima',
                'type' => 'debt_payment',
                'amount' => '1400000.00',
                'is_extraordinary' => false,
                'account_id' => $account->id,
                'category_id' => null,
                'debt_id' => $debts['Deuda Mamá']->id,
            ],
            [
                'description' => 'Salida domingo',
                'type' => 'expense',
                'amount' => '200000.00',
                'is_extraordinary' => false,
                'account_id' => $account->id,
                'category_id' => $categories['Ocio y Recompensas (Bonos)']->id,
                'debt_id' => null,
            ],
        ];

        foreach ($rows as $row) {
            $user->transactions()->firstOrCreate(
                ['description' => $row['description']],
                [
                    'account_id' => $row['account_id'],
                    'category_id' => $row['category_id'],
                    'debt_id' => $row['debt_id'],
                    'type' => $row['type'],
                    'amount' => $row['amount'],
                    'transaction_date' => $date,
                    'is_extraordinary' => $row['is_extraordinary'],
                ],
            );
        }
    }

    /**
     * @return array<string, LifePillar>
     */
    private function seedLifePillars(User $user): array
    {
        $rows = [
            ['name' => 'Trabajo Core', 'color_hex' => '#3B82F6', 'icon' => 'briefcase', 'weekly_target_minutes' => 2400],
            ['name' => 'Inglés B2 (Meta Anual)', 'color_hex' => '#8B5CF6', 'icon' => 'languages', 'weekly_target_minutes' => 360],
            ['name' => 'Entrenamiento & Salud', 'color_hex' => '#10B981', 'icon' => 'dumbbell', 'weekly_target_minutes' => 360],
            ['name' => 'Curso & Carrera Tech', 'color_hex' => '#F59E0B', 'icon' => 'code', 'weekly_target_minutes' => 300],
            ['name' => 'Streaming (Hobbie)', 'color_hex' => '#EC4899', 'icon' => 'video', 'weekly_target_minutes' => 420],
            ['name' => 'Marca Personal / Documentar Día', 'color_hex' => '#06B6D4', 'icon' => 'camera', 'weekly_target_minutes' => 150],
            ['name' => 'Finanzas & Planificación', 'color_hex' => '#64748B', 'icon' => 'wallet', 'weekly_target_minutes' => 60],
        ];

        $pillars = [];

        foreach ($rows as $row) {
            $pillars[$row['name']] = $user->lifePillars()->firstOrCreate(
                ['name' => $row['name']],
                [
                    'color_hex' => $row['color_hex'],
                    'icon' => $row['icon'],
                    'weekly_target_minutes' => $row['weekly_target_minutes'],
                ],
            );
        }

        return $pillars;
    }

    /**
     * @param  array<string, LifePillar>  $pillars
     */
    private function seedScheduleTemplates(User $user, array $pillars): void
    {
        $pillarNames = [
            'work' => 'Trabajo Core',
            'english' => 'Inglés B2 (Meta Anual)',
            'training' => 'Entrenamiento & Salud',
            'course' => 'Curso & Carrera Tech',
            'streaming' => 'Streaming (Hobbie)',
            'brand' => 'Marca Personal / Documentar Día',
            'finance' => 'Finanzas & Planificación',
        ];

        foreach ($this->weeklyTemplate() as $row) {
            [$day, $start, $end, $title, $pillar, $difficulty, $points, $isFrog] = $row;

            $user->scheduleTemplates()->firstOrCreate(
                [
                    'day_of_week' => $day,
                    'start_time' => $start,
                    'title' => $title,
                ],
                [
                    'pillar_id' => $pillars[$pillarNames[$pillar]]->id,
                    'end_time' => $end,
                    'difficulty_level' => $difficulty,
                    'custom_points' => $points,
                    'is_frog' => $isFrog,
                    'is_active' => true,
                ],
            );
        }
    }

    private function seedRewards(User $user): void
    {
        $rows = [
            [
                'title' => 'Café de especialidad / Postre favorito',
                'tier' => 'small',
                'points_cost' => 200,
                'financial_cost' => '15000.00',
                'description' => 'Gusto rápido sin culpa después de cumplir los bloques del día.',
            ],
            [
                'title' => '2 Horas de Gaming libre (fuera de stream)',
                'tier' => 'small',
                'points_cost' => 250,
                'financial_cost' => '0.00',
                'description' => 'Tiempo 100% libre sin cámaras ni objetivos.',
            ],
            [
                'title' => 'Pedir comida a domicilio el fin de semana',
                'tier' => 'medium',
                'points_cost' => 600,
                'financial_cost' => '45000.00',
                'description' => 'Cena especial el viernes o sábado por la noche.',
            ],
            [
                'title' => 'Salida social / Cita de fin de semana',
                'tier' => 'medium',
                'points_cost' => 900,
                'financial_cost' => '150000.00',
                'description' => 'Salida cubierta dentro del presupuesto de ocio tras semana disciplinada.',
            ],
            [
                'title' => 'Compra de ropa o accesorio para el setup',
                'tier' => 'major',
                'points_cost' => 2500,
                'financial_cost' => '200000.00',
                'description' => 'Recompensa mayor por mantener racha superior a 2 semanas.',
            ],
        ];

        foreach ($rows as $row) {
            $user->rewards()->firstOrCreate(
                ['title' => $row['title']],
                [
                    'description' => $row['description'],
                    'tier' => $row['tier'],
                    'points_cost' => $row['points_cost'],
                    'financial_cost' => $row['financial_cost'],
                    'is_active' => true,
                ],
            );
        }
    }

    /**
     * Weekly template: [day_of_week, start, end, title, pillar, difficulty, points, is_frog].
     *
     * 1 = Monday ... 6 = Saturday, 0 = Sunday.
     *
     * @return array<int, array{0: int, 1: string, 2: string, 3: string, 4: string, 5: int, 6: int, 7: bool}>
     */
    private function weeklyTemplate(): array
    {
        return [
            // Monday
            [1, '06:45', '07:45', 'Clase / Vocabulario Inglés B2', 'english', 3, 50, true],
            [1, '07:45', '08:15', 'Grabar clip mañana (Rutina + Café)', 'brand', 1, 10, false],
            [1, '08:30', '12:30', 'Trabajo - Bloque Deep Work 1', 'work', 2, 25, false],
            [1, '13:30', '17:30', 'Trabajo - Bloque 2', 'work', 2, 25, false],
            [1, '17:45', '19:15', 'Entrenamiento Fuerza / Gym', 'training', 3, 50, false],
            [1, '20:15', '21:45', 'Curso / Habilidad de Carrera', 'course', 3, 50, false],
            [1, '22:00', '22:15', 'Grabar clip cierre + Check gastos', 'brand', 1, 10, false],

            // Tuesday
            [2, '06:45', '07:45', 'Inglés B2: Listening & Speaking', 'english', 3, 50, true],
            [2, '08:30', '12:30', 'Trabajo - Bloque Deep Work 1', 'work', 2, 25, false],
            [2, '12:45', '13:15', 'Podcast en Inglés (Almuerzo)', 'english', 1, 10, false],
            [2, '13:30', '17:30', 'Trabajo - Bloque 2', 'work', 2, 25, false],
            [2, '17:45', '19:15', 'Entrenamiento Fuerza / Gym', 'training', 3, 50, false],
            [2, '20:15', '22:15', 'Directo / Stream (Gaming o Just Chatting)', 'streaming', 2, 25, false],
            [2, '22:15', '22:30', 'Grabar clip cierre + Check gastos', 'brand', 1, 10, false],

            // Wednesday
            [3, '06:45', '07:45', 'Clase / Gramática Inglés B2', 'english', 3, 50, true],
            [3, '07:45', '08:15', 'Grabar clip mañana (Setup / Rutina)', 'brand', 1, 10, false],
            [3, '08:30', '12:30', 'Trabajo - Bloque Deep Work 1', 'work', 2, 25, false],
            [3, '13:30', '17:30', 'Trabajo - Bloque 2', 'work', 2, 25, false],
            [3, '18:00', '18:45', 'Descanso activo / Movilidad / Cardio suave', 'training', 1, 10, false],
            [3, '20:15', '21:45', 'Curso / Habilidad de Carrera', 'course', 3, 50, false],
            [3, '21:45', '22:15', 'Editar 1 clip corto de la semana', 'brand', 2, 25, false],

            // Thursday
            [4, '06:45', '07:45', 'Inglés B2: Listening & Speaking', 'english', 3, 50, true],
            [4, '08:30', '12:30', 'Trabajo - Bloque Deep Work 1', 'work', 2, 25, false],
            [4, '12:45', '13:15', 'Podcast en Inglés (Almuerzo)', 'english', 1, 10, false],
            [4, '13:30', '17:30', 'Trabajo - Bloque 2', 'work', 2, 25, false],
            [4, '17:45', '19:15', 'Entrenamiento Fuerza / Gym', 'training', 3, 50, false],
            [4, '20:15', '22:15', 'Directo / Stream (Tech / Gaming)', 'streaming', 2, 25, false],
            [4, '22:15', '22:30', 'Grabar clip cierre + Check gastos', 'brand', 1, 10, false],

            // Friday
            [5, '06:45', '07:45', 'Inglés B2: Repaso y Simulación Examen', 'english', 3, 50, true],
            [5, '07:45', '08:15', 'Grabar clip mañana', 'brand', 1, 10, false],
            [5, '08:30', '12:30', 'Trabajo - Bloque Deep Work 1', 'work', 2, 25, false],
            [5, '13:30', '17:30', 'Trabajo - Cierre de semana laboral', 'work', 2, 25, false],
            [5, '17:45', '19:15', 'Entrenamiento Fuerza / Gym', 'training', 3, 50, false],

            // Saturday
            [6, '09:30', '11:30', 'Estudio Profundo: Curso Carrera / Proyecto', 'course', 4, 100, true],
            [6, '14:00', '17:00', 'Stream Largo Fin de Semana', 'streaming', 2, 25, false],
            [6, '17:15', '18:30', 'Entrenamiento Opcional / Deporte', 'training', 2, 25, false],

            // Sunday
            [0, '10:30', '11:30', 'Revisión Finanzas, Deudas y Planificación Semanal', 'finance', 2, 25, true],
            [0, '15:00', '16:30', 'Compilar y Editar Reels/TikToks de la semana', 'brand', 3, 50, false],
            [0, '20:00', '22:00', 'Stream Chill / Cierre de Semana', 'streaming', 2, 25, false],
        ];
    }
}
