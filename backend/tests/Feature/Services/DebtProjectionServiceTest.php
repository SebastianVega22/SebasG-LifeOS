<?php

namespace Tests\Feature\Services;

use App\Enums\DebtStrategy;
use App\Models\Debt;
use App\Models\User;
use App\Services\DebtProjectionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Tests\TestCase;

class DebtProjectionServiceTest extends TestCase
{
    use RefreshDatabase;

    private DebtProjectionService $engine;

    protected function setUp(): void
    {
        parent::setUp();

        $this->engine = new DebtProjectionService;
    }

    public function test_snowball_orders_by_smallest_balance(): void
    {
        $debts = $this->debts([
            ['name' => 'Vehículo', 'current_balance' => '48000000.00', 'min_payment' => '1200000.00', 'interest_rate_ea' => '14.00'],
            ['name' => 'Mamá', 'current_balance' => '1400000.00', 'min_payment' => '500000.00', 'interest_rate_ea' => '0.00'],
            ['name' => 'Nu', 'current_balance' => '1656615.69', 'min_payment' => '185000.00', 'interest_rate_ea' => '28.50'],
        ]);

        $order = $this->names($this->engine->project($debts, '0', DebtStrategy::Snowball));

        $this->assertSame(['Mamá', 'Nu', 'Vehículo'], $order);
    }

    public function test_avalanche_orders_by_highest_interest_rate(): void
    {
        $debts = $this->debts([
            ['name' => 'Mamá', 'current_balance' => '1400000.00', 'min_payment' => '500000.00', 'interest_rate_ea' => '0.00'],
            ['name' => 'Nu', 'current_balance' => '1656615.69', 'min_payment' => '185000.00', 'interest_rate_ea' => '28.50'],
            ['name' => 'Corvinde', 'current_balance' => '3346358.00', 'min_payment' => '200000.00', 'interest_rate_ea' => '16.50'],
        ]);

        $order = $this->names($this->engine->project($debts, '0', DebtStrategy::Avalanche));

        $this->assertSame(['Nu', 'Corvinde', 'Mamá'], $order);
    }

    public function test_tsunami_orders_by_stress_then_informality(): void
    {
        $debts = $this->debts([
            ['name' => 'Vehículo', 'current_balance' => '48000000.00', 'min_payment' => '1200000.00', 'interest_rate_ea' => '14.00', 'emotional_stress_level' => 1],
            ['name' => 'Mamá', 'current_balance' => '1400000.00', 'min_payment' => '500000.00', 'interest_rate_ea' => '0.00', 'emotional_stress_level' => 5],
            ['name' => 'Prestamista', 'current_balance' => '900000.00', 'min_payment' => '0.00', 'interest_rate_ea' => '0.00', 'emotional_stress_level' => 4, 'creditor_type' => 'informal'],
            ['name' => 'Papá', 'current_balance' => '400000.00', 'min_payment' => '100000.00', 'interest_rate_ea' => '0.00', 'emotional_stress_level' => 4],
        ]);

        $order = $this->names($this->engine->project($debts, '0', DebtStrategy::Tsunami));

        $this->assertSame(['Mamá', 'Prestamista', 'Papá', 'Vehículo'], $order);
    }

    public function test_cash_flow_index_orders_by_balance_per_minimum_payment(): void
    {
        $debts = $this->debts([
            // CFI: 4.800.000 / 100.000 = 48
            ['name' => 'Tarjeta lenta', 'current_balance' => '4800000.00', 'min_payment' => '100000.00', 'interest_rate_ea' => '20.00'],
            // CFI: 1.600.000 / 200.000 = 8
            ['name' => 'Tarjeta rápida', 'current_balance' => '1600000.00', 'min_payment' => '200000.00', 'interest_rate_ea' => '20.00'],
            // No minimum: pushed to the end.
            ['name' => 'Sin cuota', 'current_balance' => '500000.00', 'min_payment' => '0.00', 'interest_rate_ea' => '0.00'],
        ]);

        $order = $this->names($this->engine->project($debts, '0', DebtStrategy::CashFlowIndex));

        $this->assertSame(['Tarjeta rápida', 'Tarjeta lenta', 'Sin cuota'], $order);
    }

