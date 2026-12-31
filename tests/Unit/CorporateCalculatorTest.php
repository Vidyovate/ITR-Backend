<?php

namespace Tests\Unit;

use App\Tax\Corporate\CorporateCalculator as C;
use App\Tax\Corporate\CorporateDefaults as D;
use App\Tax\Corporate\Depreciation;
use PHPUnit\Framework\TestCase;

/**
 * Company (ITR-6) and firm (ITR-5) engine. Expected values are worked by hand from the
 * AY 2026-27 utility formulas (Tax sheet B4 / H11 / E31, MAT, DPM, 40(b), 234A/B/C).
 */
class CorporateCalculatorTest extends TestCase
{
    private array $CR;
    private array $IR;

    protected function setUp(): void
    {
        $this->CR = (require __DIR__ . '/../../config/corporate_tax_rules.php')['years'][2025];
        $this->IR = (require __DIR__ . '/../../config/tax_rules.php')['years'][2025];
    }

    private function company(array $over = []): array
    {
        $b = D::normalise(null, 'company', ['name' => 'Alpha Tech Pvt Ltd', 'pan' => 'AABCA1234F']);
        $b['pl'] = array_replace($b['pl'], ['revenue' => 20000000, 'otherIncomeInterest' => 300000, 'employee' => 6000000, 'materials' => 7000000, 'depreciation' => 800000, 'otherExpenses' => 2500000, 'taxCurrent' => 800000]);
        $b['depreciation']['blocks'] = [['key' => 'pm15', 'opening' => 3000000, 'add180' => 500000], ['key' => 'pm40', 'opening' => 200000]];
        $b['other']['os']['interest'] = 300000;
        $b['taxes']['tds'] = 150000;

        return array_replace_recursive($b, $over);
    }

    private function run(array $b, string $kind = 'company', string $filing = '2026-11-15', ?string $regime = null): array
    {
        return C::compute($b, $this->CR, $this->IR, ['kind' => $kind, 'fy_start' => 2025, 'due_date' => '2026-11-21', 'filing_date' => $filing, 'regime' => $regime]);
    }

    public function test_depreciation_full_half_and_additional(): void
    {
        $d = Depreciation::compute([
            ['key' => 'pm15', 'opening' => 8000000, 'add180' => 1000000, 'addLess180' => 400000, 'sale' => 200000, 'newPm180' => 1000000, 'newPmLess180' => 400000],
            ['key' => 'f10', 'opening' => 400000, 'addLess180' => 50000],
        ], $this->CR, false, true);
        $pm = $d['blocks'][0];
        $this->assertSame(1320000, $pm['full']);          // 15% of (80L + 10L − 2L)
        $this->assertSame(30000, $pm['half']);            // 7.5% of 4L
        $this->assertSame(240000, $pm['additional']);     // 20% of 10L + 10% of 4L
        $this->assertSame(42500, $d['blocks'][1]['depreciation']);
        // no additional depreciation under 115BAA
        $this->assertSame(1350000, Depreciation::compute([['key' => 'pm15', 'opening' => 8000000, 'add180' => 1000000, 'addLess180' => 400000, 'sale' => 200000, 'newPm180' => 1000000]], $this->CR, true, true)['total']);
    }

    public function test_block_wiped_out_gives_stcg_u_s_50(): void
    {
        $d = Depreciation::compute([['key' => 'pm15', 'opening' => 100000, 'sale' => 160000]], $this->CR);
        $this->assertSame(60000, $d['stcg_50']);
        $this->assertSame(0, $d['total']);
    }

