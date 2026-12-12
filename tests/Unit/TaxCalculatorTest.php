<?php

namespace Tests\Unit;

use App\Tax\ItrFormSelector;
use App\Tax\TaxCalculator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Engine tests — pure PHP, no database. Expected values worked by hand from the
 * AY 2026-27 utility formulas (slabs, 87A + marginal relief, surcharge MR, 234A/B/C).
 */
class TaxCalculatorTest extends TestCase
{
    private TaxCalculator $calc;

    protected function setUp(): void
    {
        $cfg = require __DIR__ . '/../../config/tax_rules.php';
        $this->calc = new TaxCalculator($cfg['years']);
    }

    private function f(array $income, array $ded = [], array $extra = []): array
    {
        return array_replace_recursive([
            'tax_year' => 2025,
            'personal' => ['dob' => '1990-05-10', 'residency' => 'resident'],
            'answers' => ['salary' => true, 'business' => 'none'],
            'income' => $income,
            'deductions' => $ded,
        ], $extra);
    }

    public static function cases(): array
    {
        return [
            'new: 12.75 L salary → nil (87A)' => [['salary' => ['gross' => 1275000]], [], 'new', 1200000, 0],
            'new: 13.5 L salary' => [['salary' => ['gross' => 1350000]], [], 'new', 1275000, 74100],
            'new: TI 12.10 L → marginal relief' => [['salary' => ['gross' => 1285000]], [], 'new', 1210000, 10400],
            'old: 10 L, 80C 1.5 L, 80D 25k' => [['salary' => ['gross' => 1000000]], ['ppf' => 150000, 'd80Self' => 25000], 'old', 775000, 70200],
            'new: 51 L → surcharge with marginal relief' => [['salary' => ['gross' => 5175000]], [], 'new', 5100000, 1227200],
            'new: salary 5 L + LTCG 2 L' => [['salary' => ['gross' => 500000], 'capitalGains' => ['ltcg112A' => 200000]], [], 'new', 625000, 9750],
            'old: HRA exemption' => [['salary' => ['gross' => 1450000, 'basic' => 600000, 'hraReceived' => 240000, 'rentPaid' => 240000, 'profTax' => 2500]], ['epf' => 72000, 'ppf' => 50000, 'elss' => 40000, 'lic' => 24000], 'old', 1067500, 138060],
            'old: let-out HP loss capped at 2 L' => [['salary' => ['gross' => 1500000], 'houseProperty' => ['type' => 'let', 'rent' => 120000, 'interest' => 400000]], [], 'old', 1250000, 195000],
        ];
    }

    #[DataProvider('cases')]
    public function test_tax(array $income, array $ded, string $regime, int $ti, int $tax): void
    {
        $r = $this->calc->compute($this->f($income, $ded), $regime, ['filing_date' => '2026-07-15']);
        $this->assertSame($ti, $r['total_income']);
        $this->assertSame($tax, $r['net_tax_liability']);
    }

    public function test_senior_old_regime_basic_exemption(): void
    {
        $r = $this->calc->compute($this->f(['salary' => ['gross' => 600000]], [], ['personal' => ['dob' => '1960-01-01']]), 'old', ['filing_date' => '2026-07-15']);
        $this->assertSame(300000, $r['basic_exemption']);
        $this->assertSame(20800, $r['net_tax_liability']);
    }

    public function test_old_regime_surcharge_37_with_marginal_relief(): void
    {
        $r = $this->calc->compute($this->f(['salary' => ['gross' => 51050000]]), 'old', ['filing_date' => '2026-07-15']);
        $this->assertSame(0.37, $r['surcharge_rate']);
        $this->assertSame(4403125, $r['surcharge']);
    }

    public function test_presumptive_44ad_and_44ada(): void
    {
        $f = $this->f(['business' => ['adDigital' => 5000000, 'adCash' => 500000]], [], ['answers' => ['salary' => false, 'business' => 'presumptive']]);
        $r = $this->calc->compute($f, 'new', ['filing_date' => '2026-08-20']);
        $this->assertSame(340000, $r['business']['total']);   // 6% of 50 L + 8% of 5 L

        $f = $this->f(['business' => ['adaReceipts' => 2000000]], [], ['answers' => ['salary' => false, 'business' => 'presumptive']]);
        $r = $this->calc->compute($f, 'new', ['filing_date' => '2026-08-20']);
        $this->assertSame(1000000, $r['business']['total']);
        $this->assertSame(0, $r['net_tax_liability']);
    }

    public function test_interest_234_a_b_c_and_fee_234f(): void
    {
        $f = $this->f(['otherSources' => ['fd' => 1575000]], [], ['answers' => ['salary' => false]]);
        $r = $this->calc->compute($f, 'new', ['filing_date' => '2026-12-12', 'itr' => 'ITR-2']);
        $this->assertSame(120900, $r['net_tax_liability']);
        $this->assertSame(6045, $r['interest']['234A']['amount']);   // 5 months × 1% × 1,20,900
        $this->assertSame(10881, $r['interest']['234B']['amount']);  // 9 months
        $this->assertSame(6102, $r['interest']['234C']['amount']);
        $this->assertSame(5000, $r['fee_234f']);
    }

    public function test_business_loss_not_set_off_against_salary(): void
    {
        $f = $this->f(['salary' => ['gross' => 900000], 'otherSources' => ['fd' => 100000], 'business' => ['turnover' => 500000, 'expenses' => 700000]], [], ['answers' => ['business' => 'regular']]);
        $r = $this->calc->compute($f, 'new', ['filing_date' => '2026-07-20', 'itr' => 'ITR-3']);
        $this->assertSame(825000, $r['total_income']);
        $this->assertSame(100000, $r['business']['loss_carried_forward']);
    }

    public function test_agricultural_income_partial_integration(): void
    {
        $f = $this->f(['otherSources' => ['fd' => 800000, 'agricultural' => 200000]], [], ['answers' => ['salary' => false]]);
        $r = $this->calc->compute($f, 'old', ['filing_date' => '2026-07-20']);
        $this->assertSame(102500, $r['normal_tax']);
    }

    public function test_itr_selection(): void
    {
        $sel = new ItrFormSelector($this->calc);
        $this->assertSame('ITR-1', $sel->select($this->f(['salary' => ['gross' => 900000], 'capitalGains' => ['ltcg112A' => 100000]], [], ['answers' => ['houseProperty' => 'none', 'capitalGains' => true]]))['type']);
        $this->assertSame('ITR-2', $sel->select($this->f(['salary' => ['gross' => 900000], 'capitalGains' => ['stcg111A' => 10000]], [], ['answers' => ['capitalGains' => true]]))['type']);
        $this->assertSame('ITR-4', $sel->select($this->f(['business' => ['adaReceipts' => 2000000]], [], ['answers' => ['business' => 'presumptive']]))['type']);
        $this->assertSame('ITR-3', $sel->select($this->f(['business' => ['adaReceipts' => 8000000]], [], ['answers' => ['business' => 'presumptive']]))['type']);
        $this->assertSame('ITR-3', $sel->select($this->f([], [], ['answers' => ['business' => 'regular']]))['type']);
    }
}
