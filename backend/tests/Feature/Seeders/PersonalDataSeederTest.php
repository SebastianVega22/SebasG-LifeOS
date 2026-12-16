<?php

namespace Tests\Feature\Seeders;

use App\Models\BudgetCategory;
use App\Models\FinancialAccount;
use App\Models\LifePillar;
use App\Models\Reward;
use App\Models\ScheduleTemplate;
use App\Models\Transaction;
use App\Models\User;
use Database\Seeders\PersonalDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class PersonalDataSeederTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL = 'sebasyolo2005@gmail.com';

    public function test_it_creates_the_user_with_the_email_as_password(): void
    {
        $this->seed(PersonalDataSeeder::class);

        $user = User::where('email', self::EMAIL)->first();

        $this->assertNotNull($user);
        $this->assertSame('Sebastian Galvis', $user->name);
        $this->assertTrue(Hash::check(self::EMAIL, $user->password));
        $this->assertSame(0, (int) $user->wallet_points);
        $this->assertSame(0, (int) $user->current_streak);
    }

    public function test_it_stores_the_configured_rules_in_settings(): void
    {
        $this->seed(PersonalDataSeeder::class);

        $settings = User::where('email', self::EMAIL)->firstOrFail()->settingsWithDefaults();

        $this->assertSame('COP', $settings['currency']);
        $this->assertSame('monthly', $settings['income_cycle']);
        $this->assertSame('snowball', $settings['debt_strategy']);
        $this->assertSame(240000, $settings['pocket_budget']);
        $this->assertSame(['debt_pct' => 90, 'leisure_pct' => 10], $settings['extra_income_rule']);
        $this->assertSame([10, 25, 50, 100], $settings['points_by_level']);
        $this->assertSame(['enabled' => true, 'until' => '10:00'], $settings['grace_window']);
        $this->assertSame(['days' => 7, 'min_completion_pct' => 80, 'multiplier' => 1.2], $settings['streak']);
    }

    public function test_it_loads_the_financial_dataset(): void
    {
        $this->seed(PersonalDataSeeder::class);

        $user = User::where('email', self::EMAIL)->firstOrFail();

        $this->assertSame(3, $user->financialAccounts()->count());
        $this->assertSame(5, $user->budgetCategories()->count());
        $this->assertSame(5, $user->debts()->count());
        $this->assertSame(3, $user->transactions()->count());

        $main = FinancialAccount::where('name', 'Cuenta Nómina / Principal')->firstOrFail();
        $this->assertSame('checking', $main->type);
        $this->assertSame('2600000.00', $main->balance);

        $debts = $user->debts()->orderBy('priority_order')->get();
        $this->assertSame(
            ['Deuda Mamá', 'Deuda Papá', 'Tarjeta de Crédito Nu', 'Corviexpress Libre Inversión + Tarjeta', 'Crédito Vehículo'],
            $debts->pluck('name')->all(),
        );
        $this->assertSame('48000000.00', $debts->last()->current_balance);
        $this->assertTrue((bool) $debts->last()->keep_after_payoff);
        $this->assertSame(5, (int) $debts->firstWhere('name', 'Deuda Mamá')->emotional_stress_level);
        $this->assertSame(1, (int) $debts->last()->emotional_stress_level);

        $payment = Transaction::where('description', 'Liquidación total deuda mamá con prima')->firstOrFail();
        $this->assertSame('debt_payment', $payment->type);
        $this->assertSame('1400000.00', $payment->amount);
        $this->assertSame('Deuda Mamá', $payment->debt->name);

        $leisure = Transaction::where('description', 'Salida domingo')->firstOrFail();
        $this->assertSame('expense', $leisure->type);
        $this->assertSame('Ocio y Recompensas (Bonos)', $leisure->category->name);
        $this->assertSame('Cuenta Nómina / Principal', $leisure->account->name);

        $prima = Transaction::where('description', 'Prima de diciembre')->firstOrFail();
        $this->assertTrue((bool) $prima->is_extraordinary);
        $this->assertSame('income', $prima->type);
    }

    public function test_it_loads_the_weekly_schedule_and_rewards(): void
    {
        $this->seed(PersonalDataSeeder::class);

        $user = User::where('email', self::EMAIL)->firstOrFail();

        $this->assertSame(7, $user->lifePillars()->count());
        $this->assertSame(39, $user->scheduleTemplates()->count());
        $this->assertSame(5, $user->rewards()->count());

        $pillar = LifePillar::where('name', 'Trabajo Core')->firstOrFail();
        $this->assertSame('#3B82F6', $pillar->color_hex);
        $this->assertSame(2400, $pillar->weekly_target_minutes);

        $frogs = ScheduleTemplate::where('is_frog', true)->get();
        $this->assertCount(7, $frogs);
        $this->assertSame([0, 1, 2, 3, 4, 5, 6], $frogs->pluck('day_of_week')->sort()->values()->all());

        $saturday = ScheduleTemplate::where('day_of_week', 6)->orderBy('start_time')->firstOrFail();
        $this->assertSame('Estudio Profundo: Curso Carrera / Proyecto', $saturday->title);
        $this->assertSame(4, $saturday->difficulty_level);
        $this->assertSame(100, $saturday->custom_points);

        $major = Reward::where('tier', 'major')->firstOrFail();
        $this->assertSame(2500, $major->points_cost);
        $this->assertSame('200000.00', $major->financial_cost);
        $this->assertSame(1, Reward::where('financial_cost', 0)->count());
    }

    public function test_running_the_seeder_twice_keeps_a_single_dataset(): void
    {
        $this->seed(PersonalDataSeeder::class);
        $this->seed(PersonalDataSeeder::class);

        $user = User::where('email', self::EMAIL)->firstOrFail();

        $this->assertSame(1, User::where('email', self::EMAIL)->count());
        $this->assertSame(3, $user->financialAccounts()->count());
        $this->assertSame(5, $user->budgetCategories()->count());
        $this->assertSame(5, $user->debts()->count());
        $this->assertSame(3, $user->transactions()->count());
        $this->assertSame(7, $user->lifePillars()->count());
        $this->assertSame(39, $user->scheduleTemplates()->count());
        $this->assertSame(5, $user->rewards()->count());
        $this->assertSame(5, BudgetCategory::count());
    }
}
