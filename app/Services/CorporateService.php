<?php

namespace App\Services;

use App\Models\Filing;
use App\Tax\Corporate\CorporateCalculator;
use App\Tax\Corporate\CorporateDefaults;
use App\Tax\Corporate\CorporateValidator;
use App\Tax\Documents\DocumentCatalog;
use App\Tax\Exempt\ExemptCalculator;
use App\Tax\Exempt\ExemptValidator;
use App\Tax\Num as N;
use App\Tax\TaxYears;
use DateTimeImmutable;

/**
 * Company (ITR-6) and firm / LLP (ITR-5) returns: recompute, step gating, auto-fill from
 * documents and the dashboard. FilingService hands corporate filings over to this class.
 */
class CorporateService
{
    public function years(): TaxYears
    {
        return new TaxYears(config('tax_rules.years'));
    }

    public function rules(int $fy): array
    {
        $all = config('corporate_tax_rules.years');

        return $all[$fy] ?? $all[max(array_keys($all))];
    }

    public function userData(Filing $filing): array
    {
        $u = $filing->user;

        return $u ? ['name' => $u->name, 'pan' => $u->pan, 'dob' => $u->dob?->format('Y-m-d'), 'email' => $u->email, 'mobile' => $u->mobile, 'cin' => $u->registration_no] : [];
    }

    /** Business data with every key present. */
    public function data(Filing $filing): array
    {
        return CorporateDefaults::normalise($filing->business, $filing->kind, $this->userData($filing));
    }

    /** ITR-5 / ITR-6 / ITR-7 for this filing (ITR-7 when exemption is claimed). */
    public function form(Filing $filing, ?array $b = null): string
    {
        return CorporateDefaults::itrForm((string) $filing->kind, $b ?? $this->data($filing));
    }

    public function auditCase(array $b, string $kind): bool
    {
        // companies and ITR-7 filers (trusts with Form 10B/10BB, political parties) are always audit cases
        return $kind === 'company' || !empty($b['profile']['audit']['liable']) || CorporateDefaults::itrForm($kind, $b) === 'ITR-7';
    }

    public function dueDate(Filing $filing, array $b): string
    {
        return $this->years()->dueDate((int) $filing->tax_year, CorporateDefaults::itrForm($filing->kind, $b), $this->auditCase($b, $filing->kind));
    }

    public function status(Filing $filing, array $b): string
    {
        $itr = $this->auditCase($b, $filing->kind) ? 'ITR-3' : 'ITR-1';

        return $this->years()->status((int) $filing->tax_year, now()->startOfDay()->toDateTimeImmutable(), $itr, $this->auditCase($b, $filing->kind));
    }

    public function filingDate(Filing $filing): string
    {
        return $filing->planned_filing_date?->format('Y-m-d') ?? (now()->startOfDay()->toDateTimeImmutable())->format('Y-m-d');
    }

    /** Full computation; $regime overrides the profile choice (e.g. to compare 115BAA). */
    public function compute(Filing $filing, ?string $regime = null, ?array $b = null): array
    {
        $b ??= $this->data($filing);
        $fy = (int) $filing->tax_year;
        $ctx = [
            'kind' => $filing->kind,
            'fy_start' => $fy,
            'due_date' => $this->dueDate($filing, $b),
            'filing_date' => $this->filingDate($filing),
            'regime' => $regime,
        ];
        if ($this->form($filing, $b) === 'ITR-7') {
            return ExemptCalculator::compute($b, $this->rules($fy), $this->years()->rules($fy), $ctx);
        }

        return CorporateCalculator::compute($b, $this->rules($fy), $this->years()->rules($fy), $ctx);
    }

    /** Tax under 115BAA for a domestic company that has not opted yet (to show the possible saving). */
    public function compare115BAA(Filing $filing, array $b): ?array
    {
        if ($filing->kind !== 'company' || !($b['profile']['domestic'] ?? true) || ($b['profile']['regime'] ?? 'normal') !== 'normal' || !empty($b['profile']['regimeOptedEarlier'])) {
            return null;
        }
        // 115BAA can be opted only in a return filed by the due date u/s 139(1) — no point comparing in a belated return
        if (in_array($this->status($filing, $b), ['belated', 'closed'], true)) {
            return null;
        }

        return $this->compute($filing, '115BAA', $b);
    }

