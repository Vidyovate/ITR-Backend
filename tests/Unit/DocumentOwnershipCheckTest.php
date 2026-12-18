<?php

namespace Tests\Unit;

use App\Services\Extraction\DocumentOwnershipCheck as C;
use PHPUnit\Framework\TestCase;

class DocumentOwnershipCheckTest extends TestCase
{
    private const PAN = 'FENPS8580D';
    private const NAME = 'Abhishek Kumar Singh';

    private function ok(string $type, string $text, int $fy = 2025): bool
    {
        return C::check($type, $text, self::PAN, self::NAME, $fy)['ok'];
    }

    public function test_own_form16_for_the_right_year_is_accepted(): void
    {
        $this->assertTrue($this->ok('form16', "PAN of the Deductor AABCA1234F\nPAN of the Employee FENPS8580D ABHISHEK KUMAR SINGH\nAssessment Year 2026-27 Period 01-Apr-2025 to 31-Mar-2026"));
        $this->assertTrue($this->ok('ais', "pan: FENPS8580D\nfinancialYear: 2025-26"));
        $this->assertTrue($this->ok('form26as', 'PAN FENPS8580D Tax Year 2026-27 Abhishek', 2026));
    }

    public function test_another_persons_document_is_rejected(): void
    {
        $this->assertFalse($this->ok('form16', 'PAN of the Employee BXKPR1234Q RAHUL SINGH Assessment Year 2026-27'));
        $this->assertFalse($this->ok('bank', 'Interest certificate RAHUL VERMA PAN AXXPV9999Z FY 2025-26'));
        $this->assertFalse($this->ok('form26as', 'scanned text without identity Financial Year 2025-26'));
    }

    public function test_document_of_another_year_is_rejected(): void
    {
        $this->assertFalse($this->ok('form16', 'PAN FENPS8580D ABHISHEK Assessment Year 2025-26'));
        $this->assertFalse($this->ok('ais', "pan: FENPS8580D\nfinancialYear: 2024-25"));
        $this->assertFalse($this->ok('salaryslip', 'Payslip for the month of March 2025 Employee Abhishek Singh'));
        $this->assertTrue($this->ok('salaryslip', 'Payslip for the month of March 2026 Employee A K SINGH, date of joining 12 Jan 2019'));
    }

    public function test_family_and_third_party_pans_are_allowed_where_normal(): void
    {
        $this->assertTrue($this->ok('rent', 'Received from Abhishek Kumar Singh, landlord PAN ABCPD1234E, April 2025'));
        $this->assertTrue($this->ok('health', 'Premium receipt, insured Ramesh Singh PAN AAAPS1111K, FY 2025-26'));
        $this->assertTrue($this->ok('inv80c', 'PPF statement Sunita Devi FY 2025-26'));
    }
}