    public function test_domestic_company_25_percent_and_mat_lower(): void
    {
        $r = $this->run($this->company());
        $this->assertSame(4000000, $r['business']['pbt']);
        $this->assertSame(605000, $r['depreciation']['total']);
        $this->assertSame(3895000, $r['business']['income']);        // 40L − 3L interest + 8L book dep − 6.05L tax dep
        $this->assertSame(4195000, $r['total_income']);
        $this->assertSame(1048750, $r['normal']['tax']);             // 25%
        $this->assertSame(1090700, $r['normal']['total']);           // + 4% cess
        $this->assertSame(4000000, $r['alternate']['book_profit']);  // PAT 32L + tax 8L
        $this->assertSame(624000, $r['alternate']['total']);         // 15% + cess
        $this->assertFalse($r['alternate']['applicable']);
        $this->assertSame(1090700, $r['tax_liability']);
    }

    public function test_115BAA_22_percent_plus_10_percent_surcharge(): void
    {
        $r = $this->run($this->company(), 'company', '2026-11-15', '115BAA');
        $this->assertSame(922900, $r['normal']['tax']);
        $this->assertSame(92290, $r['normal']['surcharge']);
        $this->assertSame(1055798, $r['normal']['total']);
        $this->assertFalse($r['alternate']['applicable']);
        $this->assertSame(0, $r['alternate']['total']);
    }

    public function test_mat_applies_when_book_profit_is_high_and_credit_is_created(): void
    {
        // large exempt / deductible items make taxable income small while book profit stays high
        $b = $this->company(['adjustments' => ['otherDeductions' => 3500000]]);
        $r = $this->run($b);
        $this->assertTrue($r['alternate']['applicable']);
        $this->assertSame(624000, $r['tax_liability']);
        $this->assertSame(624000 - $r['normal']['total'], $r['alternate']['credit_created']);
    }

    public function test_mat_credit_used_when_normal_tax_is_higher(): void
    {
        $b = $this->company(['losses' => ['matCredit' => [['ay' => 2022, 'amount' => 300000], ['ay' => 2008, 'amount' => 999999]]]]);
        $r = $this->run($b);
        $this->assertSame(300000, $r['alternate']['credit_available']);   // AY 2007-08 credit is older than 15 years
        $this->assertSame(300000, $r['credit_used']);
        $this->assertSame(1090700 - 300000, $r['net_tax_liability']);
    }

    public function test_surcharge_marginal_relief_at_one_crore(): void
    {
        $b = $this->company();
        $b['depreciation']['blocks'] = [];
        $b['pl'] = array_replace($b['pl'], ['depreciation' => 0, 'otherIncomeInterest' => 0]);
        $b['other']['os']['interest'] = 0;
        $b['pl']['revenue'] = 25600000;      // PBT 1,01,00,000 (2.56 cr − 1.55 cr expenses)
        $r = $this->run($b);
        $this->assertSame(10100000, $r['total_income']);
        $this->assertSame(2525000, $r['normal']['tax']);
        $this->assertSame(75000, $r['normal']['surcharge']);          // 25,00,000 + 1,00,000 − 25,25,000
        $this->assertSame(101750, $r['normal']['marginal_relief']);
    }

    public function test_business_loss_and_brought_forward_set_off(): void
    {
        $b = $this->company(['losses' => ['business' => [['ay' => 2022, 'amount' => 1000000], ['ay' => 2016, 'amount' => 500000]], 'unabsorbedDepreciation' => 200000]]);
        $r = $this->run($b);
        $so = $r['set_off'];
        $this->assertSame(1000000, $so['brought_forward']['business_set_off']);   // AY 2015-16 loss has lapsed (8 years)
        $this->assertSame(500000, $so['brought_forward']['business'][0]['lapsed']);
        $this->assertSame(200000, $so['brought_forward']['unabsorbed_set_off']);
        $this->assertSame(4195000 - 1200000, $r['total_income']);
    }

