<?php

namespace Tests\Feature;

use App\Mail\OtpMail;
use Illuminate\Support\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Company (ITR-6) and firm (ITR-5) accounts: registration by PAN, the 8-step flow and export. */
class CorporateFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-15 10:00:00');   // before the audit due date (21 Nov 2026)
    }

    private function register(array $data): array
    {
        Mail::fake();
        $this->postJson('/api/v1/auth/register', $data + ['password' => 'secret123', 'password_confirmation' => 'secret123'])->assertCreated();
        $code = null;
        Mail::assertSent(OtpMail::class, function (OtpMail $m) use (&$code) {
            $code = $m->code;

            return true;
        });

        return $this->postJson('/api/v1/auth/verify-email', ['email' => $data['email'], 'otp' => $code])->assertOk()->json('data');
    }

    public function test_unsupported_pan_type_is_rejected(): void
    {
        $this->postJson('/api/v1/auth/register', [
            'name' => 'Some Department', 'email' => 't@example.com', 'mobile' => '9812345670', 'pan' => 'AAAGS1234K',
            'dob' => '2010-01-01', 'password' => 'secret123', 'password_confirmation' => 'secret123',
        ])->assertStatus(422)->assertJsonValidationErrors('pan');
    }

    public function test_company_flow_itr6(): void
    {
        $reg = $this->register([
            'name' => 'Alpha Tech Pvt. Ltd.', 'email' => 'cfo@alpha.example.com', 'mobile' => '9812345671', 'pan' => 'AABCA1234F',
            'dob' => '2015-04-01', 'registration_no' => 'U72200KA2015PTC123456',
        ]);
        $h = ['Authorization' => 'Bearer ' . $reg['token']];
        $id = $reg['filing_id'];

        $this->getJson('/api/v1/auth/me', $h)->assertJsonPath('data.kind', 'company');
        $this->getJson("/api/v1/filings/$id", $h)->assertJsonPath('data.kind', 'company')->assertJsonPath('data.itr_form', 'ITR-6')->assertJsonCount(8, 'data.steps');
        // personal-filing endpoints are closed for a company
        $this->getJson("/api/v1/filings/$id/income", $h)->assertStatus(409);

        $this->putJson("/api/v1/filings/$id/business/profile", [
            'address' => 'MG Road', 'city' => 'Bengaluru', 'state' => 'Karnataka', 'pincode' => '560001', 'pan' => 'ZZZZZ9999Z',
            'bank' => ['accountNo' => '123456789012', 'ifsc' => 'HDFC0001234', 'bankName' => 'HDFC'],
            'principalOfficer' => ['name' => 'R Rao', 'pan' => 'ABCPR1234K', 'designation' => 'Director'],
            'audit' => ['liable' => true, 'reportDate' => '2026-09-20', 'ackNo' => '123456789012345', 'udin' => '26123456ABCDEF1234'],
        ], $h)->assertOk()->assertJsonPath('data.business.profile.pan', 'AABCA1234F');
        $this->postJson("/api/v1/filings/$id/steps/1/complete", [], $h)->assertOk();

        $this->postJson("/api/v1/filings/$id/documents/manual", ['type' => 'financials', 'data' => [
            'revenue' => 20000000, 'employee' => 6000000, 'materials' => 7000000, 'depreciation' => 800000, 'otherExpenses' => 2500000, 'taxCurrent' => 800000,
            'shareCapital' => 1000000, 'reserves' => 5000000, 'tradePayables' => 2000000, 'ppe' => 4000000, 'receivables' => 3000000, 'cash' => 1000000,
        ]], $h)->assertOk();
        $this->postJson("/api/v1/filings/$id/documents/manual", ['type' => 'taxaudit', 'data' => ['tdsDefaultExpense' => 0]], $h)->assertOk();
        $this->postJson("/api/v1/filings/$id/documents/manual", ['type' => 'form26as', 'data' => ['tdsOther' => 150000]], $h)->assertOk();
        $this->postJson("/api/v1/filings/$id/documents/manual", ['type' => 'ais', 'data' => ['savingsInterest' => 300000]], $h)->assertOk();
        // a personal document type is not offered to a company
        $this->postJson("/api/v1/filings/$id/documents/manual", ['type' => 'form16', 'data' => []], $h)->assertStatus(422);
        $this->postJson("/api/v1/filings/$id/steps/2/complete", [], $h)->assertOk();

        $this->getJson("/api/v1/filings/$id/business", $h)->assertOk()->assertJsonPath('data.business.pl.revenue', 20000000);
        $this->putJson("/api/v1/filings/$id/business/pl", ['otherIncomeInterest' => 300000], $h)->assertOk();
        $this->putJson("/api/v1/filings/$id/business/depreciation", ['blocks' => [['key' => 'pm15', 'opening' => 3000000, 'add180' => 500000], ['key' => 'pm40', 'opening' => 200000]]], $h)->assertOk();
        $this->putJson("/api/v1/filings/$id/business/taxes", ['tds' => 150000, 'selfAssessment' => [['date' => '2026-11-10', 'amount' => 941000, 'bsr' => '0510002', 'challan' => '12345']]], $h)->assertOk();

        foreach ([3, 4, 5, 6, 7] as $s) {
            $this->postJson("/api/v1/filings/$id/steps/$s/complete", [], $h)->assertOk();
        }
        $tax = $this->getJson("/api/v1/filings/$id/business/tax", $h)->assertOk()->json('data');
        $this->assertSame(4195000, $tax['result']['total_income']);
        $this->assertSame(1090700, $tax['result']['tax_liability']);

        $this->getJson("/api/v1/filings/$id/summary", $h)->assertOk()->assertJsonPath('data.itr_form', 'ITR-6');
        $exp = $this->getJson("/api/v1/filings/$id/export/json", $h)->assertOk()->json('data');
        $this->assertSame('ITR-6_AABCA1234F_AY2026.json', $exp['file_name']);
        $this->assertArrayHasKey('ITR6', $exp['itr_json']['ITR']);
        $this->get("/api/v1/filings/$id/export/pdf", $h)->assertOk();
    }

    public function test_firm_flow_itr5_partners(): void
    {
        $reg = $this->register([
            'name' => 'Sharma & Sons', 'email' => 'accounts@sharma.example.com', 'mobile' => '9812345672', 'pan' => 'AAAFS1234K', 'dob' => '2012-06-01',
        ]);
        $h = ['Authorization' => 'Bearer ' . $reg['token']];
        $id = $reg['filing_id'];
        $this->getJson("/api/v1/filings/$id", $h)->assertJsonPath('data.itr_form', 'ITR-5');

        // a firm cannot pick a company tax regime
        $this->putJson("/api/v1/filings/$id/business/profile", ['regime' => '115BAA', 'city' => 'Jaipur', 'state' => 'Rajasthan', 'pincode' => '302001', 'address' => 'MI Road'], $h)
            ->assertOk()->assertJsonPath('data.business.profile.regime', 'normal');
        $this->postJson("/api/v1/filings/$id/steps/1/complete", [], $h)->assertOk();
        $this->postJson("/api/v1/filings/$id/documents/manual", ['type' => 'financials', 'data' => ['revenue' => 20000000, 'employee' => 6000000, 'materials' => 7000000, 'depreciation' => 800000, 'otherExpenses' => 2500000]], $h)->assertOk();
        $this->postJson("/api/v1/filings/$id/documents/form26as/not-applicable", [], $h)->assertOk();
        $this->postJson("/api/v1/filings/$id/documents/ais/not-applicable", [], $h)->assertOk();
        $this->postJson("/api/v1/filings/$id/steps/2/complete", [], $h)->assertOk();
        $this->postJson("/api/v1/filings/$id/steps/3/complete", [], $h)->assertOk();

        $this->putJson("/api/v1/filings/$id/business/partners", ['items' => [['name' => 'X', 'share' => 120]]], $h)->assertStatus(422);
        $this->putJson("/api/v1/filings/$id/business/partners", ['items' => [
            ['name' => 'A Sharma', 'share' => 60, 'capital' => 2000000, 'interest' => 300000, 'remuneration' => 1200000],
            ['name' => 'B Sharma', 'share' => 40, 'remuneration' => 600000],
        ]], $h)->assertOk()->assertJsonPath('data.result.business.partners.interest_disallowed', 60000);
    }

    public function test_aop_flow_itr5_members_and_regime(): void
    {
        $reg = $this->register([
            'name' => 'Green Valley Society', 'email' => 'aop@example.com', 'mobile' => '9812345673', 'pan' => 'AAAAG1234K', 'dob' => '2014-01-01', 'registration_no' => 'S/1234/2014',
        ]);
        $h = ['Authorization' => 'Bearer ' . $reg['token']];
        $id = $reg['filing_id'];
        $this->getJson("/api/v1/filings/$id", $h)->assertJsonPath('data.kind', 'aop')->assertJsonPath('data.itr_form', 'ITR-5');

        // a company regime is coerced to the new regime for an AOP
        $this->putJson("/api/v1/filings/$id/business/profile", ['regime' => '115BAA'], $h)->assertOk()->assertJsonPath('data.business.profile.regime', 'new');
        $this->putJson("/api/v1/filings/$id/business/pl", ['revenue' => 3000000, 'otherExpenses' => 1000000], $h)->assertOk();
        $this->getJson("/api/v1/filings/$id/business/tax", $h)->assertOk()->assertJsonPath('data.result.normal.tax', 200000);

        $this->putJson("/api/v1/filings/$id/business/members", ['items' => [['name' => 'A', 'share' => 50]], 'sharesDeterminate' => false], $h)->assertOk();
        $this->getJson("/api/v1/filings/$id/business/tax", $h)->assertOk()->assertJsonPath('data.result.normal.tax', 600000);
    }

    public function test_trust_flow_itr7(): void
    {
        $reg = $this->register([
            'name' => 'Seva Charitable Trust', 'email' => 'trust@example.com', 'mobile' => '9812345674', 'pan' => 'AAATS1234K', 'dob' => '2005-01-01', 'registration_no' => 'TR-2005-77',
        ]);
        $h = ['Authorization' => 'Bearer ' . $reg['token']];
        $id = $reg['filing_id'];
        $this->getJson("/api/v1/filings/$id", $h)->assertJsonPath('data.kind', 'trust');

        $this->putJson("/api/v1/filings/$id/business/profile", ['exemption' => 'sec11', 'objects' => 'Education',
            'registration' => ['section' => '12AB', 'number' => 'AAATS1234KE20211', 'validFrom' => '2022-04-01', 'validTo' => '2027-03-31']], $h)->assertOk();
        $this->getJson("/api/v1/filings/$id", $h)->assertJsonPath('data.itr_form', 'ITR-7');

        $this->putJson("/api/v1/filings/$id/business/receipts", ['voluntary' => 1000000], $h)->assertOk();
        $this->putJson("/api/v1/filings/$id/business/application", ['revenue' => 700000], $h)->assertOk();
        $tax = $this->getJson("/api/v1/filings/$id/business/tax", $h)->assertOk()->json('data.result');
        $this->assertSame(150000, $tax['total_income']);           // 85% of 10 L = 8.5 L, applied 7 L

        $exp = $this->getJson("/api/v1/filings/$id/export/json", $h)->assertOk()->json('data');
        $this->assertArrayHasKey('ITR7', $exp['itr_json']['ITR']);
    }
}
