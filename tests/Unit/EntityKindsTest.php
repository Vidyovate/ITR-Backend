<?php

namespace Tests\Unit;

use App\Tax\Corporate\CorporateCalculator;
use App\Tax\Corporate\CorporateDefaults;
use App\Tax\Exempt\ExemptCalculator;
use PHPUnit\Framework\TestCase;

/** AOP / BOI / AJP / local authority on ITR-5 and trusts / political parties on ITR-7. */
class EntityKindsTest extends TestCase
{
    private array $CR;
    private array $IR;

    protected function setUp(): void
    {
        $this->CR = (require __DIR__ . '/../../config/corporate_tax_rules.php')['years'][2025];
        $this->IR = (require __DIR__ . '/../../config/tax_rules.php')['years'][2025];
    }

    private function b(string $kind, array $over = []): array
    {
        $b = CorporateDefaults::normalise(null, $kind, ['name' => 'Test', 'pan' => 'AAAAA1234A', 'dob' => '2010-01-01']);
        return array_replace_recursive($b, $over);
    }

    private function ctx(string $kind): array
    {
        return ['kind' => $kind, 'fy_start' => 2025, 'due_date' => '2026-10-31', 'filing_date' => '2026-10-15'];
    }

    private function run(string $kind, array $over): array
    {
        return CorporateCalculator::compute($this->b($kind, $over), $this->CR, $this->IR, $this->ctx($kind));
    }

    public function test_aop_new_regime_slab_tax(): void
    {
        $r = $this->run('aop', ['pl' => ['revenue' => 3000000, 'otherExpenses' => 1000000]]);
        $this->assertSame(2000000, (int) $r['total_income']);
        $this->assertSame(200000, (int) $r['normal']['tax']);      // 0-4L nil, 5/10/15/20% to 20L
    }

    public function test_aop_indeterminate_shares_taxed_at_mmr(): void
    {
        $r = $this->run('aop', ['profile' => ['sharesDeterminate' => false], 'pl' => ['revenue' => 3000000, 'otherExpenses' => 1000000]]);
        $this->assertSame(600000, (int) $r['normal']['tax']);      // 30% of 20 L (167B(1))
    }

    public function test_local_authority_flat_30(): void
    {
        $r = $this->run('local', ['pl' => ['revenue' => 3000000, 'otherExpenses' => 1000000]]);
        $this->assertSame(600000, (int) $r['normal']['tax']);
    }

    public function test_itr_form_by_kind(): void
    {
        $this->assertSame('ITR-5', CorporateDefaults::itrForm('aop', $this->b('aop')));
        $this->assertSame('ITR-7', CorporateDefaults::itrForm('trust', $this->b('trust', ['profile' => ['exemption' => 'sec11']])));
        $this->assertSame('ITR-5', CorporateDefaults::itrForm('local', $this->b('local')));
    }

    public function test_trust_85_percent_met_gives_nil_income(): void
    {
        $b = $this->b('trust', ['profile' => ['exemption' => 'sec11'],
            'exempt' => ['receipts' => ['voluntary' => 1000000], 'application' => ['revenue' => 900000]]]);
        $r = ExemptCalculator::compute($b, $this->CR, $this->IR, $this->ctx('trust'));
        $this->assertSame(0, (int) $r['total_income']);
    }

    public function test_trust_shortfall_taxed_at_30(): void
    {
        $b = $this->b('trust', ['profile' => ['exemption' => 'sec11'],
            'exempt' => ['receipts' => ['voluntary' => 1000000], 'application' => ['revenue' => 700000]]]);
        $r = ExemptCalculator::compute($b, $this->CR, $this->IR, $this->ctx('trust'));
        $this->assertSame(150000, (int) $r['total_income']);       // 8.5 L required − 7 L applied
        $this->assertSame(45000, (int) $r['normal']['tax']);
    }

    public function test_political_party_exempt_only_when_compliant(): void
    {
        $ok = ['booksMaintained' => true, 'audited' => true, 'contributionReportFiled' => true, 'cashDonationsAbove2000' => 0];
        $b = $this->b('aop', ['profile' => ['exemption' => 'sec13A'], 'exempt' => ['receipts' => ['voluntary' => 5000000], 'party' => $ok]]);
        $this->assertSame(0, (int) ExemptCalculator::compute($b, $this->CR, $this->IR, $this->ctx('aop'))['total_income']);
        $b['exempt']['party']['audited'] = false;
        $this->assertSame(5000000, (int) ExemptCalculator::compute($b, $this->CR, $this->IR, $this->ctx('aop'))['total_income']);
    }
}
