<?php

namespace Tests\Feature;

use App\Mail\OtpMail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class FilingFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_full_flow_with_manually_entered_documents(): void
    {
        Mail::fake();
        $this->postJson('/api/v1/auth/register', [
            'name' => 'Asha Verma', 'email' => 'asha@example.com', 'mobile' => '9812345678', 'pan' => 'ABCPV1234K',
            'dob' => '1992-03-15', 'password' => 'secret123', 'password_confirmation' => 'secret123',
        ])->assertCreated()->assertJsonPath('data.needs_verification', true)->assertJsonMissingPath('data.token');

        // cannot log in before the emailed code is confirmed
        $this->postJson('/api/v1/auth/login', ['login' => 'asha@example.com', 'password' => 'secret123'])
            ->assertStatus(403)->assertJsonPath('code', 'email_unverified');
        $code = null;
        Mail::assertSent(OtpMail::class, function (OtpMail $m) use (&$code) {
            $code = $m->code;

            return $m->purpose === 'verify';
        });
        $this->postJson('/api/v1/auth/verify-email', ['email' => 'asha@example.com', 'otp' => $code === '000000' ? '111111' : '000000'])->assertStatus(422);
        $reg = $this->postJson('/api/v1/auth/verify-email', ['email' => 'asha@example.com', 'otp' => $code])->assertOk()->json('data');
        $h = ['Authorization' => 'Bearer ' . $reg['token']];
        $id = $reg['filing_id'];

        $this->putJson("/api/v1/filings/$id/personal", [
            'address' => '5 Park Street', 'city' => 'Kolkata', 'state' => 'West Bengal', 'pincode' => '700016',
            'bank' => ['accountNo' => '123456789012', 'ifsc' => 'SBIN0001234', 'bankName' => 'SBI'],
        ], $h)->assertOk();
        $this->putJson("/api/v1/filings/$id/answers", [
            'salary' => true, 'houseProperty' => 'none', 'capitalGains' => false, 'business' => 'none',
            'foreignAssets' => false, 'director' => false, 'agri' => false, 'highIncome' => false,
        ], $h)->assertOk()->assertJsonPath('data.itr.type', 'ITR-1');

        // step 2 is locked until step 1 is complete
        $this->postJson("/api/v1/filings/$id/documents/manual", ['type' => 'ais', 'data' => ['salary' => 1450000]], $h)->assertStatus(423);
        $this->postJson("/api/v1/filings/$id/steps/1/complete", [], $h)->assertOk();

        // two Form 16s (job change) are added up
        $this->postJson("/api/v1/filings/$id/documents/manual", ['type' => 'form16', 'data' => ['employer' => 'A Ltd', 'tan' => 'BLRA12345E', 'grossSalary' => 900000, 'tds' => 40000]], $h)->assertOk();
        $this->postJson("/api/v1/filings/$id/documents/manual", ['type' => 'form16', 'data' => ['employer' => 'B Ltd', 'tan' => 'MUMB54321F', 'grossSalary' => 550000, 'tds' => 30000]], $h)->assertOk();
        $this->postJson("/api/v1/filings/$id/documents/manual", ['type' => 'form26as', 'data' => ['tdsSalary' => 70000]], $h)->assertOk();
        $this->postJson("/api/v1/filings/$id/documents/manual", ['type' => 'ais', 'data' => ['salary' => 1450000]], $h)->assertOk();
        $this->postJson("/api/v1/filings/$id/steps/2/complete", [], $h)->assertOk();

        $this->getJson("/api/v1/filings/$id/income", $h)->assertOk()
            ->assertJsonPath('data.income.salary.gross', 1450000)
            ->assertJsonCount(2, 'data.income.salary.employers');

        foreach ([3, 4, 5, 6] as $s) {
            $this->postJson("/api/v1/filings/$id/steps/$s/complete", [], $h)->assertOk();
        }
        $this->getJson("/api/v1/filings/$id/tax", $h)->assertOk()->assertJsonStructure(['data' => ['best', 'new', 'old']]);
        $this->getJson("/api/v1/filings/$id/summary", $h)->assertOk()->assertJsonPath('data.can_export', true);
        $this->getJson("/api/v1/filings/$id/export/json", $h)->assertOk()->assertJsonCount(2, 'data.itr_json.ITR.ITR1.TDSonSalaries.TDSonSalary');
        $this->postJson("/api/v1/filings/$id/chat", ['message' => 'Which regime is better for me?', 'step' => 'tax'], $h)->assertOk()->assertJsonStructure(['data' => ['reply' => ['en', 'hi'], 'text']]);
        $this->postJson("/api/v1/filings/$id/efile", [], $h)->assertStatus(423);

        // reading the return does not undo validation …
        $this->getJson("/api/v1/filings/$id", $h)->assertOk()->assertJsonPath('data.current_step', 7);
        $this->assertContains(6, $this->getJson("/api/v1/filings/$id", $h)->json('data.completed_steps'));
        // … but changing the figures re-opens validation and summary
        $this->postJson("/api/v1/filings/$id/documents/manual", ['type' => 'bank', 'data' => ['savings' => 5000]], $h)->assertOk();
        $f = $this->getJson("/api/v1/filings/$id", $h)->assertOk()->json('data');
        $this->assertNotContains(6, $f['completed_steps']);
        $this->assertNotContains(7, $f['completed_steps']);
        $this->assertSame(6, $f['current_step']);
        $this->postJson("/api/v1/filings/$id/steps/6/complete", [], $h)->assertOk();
        $this->assertContains(6, $this->getJson("/api/v1/filings/$id", $h)->json('data.completed_steps'));
    }

    public function test_huf_registers_on_the_personal_flow(): void
    {
        Mail::fake();
        $this->postJson('/api/v1/auth/register', [
            'name' => 'Ramesh Kumar HUF', 'email' => 'huf@example.com', 'mobile' => '9812345679', 'pan' => 'ABCHR1234K',
            'dob' => '1995-05-10', 'password' => 'secret123', 'password_confirmation' => 'secret123',
        ])->assertCreated();
        $code = null;
        Mail::assertSent(OtpMail::class, function (OtpMail $m) use (&$code) {
            $code = $m->code;

            return true;
        });
        $reg = $this->postJson('/api/v1/auth/verify-email', ['email' => 'huf@example.com', 'otp' => $code])->assertOk()->json('data');
        $h = ['Authorization' => 'Bearer ' . $reg['token']];
        $id = $reg['filing_id'];

        $this->getJson('/api/v1/auth/me', $h)->assertJsonPath('data.kind', 'huf');
        $f = $this->getJson("/api/v1/filings/$id", $h)->assertOk()->assertJsonPath('data.kind', 'huf')->json('data');
        $this->assertNotSame('ITR-1', $f['itr_form']);
        // the karta's PAN must be an individual PAN
        $this->putJson("/api/v1/filings/$id/personal", ['kartaName' => 'Ramesh Kumar', 'kartaPan' => 'ABCHR1234K'], $h)->assertStatus(422);
        $this->putJson("/api/v1/filings/$id/personal", ['kartaName' => 'Ramesh Kumar', 'kartaPan' => 'ABCPK1234L'], $h)->assertOk();
    }
}