    public function test_consolidation_merges_expense_debts_into_a_single_cheaper_obligation(): void
    {
        $debts = $this->debts([
            ['name' => 'Tarjeta Nu', 'current_balance' => '1000000.00', 'min_payment' => '100000.00', 'interest_rate_ea' => '28.50'],
            ['name' => 'Tarjeta Banco', 'current_balance' => '2000000.00', 'min_payment' => '200000.00', 'interest_rate_ea' => '24.00'],
            ['name' => 'Vehículo', 'current_balance' => '5000000.00', 'min_payment' => '500000.00', 'interest_rate_ea' => '14.00'],
        ]);

        $projection = $this->engine->project($debts, '0', DebtStrategy::Consolidation, [
            'consolidation_threshold_ea' => '22',
            'consolidation_rate_ea' => '18',
        ]);

        $order = $this->names($projection);

        $this->assertSame(['Consolidated debt', 'Vehículo'], $order);
        $this->assertSame('3000000.00', $projection['order'][0]['balance']);
        $this->assertSame('18.00', $projection['order'][0]['interest_rate_ea']);
        $this->assertSame('300000.00', $projection['order'][0]['min_payment']);
        $this->assertTrue($projection['order'][0]['is_consolidated']);
    }

    public function test_consolidation_keeps_the_order_when_fewer_than_two_debts_are_expensive(): void
    {
        $debts = $this->debts([
            ['name' => 'Tarjeta Nu', 'current_balance' => '1000000.00', 'min_payment' => '100000.00', 'interest_rate_ea' => '28.50'],
            ['name' => 'Vehículo', 'current_balance' => '5000000.00', 'min_payment' => '500000.00', 'interest_rate_ea' => '14.00'],
        ]);

        $order = $this->names($this->engine->project($debts, '0', DebtStrategy::Consolidation));

        $this->assertSame(['Tarjeta Nu', 'Vehículo'], $order);
    }

    public function test_zero_interest_debt_is_paid_off_without_generating_interest(): void
    {
        $debts = $this->debts([
            ['name' => 'Mamá', 'current_balance' => '1000.00', 'min_payment' => '100.00', 'interest_rate_ea' => '0.00'],
        ]);

        $projection = $this->engine->project($debts, '0', DebtStrategy::Snowball);

        $this->assertTrue($projection['paid_off']);
        $this->assertSame(10, $projection['months']);
        $this->assertSame('0.00', $projection['total_interest']);
        $this->assertSame('1000.00', $projection['total_paid']);
        $this->assertSame('0.00', $projection['remaining_balance']);
        $this->assertCount(10, $projection['timeline']);
    }

    public function test_attack_power_shortens_the_payoff(): void
    {
        $debts = $this->debts([
            ['name' => 'Mamá', 'current_balance' => '1000.00', 'min_payment' => '50.00', 'interest_rate_ea' => '0.00'],
        ]);

        $withoutAttack = $this->engine->project($debts, '0', DebtStrategy::Snowball);
        $withAttack = $this->engine->project($debts, '200.00', DebtStrategy::Snowball);

        $this->assertSame(20, $withoutAttack['months']);
        $this->assertSame(4, $withAttack['months']);
        $this->assertSame('1000.00', $withAttack['total_paid']);
    }