    public function validate(Filing $filing, array $b, array $res): array
    {
        $info = $this->years()->info((int) $filing->tax_year);
        $validator = $this->form($filing, $b) === 'ITR-7' ? new ExemptValidator() : new CorporateValidator();

        return $validator->run($b, $res, [
            'fy_start' => (int) $filing->tax_year,
            'kind' => $filing->kind,
            'docs' => $filing->aggregatedDocs(),
            'status' => $this->status($filing, $b),
            'due_date' => $this->dueDate($filing, $b),
            'belated_date' => $info['belated_date'],
            'baa' => $this->compare115BAA($filing, $b),
        ]);
    }

    public static function summary(array $r): array
    {
        return [
            'regime' => $r['regime'],
            'gross_total_income' => $r['gross_total_income'],
            'deductions' => $r['deductions']['total'],
            'total_income' => $r['total_income'],
            'business_income' => $r['business']['income'],
            'normal_tax' => $r['normal']['total'],
            'alternate_tax' => $r['alternate']['total'] ?? 0,
            'alternate_type' => $r['alternate']['type'] ?? null,
            'alternate_applies' => (bool) ($r['alternate']['applicable'] ?? false),
            'surcharge' => $r['normal']['surcharge'],
            'cess' => $r['normal']['cess'],
            'net_tax_liability' => $r['net_tax_liability'],
            'interest' => $r['interest']['total_interest'],
            'fee_234f' => $r['fee_234f'],
            'taxes_paid' => $r['taxes_paid']['total'],
            'balance' => $r['balance'],
            'payable' => $r['payable'],
            'refund' => $r['refund'],
        ];
    }

    public function refresh(Filing $filing): Filing
    {
        $b = $this->data($filing);
        $res = $this->compute($filing, null, $b);
        $val = $this->validate($filing, $b, $res);
        $form = $this->form($filing, $b);

        // re-open validation (7) and summary (8) when anything changes after validation
        $inputHash = FilingService::inputHash($filing->engineData());
        $prev = (array) ($filing->computation ?? []);
        $validatedHash = $prev['validated_hash'] ?? null;
        $done = $filing->completed_steps ?? [];
        if (in_array(7, $done, true) && $filing->status !== 'filed') {
            if ($validatedHash === null) {
                $validatedHash = $inputHash;
            } elseif ($validatedHash !== $inputHash) {
                $filing->completed_steps = array_values(array_diff($done, [7, 8]));
                $filing->current_step = min((int) $filing->current_step, 7);
                $validatedHash = null;
                $filing->log('revalidation_needed');
            }
        }

        $filing->itr_form = $form;
        $filing->computation = [
            'input_hash' => $inputHash,
            'validated_hash' => $validatedHash,
            'itr' => ['type' => $form, 'name' => ['ITR-5' => 'ITR-5 (firms, LLPs, AOP, BOI, AJP, local authorities, trusts)', 'ITR-6' => 'ITR-6 (companies)', 'ITR-7' => 'ITR-7 (trusts, institutions, political parties)'][$form],
                'reasons' => [$form === 'ITR-7'
                    ? ['en' => 'Exemption claimed as a trust / institution / political party', 'hi' => 'ट्रस्ट / संस्था / राजनीतिक दल के रूप में छूट का दावा']
                    : ['en' => 'PAN of a ' . strtolower((\App\Tax\EntityKinds::LABELS[$filing->kind] ?? ['en' => 'company'])['en']), 'hi' => (\App\Tax\EntityKinds::LABELS[$filing->kind] ?? ['hi' => 'कंपनी'])['hi'] . ' का PAN']]],
            'best' => 'corp',
            'corp' => self::summary($res),
            'computed_at' => now()->toIso8601String(),
        ];
        $filing->validation = $val;
        $filing->health_score = $val['health_score'];
        if ($filing->status !== 'filed') {
            $filing->status = $val['can_proceed'] && in_array(7, $filing->completed_steps ?? [], true) ? 'ready' : ($filing->status === 'draft' ? 'draft' : 'in_progress');
        }
        $filing->save();

        return $filing;
    }