    public function test_current_loss_is_not_carried_forward_when_belated(): void
    {
        $b = $this->company(['pl' => ['revenue' => 10000000]]);   // loss year
        $onTime = $this->run($b);
        $late = $this->run($b, 'company', '2026-12-20');
        $this->assertLessThan(0, $onTime['business']['income']);
        $this->assertGreaterThan(0, $onTime['set_off']['carry_forward']['business_current']);
        $this->assertSame(0, $late['set_off']['carry_forward']['business_current']);
        $this->assertGreaterThan(0, $late['set_off']['carry_forward']['lost_due_to_late']);
    }

    public function test_firm_partners_40b_and_30_percent(): void
    {
        $b = D::normalise(null, 'firm', ['name' => 'Sharma & Sons', 'pan' => 'AAAFS1234K']);
        $b['pl'] = array_replace($b['pl'], ['revenue' => 20000000, 'otherIncomeInterest' => 300000, 'employee' => 6000000, 'materials' => 7000000, 'depreciation' => 800000, 'otherExpenses' => 2500000, 'partnerRemuneration' => 1800000, 'partnerInterest' => 300000]);
        $b['depreciation']['blocks'] = [['key' => 'pm15', 'opening' => 3000000, 'add180' => 500000], ['key' => 'pm40', 'opening' => 200000]];
        $b['other']['os']['interest'] = 300000;
        $b['partners'] = [
            ['name' => 'A Sharma', 'share' => 60, 'capital' => 2000000, 'interest' => 300000, 'remuneration' => 1200000],
            ['name' => 'B Sharma', 'share' => 40, 'capital' => 0, 'interest' => 0, 'remuneration' => 600000],
        ];
        $r = $this->run($b, 'firm');
        $p = $r['business']['partners'];
        $this->assertSame(60000, $p['interest_disallowed']);         // 12% of 20L = 2.4L allowed out of 3L
        $this->assertSame(3655000, $p['book_profit']);
        $this->assertSame(2373000, $p['remuneration_limit']);         // 5.4L + 60% of 30.55L
        $this->assertSame(0, $p['remuneration_disallowed']);
        $this->assertSame(1855000, $r['business']['income']);
        $this->assertSame(672360, $r['normal']['total']);             // 30% of 21.55L + cess
        $this->assertFalse($r['alternate']['applicable']);
    }

    public function test_firm_remuneration_above_limit_is_added_back(): void
    {
        $r = C::partners([['name' => 'X', 'share' => 100, 'remuneration' => 900000]], $this->CR['firm'], -300000);
        // book profit = −3L + 9L = 6L → limit = max(3L, 90% of 6L) = 5.4L
        $this->assertSame(600000, $r['book_profit']);
        $this->assertSame(540000, $r['remuneration_limit']);
        $this->assertSame(360000, $r['remuneration_disallowed']);
    }

    public function test_firm_amt_when_80IAC_claimed(): void
    {
        $b = D::normalise(null, 'firm', ['name' => 'Start LLP', 'pan' => 'AAAFS1234K']);
        $b['pl'] = array_replace($b['pl'], ['revenue' => 5000000, 'otherExpenses' => 1000000]);
        $b['deductions']['d80IAC'] = 4000000;
        $r = $this->run($b, 'firm');
        $this->assertSame(0, $r['total_income']);
        $this->assertTrue($r['alternate']['applicable']);
        $this->assertSame(4000000, $r['alternate']['adjusted_total_income']);
        $this->assertSame(769600, $r['alternate']['total']);         // 18.5% of 40L + 4% cess
        $this->assertSame(769600, $r['tax_liability']);
    }

    public function test_kind_from_pan(): void
    {
        $this->assertSame('individual', D::kindFromPan('ABCPE1234F'));
        $this->assertSame('company', D::kindFromPan('AABCA1234F'));
        $this->assertSame('firm', D::kindFromPan('AAAFS1234K'));
        $this->assertSame('trust', D::kindFromPan('AAATS1234K'));
        $this->assertSame('huf', D::kindFromPan('AAAHS1234K'));
        $this->assertNull(D::kindFromPan('AAAGS1234K'));     // government — not supported
    }
}
