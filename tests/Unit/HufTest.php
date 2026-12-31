<?php

namespace Tests\Unit;

use App\Tax\ItrFormSelector;
use App\Tax\ItrJsonBuilder;
use App\Tax\TaxCalculator;
use PHPUnit\Framework\TestCase;

/** HUF (PAN 4th letter H) on the personal engine: no 87A rebate, no salary, no individual-only deductions, no ITR-1. */
class HufTest extends TestCase
{
    private TaxCalculator $calc;

    protected function setUp(): void
    {
        $this->calc = new TaxCalculator((require __DIR__ . '/../../config/tax_rules.php')['years']);
    }

    private function f(string $kind, array $over = []): array
    {
        return array_replace_recursive([
            'tax_year' => 2025, 'kind' => $kind,
            'personal' => ['name' => 'Ramesh Kumar HUF', 'pan' => 'ABCHR1234K', 'dob' => '1950-01-01', 'residency' => 'resident',
                'kartaName' => 'Ramesh Kumar', 'kartaPan' => 'ABCPK1234L', 'state' => 'Delhi', 'city' => 'Delhi'],
            'answers' => ['salary' => false, 'business' => 'none', 'houseProperty' => 'none', 'capitalGains' => false],
            'income' => ['otherSources' => ['fd' => 1000000]],
            'deductions' => [],
            'filing_date' => '2026-07-15',
        ], $over);
    }

    public function test_no_87a_rebate_for_huf(): void
    {
        $ind = $this->calc->compute($this->f('individual'), 'new');
        $huf = $this->calc->compute($this->f('huf'), 'new');
        $this->assertSame(0, (int) $ind['net_tax_liability']);          // individual: 87A wipes it out
        $this->assertSame(0, (int) $huf['rebate_87a']);
        $this->assertSame(41600, (int) $huf['net_tax_liability']);      // 5% of 4 L + 10% of 2 L + 4% cess
    }

    public function test_no_senior_citizen_exemption_for_huf(): void
    {
        // dob = date of formation; an HUF formed in 1950 is not a "senior citizen"
        $huf = $this->calc->compute($this->f('huf'), 'old');
        $this->assertSame(0, (int) $huf['age']);
        $this->assertSame(117000, (int) $huf['net_tax_liability']);     // 12,500 + 1,00,000 = 1,12,500 + cess
    }

    public function test_salary_is_ignored_for_huf(): void
    {
        $huf = $this->calc->compute($this->f('huf', ['income' => ['salary' => ['gross' => 500000]]]), 'new');
        $this->assertSame(0, (int) $huf['salary']['income']);
    }

    public function test_individual_only_deductions_are_dropped(): void
    {
        $d = ['lic' => 100000, 'epf' => 50000, 'tuitionFees' => 40000, 'ccd1b' => 50000, 'e80' => 30000];
        $ind = $this->calc->compute($this->f('individual', ['deductions' => $d]), 'old');
        $huf = $this->calc->compute($this->f('huf', ['deductions' => $d]), 'old');
        $this->assertSame(100000, (int) $huf['deductions']);            // only LIC (80C)
        $this->assertGreaterThan(100000, (int) $ind['deductions']);
    }

    public function test_huf_never_gets_itr1_and_json_has_status_h(): void
    {
        $sel = new ItrFormSelector($this->calc);
        $this->assertSame('ITR-1', $sel->select($this->f('individual'))['type']);
        $this->assertSame('ITR-2', $sel->select($this->f('huf'))['type']);
        $res = $this->calc->compute($this->f('huf'), 'new');
        $json = ItrJsonBuilder::build($this->f('huf'), $res, 'ITR-2', ['filing_status' => 'open']);
        $body = reset($json['ITR']);
        $this->assertSame('H', $body['PartA_GEN1']['PersonalInfo']['Status'] ?? $body['PersonalInfo']['Status'] ?? null);
        $this->assertSame('K', $body['Verification']['Capacity']);
        $this->assertSame('ABCPK1234L', $body['Verification']['Declaration']['AssesseeVerPAN']);
    }
}