    public function completeStep(Filing $filing, int $step): array
    {
        if ($step === 2) {
            $this->autofill($filing);
        }
        $filing = $this->refresh($filing);
        $blocking = array_values(array_filter($filing->validation['checks'] ?? [], fn ($c) => $c['status'] === 'error'
            && ($step >= 7 ? true : ($c['step'] === $step && $c['id'] !== 'window'))));
        if ($blocking) {
            return [false, $blocking];
        }
        $filing->markStep($step);
        if ($step === 7) {
            $filing->status = 'ready';
            $comp = (array) $filing->computation;
            $comp['validated_hash'] = $comp['input_hash'] ?? FilingService::inputHash($filing->engineData());
            $filing->computation = $comp;
        }
        $filing->save();
        $filing->log('step_completed', ['step' => $step]);

        return [true, []];
    }

    // ------------------------------------------------------------------
    // Auto-fill from documents
    // ------------------------------------------------------------------

    /** document field → business path */
    private const MAP = [
        'financials' => [
            'revenue' => 'pl.revenue', 'materials' => 'pl.materials', 'purchases' => 'pl.purchases', 'inventoryChange' => 'pl.inventoryChange',
            'employee' => 'pl.employee', 'finance' => 'pl.finance', 'depreciation' => 'pl.depreciation', 'otherExpenses' => 'pl.otherExpenses',
            'interestIncome' => 'pl.otherIncomeInterest', 'dividendIncome' => 'pl.otherIncomeDividend', 'rentIncome' => 'pl.otherIncomeRent',
            'gainsIncome' => 'pl.otherIncomeGains', 'otherIncome' => 'pl.otherIncomeBusiness', 'taxCurrent' => 'pl.taxCurrent', 'taxDeferred' => 'pl.taxDeferred',
            'shareCapital' => 'bs.shareCapital', 'reserves' => 'bs.reserves', 'ltBorrowings' => 'bs.ltBorrowings', 'stBorrowings' => 'bs.stBorrowings',
            'tradePayables' => 'bs.tradePayables', 'otherLiabilities' => 'bs.otherLiabilities', 'provisions' => 'bs.provisions',
            'ppe' => 'bs.ppe', 'cwip' => 'bs.cwip', 'intangibles' => 'bs.intangibles', 'investments' => 'bs.investments', 'inventories' => 'bs.inventories',
            'receivables' => 'bs.receivables', 'cash' => 'bs.cash', 'loansAdvances' => 'bs.loansAdvances', 'otherAssets' => 'bs.otherAssets',
        ],
        'taxaudit' => [
            'tdsDefaultExpense' => 'adjustments.tdsDefaultExpense', 'cashPaymentsOverLimit' => 'adjustments.cashPaymentsOverLimit',
            'unpaid43B' => 'adjustments.unpaid43B', 'msmeInterest' => 'adjustments.msmeInterest', 'deemed41' => 'adjustments.deemed41',
            'auditDate' => 'profile.audit.reportDate', 'udin' => 'profile.audit.udin', 'ackNo' => 'profile.audit.ackNo',
        ],
        'prevreturn' => ['unabsorbedDepreciation' => 'losses.unabsorbedDepreciation'],
        'ais' => ['dividend' => 'other.os.dividend'],
    ];