    public function test_freed_minimums_roll_into_the_attack_pool_after_a_debt_is_paid_off(): void
    {
        $debts = $this->debts([
            ['name' => 'Pequeña', 'current_balance' => '300.00', 'min_payment' => '100.00', 'interest_rate_ea' => '0.00'],
            ['name' => 'Grande', 'current_balance' => '1000.00', 'min_payment' => '100.00', 'interest_rate_ea' => '0.00'],
        ]);

        $projection = $this->engine->project($debts, '0', DebtStrategy::Snowball);

        $this->assertTrue($projection['paid_off']);
        $this->assertSame(7, $projection['months']);
        $this->assertSame('1300.00', $projection['total_paid']);
        $this->assertSame('0.00', $projection['timeline'][0]['freed_minimums']);
        $this->assertSame('0.00', $projection['timeline'][0]['attack_pool']);
        $this->assertSame('100.00', $projection['timeline'][3]['freed_minimums']);
        $this->assertSame('100.00', $projection['timeline'][3]['attack_pool']);
        $this->assertSame('200.00', $projection['timeline'][3]['paid']);

        $payoffs = collect($projection['debts'])->keyBy('name');
        $this->assertSame(3, $payoffs['Pequeña']['payoff_month']);
        $this->assertSame(7, $payoffs['Grande']['payoff_month']);
    }

    public function test_projection_methods_diverge_and_attack_pool_grows_when_minimums_are_freed(): void
    {
        $debts = $this->debts([
            ['name' => 'Pequeña', 'current_balance' => '500.00', 'min_payment' => '50.00', 'interest_rate_ea' => '10.00'],
            ['name' => 'Grande', 'current_balance' => '2000.00', 'min_payment' => '100.00', 'interest_rate_ea' => '30.00'],
        ]);

        $snowball = $this->engine->project($debts, '100.00', DebtStrategy::Snowball);
        $avalanche = $this->engine->project($debts, '100.00', DebtStrategy::Avalanche);

        $this->assertTrue($snowball['paid_off']);
        $this->assertTrue($avalanche['paid_off']);
        $this->assertNotSame($snowball['total_interest'], $avalanche['total_interest']);
        $this->assertGreaterThan(100, (float) $snowball['timeline'][count($snowball['timeline']) - 1]['attack_pool']);
        $this->assertGreaterThan(100, (float) $avalanche['timeline'][count($avalanche['timeline']) - 1]['attack_pool']);
    }

    public function test_interest_accrues_monthly_and_total_paid_matches_balance_plus_interest(): void
    {
        $debts = $this->debts([
            ['name' => 'Nu', 'current_balance' => '1200.00', 'min_payment' => '100.00', 'interest_rate_ea' => '24.00'],
        ]);

        $projection = $this->engine->project($debts, '0', DebtStrategy::Avalanche);

        $this->assertTrue($projection['paid_off']);
        $this->assertSame('0.00', $projection['remaining_balance']);
        $this->assertGreaterThan(0, (float) $projection['total_interest']);

        $expected = bcadd('1200.00', $projection['total_interest'], 2);
        $this->assertSame($expected, $projection['total_paid']);
    }

    public function test_debt_without_minimum_or_attack_power_is_never_paid_off(): void
    {
        $debts = $this->debts([
            ['name' => 'Informal', 'current_balance' => '500.00', 'min_payment' => '0.00', 'interest_rate_ea' => '0.00', 'creditor_type' => 'informal'],
        ]);

        $projection = $this->engine->project($debts, '0', DebtStrategy::Tsunami);

        $this->assertFalse($projection['paid_off']);
        $this->assertNull($projection['months']);
        $this->assertSame('500.00', $projection['remaining_balance']);
    }

    public function test_informal_debts_are_recognized_by_the_model(): void
    {
        $debts = $this->debts([
            ['name' => 'Prestamista', 'current_balance' => '500.00', 'min_payment' => '50.00', 'interest_rate_ea' => '0.00', 'creditor_type' => 'informal'],
        ]);

        $this->assertTrue($debts->first()->isInformal());
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return Collection<int, Debt>
     */
    private function debts(array $rows): Collection
    {
        $user = User::factory()->create();

        return collect($rows)->map(fn (array $row) => $user->debts()->create($row + [
            'creditor_type' => 'bank',
            'interest_rate_ea' => '0.00',
            'min_payment' => '0.00',
            'emotional_stress_level' => 1,
            'status' => 'active',
        ]));
    }

    /**
     * @param  array<string, mixed>  $projection
     * @return list<string>
     */
    private function names(array $projection): array
    {
        return array_map(
            static fn (array $item): string => $item['name'],
            $projection['order'],
        );
    }
}