    public function autofill(Filing $filing): array
    {
        $b = $this->data($filing);
        $docs = $filing->aggregatedDocs();
        $usable = fn (string $id) => in_array($docs[$id]['status'] ?? null, ['extracted', 'confirmed'], true) ? (array) ($docs[$id]['data'] ?? []) : null;
        $auto = [];
        foreach (self::MAP as $type => $fields) {
            if (!($data = $usable($type))) {
                continue;
            }
            foreach ($fields as $from => $path) {
                $v = $data[$from] ?? null;
                if ($v !== null && $v !== '' && $v !== 0 && $v !== 0.0) {
                    $auto[$path] = [$v, $type];
                }
            }
        }
        $itr7 = $this->form($filing, $b) === 'ITR-7';
        if ($d = $usable('ais')) {
            $int = N::n($d['savingsInterest'] ?? 0) + N::n($d['fdInterest'] ?? 0);
            if ($int > 0) {
                $auto[$itr7 ? 'exempt.receipts.interest' : 'other.os.interest'] = [$int, 'ais'];
            }
            if ($itr7 && N::n($d['dividend'] ?? 0) > 0) {
                $auto['exempt.receipts.dividend'] = [N::n($d['dividend']), 'ais'];
                unset($auto['other.os.dividend']);
            }
        }
        if ($itr7) {
            // ITR-7: receipts from the income & expenditure account, audit / registration / Form 10 details
            if ($d = $usable('financials')) {
                foreach (['rentIncome' => 'exempt.receipts.rent', 'gainsIncome' => 'exempt.receipts.capitalGains', 'otherIncome' => 'exempt.receipts.other'] as $from => $path) {
                    if (N::n($d[$from] ?? 0) != 0) {
                        $auto[$path] = [N::n($d[$from]), 'financials'];
                    }
                }
                if (N::n($d['interestIncome'] ?? 0) > 0 && !isset($auto['exempt.receipts.interest'])) {
                    $auto['exempt.receipts.interest'] = [N::n($d['interestIncome']), 'financials'];
                }
            }
            if ($d = $usable('form10b')) {
                foreach (['reportDate' => 'profile.audit.reportDate', 'udin' => 'profile.audit.udin', 'ackNo' => 'profile.audit.ackNo',
                    'corpusReceived' => 'exempt.receipts.corpus', 'anonymousDonations' => 'exempt.receipts.anonymous'] as $from => $path) {
                    if (($d[$from] ?? '') !== '' && ($d[$from] ?? 0) != 0) {
                        $auto[$path] = [$d[$from], 'form10b'];
                    }
                }
            }
            if ($d = $usable('registration')) {
                foreach (['number' => 'profile.registration.number', 'validFrom' => 'profile.registration.validFrom', 'validTo' => 'profile.registration.validTo'] as $from => $path) {
                    if (trim((string) ($d[$from] ?? '')) !== '') {
                        $auto[$path] = [$d[$from], 'registration'];
                    }
                }
            }
            if ($d = $usable('form10')) {
                $is9a = stripos((string) ($d['form'] ?? ''), '9') !== false;
                $base = $is9a ? 'exempt.deemed9A' : 'exempt.accumulation';
                if (N::n($d['amount'] ?? 0) > 0) {
                    $auto["$base.amount"] = [N::n($d['amount']), 'form10'];
                }
                if (!empty($d['filedDate'])) {
                    $auto[$base . ($is9a ? '.filedDate' : '.form10Date')] = [$d['filedDate'], 'form10'];
                }
                if (!empty($d['ackNo'])) {
                    $auto["$base.ackNo"] = [$d['ackNo'], 'form10'];
                }
            }
            // ITR-7 does not use the P&L / balance-sheet / other-heads blocks
            foreach (array_keys($auto) as $path) {
                if (preg_match('/^(other|adjustments|losses)\./', $path)) {
                    unset($auto[$path]);
                }
            }
        }
        if ($d = $usable('form26as')) {
            $tds = N::n($d['tdsSalary'] ?? 0) + N::n($d['tdsBank'] ?? 0) + N::n($d['tdsBusiness'] ?? 0) + N::n($d['tdsOther'] ?? 0);
            if ($tds > 0) {
                $auto['taxes.tds'] = [$tds, 'form26as'];
            }
            if (N::n($d['tcs'] ?? 0) > 0) {
                $auto['taxes.tcs'] = [N::n($d['tcs']), 'form26as'];
            }
        }

        $owned = (array) ($filing->field_sources ?? []);
        $src = [];
        foreach ($auto as $path => [$v, $type]) {
            $cur = N::get($b, $path);
            $empty = $cur === null || $cur === '' || (is_numeric($cur) && (float) $cur == 0);
            if ($empty || isset($owned[$path])) {           // never overwrite what the user typed
                self::set($b, $path, $v);
                $src[$path] = $type;
            }
        }
        // a field filled from a document that has since been removed goes back to empty
        foreach (array_diff_key($owned, $auto) as $path => $type) {
            $cur = N::get($b, $path);
            self::set($b, $path, is_numeric($cur) ? 0 : '');
        }
        // advance tax from 26AS only when no challans are entered
        if (($d = $usable('form26as')) && N::n($d['advanceTax'] ?? 0) > 0 && !$b['taxes']['advance']) {
            $b['taxes']['advance'] = [['date' => '', 'amount' => N::n($d['advanceTax']), 'bsr' => '', 'challan' => '']];
        }
        if (($d = $usable('prevreturn'))) {
            $ay = (int) $filing->tax_year;        // last year's return = AY of this FY start
            if (N::n($d['bfBusinessLoss'] ?? 0) > 0 && !$b['losses']['business']) {
                $b['losses']['business'] = [['ay' => $ay, 'amount' => N::n($d['bfBusinessLoss'])]];
            }
            if (N::n($d['matCredit'] ?? 0) > 0) {
                $key = $filing->kind === 'firm' ? 'amtCredit' : 'matCredit';
                if (!$b['losses'][$key]) {
                    $b['losses'][$key] = [['ay' => $ay, 'amount' => N::n($d['matCredit'])]];
                }
            }
        }
        $filing->business = $b;
        $filing->field_sources = $src;
        $filing->save();
        $filing->log('autofill', ['fields' => count($src)]);

        return $src;
    }

    private static function set(array &$a, string $path, mixed $v): void
    {
        $ref = &$a;
        foreach (explode('.', $path) as $k) {
            if (!is_array($ref)) {
                $ref = [];
            }
            $ref = &$ref[$k];
        }
        $ref = $v;
    }

    // ------------------------------------------------------------------
    // Dashboard
    // ------------------------------------------------------------------

    public function dashboard(Filing $filing): array
    {
        $years = $this->years();
        $info = $years->info((int) $filing->tax_year);
        $comp = $filing->computation ?? [];
        $val = $filing->validation ?? [];
        $r = $comp['corp'] ?? null;
        $status = $val['filing_status'] ?? $years->status((int) $filing->tax_year);
        $docs = $filing->documents()->get(['type', 'status']);
        $answers = $filing->docAnswers();
        $required = array_values(array_filter(DocumentCatalog::ids(), fn ($id) => DocumentCatalog::required($id, $answers)));
        $have = $docs->whereIn('status', ['extracted', 'confirmed', 'not_applicable'])->pluck('type')->unique()->values()->all();
        $completed = $filing->completed_steps ?? [];
        $steps = $filing->steps();

        return [
            'filing_id' => $filing->id,
            'kind' => $filing->kind,
            'tax_year' => $info + ['status' => $status, 'status_text' => TaxYears::statusText($status)],
            'progress' => [
                'current_step' => (int) $filing->current_step,
                'completed_steps' => $completed,
                'percent' => (int) round(count($completed) / count($steps) * 100),
                'steps' => collect($steps)->map(fn ($k, $n) => ['step' => $n, 'key' => $k, 'done' => in_array($n, $completed, true), 'unlocked' => !config('taxsaathi.enforce_step_order') || $n <= (int) $filing->current_step])->values(),
            ],
            'recommended_itr' => $comp['itr'] ?? null,
            'regime' => ['chosen' => $r['regime'] ?? 'normal', 'best' => null, 'saving' => 0, 'auto' => false],
            'tax' => $r,
            'refund' => $r['refund'] ?? 0,
            'payable' => $r['payable'] ?? 0,
            'health_score' => $filing->health_score,
            'errors' => $val['errors'] ?? 0,
            'warnings' => $val['warnings'] ?? 0,
            'documents' => ['required' => $required, 'available' => $have, 'missing' => array_values(array_diff($required, $have))],
            'due_date' => $val['due_date'] ?? null,
            'status' => $filing->status,
        ];
    }
}
