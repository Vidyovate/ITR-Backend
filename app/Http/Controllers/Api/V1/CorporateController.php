<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Filing;
use App\Services\CorporateService;
use App\Services\FilingService;
use App\Support\Bi;
use App\Tax\Corporate\CorporateDefaults;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Company (ITR-6) and firm / LLP (ITR-5) return data.
 *   GET  /filings/{id}/business            → all data + live computation
 *   PUT  /filings/{id}/business/{section}  → save one section (profile, pl, bs, adjustments, depreciation,
 *                                            partners, other, losses, deductions, mat, taxes, shareholders, directors)
 *   GET  /filings/{id}/business/tax        → full working (normal / MAT or AMT / 115BAA comparison)
 */
class CorporateController extends Controller
{
    /** section → step it belongs to (for step locking) */
    private const SECTIONS = [
        'profile' => 1, 'shareholders' => 1, 'directors' => 1,
        'pl' => 3, 'bs' => 3,
        'adjustments' => 4, 'depreciation' => 4, 'partners' => 4,
        'other' => 5, 'losses' => 5, 'deductions' => 5, 'mat' => 5,
        'taxes' => 6,
    ];

    public function __construct(private FilingService $filings, private CorporateService $corp)
    {
    }

    private function corporate(Request $request, Filing $filing): Filing
    {
        $this->own($request, $filing);
        abort_unless($filing->isCorporate(), 409, 'This return is not a company / firm return.');

        return $filing;
    }

    private function payload(Filing $filing): array
    {
        $b = $this->corp->data($filing);
        $res = $this->corp->compute($filing, null, $b);
        $rules = $this->corp->rules((int) $filing->tax_year);

        return [
            'kind' => $filing->kind,
            'itr_form' => CorporateDefaults::itrForm($filing->kind),
            'business' => $b,
            'field_sources' => $filing->field_sources ?? (object) [],
            'result' => $res,
            'compare_115BAA' => ($baa = $this->corp->compare115BAA($filing, $b)) ? CorporateService::summary($baa) : null,
            'meta' => [
                'depreciation_blocks' => collect($rules['depreciation_blocks'])->map(fn ($d, $k) => ['key' => $k, 'rate' => $d['rate'], 'group' => $d['group'], 'label' => $d['label'], 'additional' => $d['additional']])->values(),
                'deductions' => collect($rules['deductions'])->filter(fn ($d) => $d[$filing->kind] ?? false)->keys()->values(),
                'due_date' => $this->corp->dueDate($filing, $b),
                // depreciation allowable as per the tax audit report (3CD clause 18), to check the blocks against
                'depreciation_3cd' => (function () use ($filing) {
                    $ta = $filing->aggregatedDocs()['taxaudit'] ?? null;

                    return in_array($ta['status'] ?? null, ['extracted', 'confirmed'], true) ? (float) ($ta['data']['taxDepreciation'] ?? 0) : 0;
                })(),
                'steps' => collect(CorporateDefaults::STEPS)->map(fn ($k, $n) => ['step' => $n, 'key' => $k, 'name' => CorporateDefaults::STEP_NAMES[$k]])->values(),
            ],
        ];
    }

    public function show(Request $request, Filing $filing)
    {
        $filing = $this->corporate($request, $filing);

        return $this->ok($this->payload($filing));
    }

    public function tax(Request $request, Filing $filing)
    {
        $filing = $this->corporate($request, $filing);
        $b = $this->corp->data($filing);
        $res = $this->corp->compute($filing, null, $b);
        $baa = $this->corp->compare115BAA($filing, $b);

        return $this->ok([
            'result' => $res,
            'compare_115BAA' => $baa ? ['result' => $baa, 'saving' => max(0, $res['tax_liability'] - $baa['tax_liability'])] : null,
            'due_date' => $this->corp->dueDate($filing, $b),
        ]);
    }

    public function update(Request $request, Filing $filing, string $section)
    {
        $filing = $this->corporate($request, $filing);
        abort_unless(isset(self::SECTIONS[$section]), 404, 'Unknown section.');
        $this->filings->ensureUnlocked($filing, self::SECTIONS[$section]);
        $b = $this->corp->data($filing);
        $data = $this->validated($request, $section, $filing);

        if ($section === 'profile') {
            $data['pan'] = strtoupper((string) $request->user()->pan);   // the return is always for the account PAN
            if (isset($data['regime']) && $filing->kind !== 'company') {
                $data['regime'] = 'normal';
            }
            $b['profile'] = array_replace_recursive($b['profile'], $data);
        } elseif (in_array($section, ['partners', 'shareholders', 'directors'], true)) {
            $b[$section] = array_values($data['items'] ?? []);
        } elseif ($section === 'depreciation') {
            $b['depreciation']['blocks'] = array_values($data['blocks'] ?? []);
        } elseif ($section === 'other') {
            if (array_key_exists('hp', $data)) {
                $b['other']['hp'] = array_values($data['hp'] ?? []);
                unset($data['hp']);
            }
            $b['other'] = array_replace_recursive($b['other'], $data);
        } elseif (in_array($section, ['losses', 'deductions', 'taxes'], true)) {
            foreach ($data as $k => $v) {
                $b[$section][$k] = is_array($v) && array_is_list($v) ? array_values($v) : $v;
            }
        } else {
            $b[$section] = array_replace($b[$section], $data);
        }

        // what the user changed is now theirs, not the document's
        $owned = (array) ($filing->field_sources ?? []);
        foreach (array_keys($owned) as $path) {
            if (str_starts_with($path, $section . '.') && self::touched($data, substr($path, strlen($section) + 1))) {
                unset($owned[$path]);
            }
        }
        $filing->field_sources = $owned;
        $filing->business = $b;
        $filing->save();
        $filing = $this->filings->refresh($filing);
        $filing->log('business_updated', ['section' => $section]);

        return $this->ok($this->payload($filing), Bi::t('Saved.', 'सेव हो गया।'));
    }

    private static function touched(array $data, string $path): bool
    {
        foreach (explode('.', $path) as $k) {
            if (!is_array($data) || !array_key_exists($k, $data)) {
                return false;
            }
            $data = $data[$k];
        }

        return true;
    }

    private function validated(Request $request, string $section, Filing $filing): array
    {
        $money = ['nullable', 'numeric', 'min:0', 'max:99999999999999'];
        $signed = ['nullable', 'numeric', 'min:-99999999999999', 'max:99999999999999'];
        $text = fn (int $max = 125) => ['nullable', 'string', 'max:' . $max];
        $date = ['nullable', 'date', 'after:1900-01-01'];
        $blocks = array_keys($this->corp->rules((int) $filing->tax_year)['depreciation_blocks']);
        $fy = (int) $filing->tax_year;
        $ay = ['required', 'integer', 'min:' . ($fy - 20), 'max:' . ($fy + 1)];

        $rules = match ($section) {
            'profile' => [
                'name' => ['sometimes', 'string', 'min:2', 'max:125'],
                'registrationNo' => ['nullable', 'string', 'max:30', 'regex:/^[A-Za-z0-9\-]*$/'],
                'entityType' => ['sometimes', Rule::in($filing->kind === 'firm' ? ['firm', 'llp'] : ['private', 'public'])],
                'incorporationDate' => $date, 'commencementDate' => $date,
                'email' => ['nullable', 'email', 'max:190'], 'mobile' => ['nullable', 'regex:/^[6-9][0-9]{9}$/'],
                'flatNo' => $text(), 'address' => $text(), 'locality' => $text(), 'city' => $text(60), 'state' => $text(60),
                'pincode' => ['nullable', 'regex:/^[1-9][0-9]{5}$/'],
                'domestic' => ['sometimes', 'boolean'], 'natureOfBusiness' => $text(200), 'manufacturing' => ['sometimes', 'boolean'],
                'regime' => ['sometimes', Rule::in(['normal', '115BAA', '115BAB', '115BA'])], 'regimeOptedEarlier' => ['sometimes', 'boolean'],
                'regimeFormAck' => $text(30), 'regimeFormDate' => $date,
                'turnoverAbove400cr' => ['sometimes', 'boolean'], 'babNonManufacturingIncome' => $money,
                'unlisted' => ['sometimes', 'boolean'], 'startupDpiit' => ['sometimes', 'boolean'], 'startupNo' => $text(40),
                'msme' => ['sometimes', 'boolean'], 'msmeNo' => $text(40),
                'audit' => ['sometimes', 'array'], 'audit.liable' => ['sometimes', 'boolean'],
                'audit.auditorName' => $text(), 'audit.membershipNo' => $text(20), 'audit.firmName' => $text(), 'audit.firmRegNo' => $text(20),
                'audit.auditorPan' => ['nullable', 'regex:/^[A-Za-z]{5}[0-9]{4}[A-Za-z]$/'], 'audit.reportDate' => $date, 'audit.reportFiledDate' => $date,
                'audit.ackNo' => $text(30), 'audit.udin' => ['nullable', 'regex:/^[0-9A-Za-z]{18}$/'],
                'principalOfficer' => ['sometimes', 'array'], 'principalOfficer.name' => $text(), 'principalOfficer.pan' => ['nullable', 'regex:/^[A-Za-z]{5}[0-9]{4}[A-Za-z]$/'], 'principalOfficer.designation' => $text(40),
                'bank' => ['sometimes', 'array'], 'bank.bankName' => $text(), 'bank.accountNo' => ['nullable', 'regex:/^[0-9]{9,18}$/'],
                'bank.ifsc' => ['nullable', 'regex:/^[A-Za-z]{4}0[A-Za-z0-9]{6}$/'], 'bank.accountType' => ['nullable', Rule::in(['SB', 'CA', 'CC', 'OD', 'OTH'])],
            ],
            'pl' => array_fill_keys(['revenue', 'otherIncomeInterest', 'otherIncomeDividend', 'otherIncomeRent', 'otherIncomeExempt', 'otherIncomeBusiness', 'materials', 'purchases', 'employee', 'finance', 'depreciation', 'otherExpenses', 'partnerRemuneration', 'partnerInterest', 'taxCurrent'], $money)
                + array_fill_keys(['otherIncomeGains', 'inventoryChange', 'exceptional', 'taxDeferred'], $signed),
            'bs' => array_fill_keys(['shareCapital', 'ltBorrowings', 'stBorrowings', 'tradePayables', 'otherLiabilities', 'provisions', 'ppe', 'cwip', 'intangibles', 'investments', 'inventories', 'receivables', 'cash', 'loansAdvances', 'otherAssets'], $money)
                + ['reserves' => $signed],
            'adjustments' => array_fill_keys(array_keys(CorporateDefaults::empty($filing->kind)['adjustments']), $money),
            'depreciation' => [
                'blocks' => ['present', 'array', 'max:30'], 'blocks.*.key' => ['required', Rule::in($blocks)],
                'blocks.*.opening' => $money, 'blocks.*.add180' => $money, 'blocks.*.addLess180' => $money, 'blocks.*.sale' => $money,
                'blocks.*.newPm180' => $money, 'blocks.*.newPmLess180' => $money, 'blocks.*.additionalBf' => $money,
            ],
            'partners' => [
                'items' => ['present', 'array', 'max:100'], 'items.*.name' => ['required', 'string', 'min:2', 'max:125'],
                'items.*.pan' => ['nullable', 'regex:/^[A-Za-z]{5}[0-9]{4}[A-Za-z]$/'], 'items.*.share' => ['required', 'numeric', 'min:0', 'max:100'],
                'items.*.capital' => $money, 'items.*.interest' => $money, 'items.*.remuneration' => $money,
                'items.*.working' => ['sometimes', 'boolean'], 'items.*.authorised' => ['sometimes', 'boolean'],
            ],
            'shareholders' => [
                'items' => ['present', 'array', 'max:500'], 'items.*.name' => ['required', 'string', 'max:125'],
                'items.*.pan' => ['nullable', 'regex:/^[A-Za-z]{5}[0-9]{4}[A-Za-z]$/'], 'items.*.shares' => ['nullable', 'integer', 'min:0'],
                'items.*.percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            ],
            'directors' => [
                'items' => ['present', 'array', 'max:100'], 'items.*.name' => ['required', 'string', 'max:125'],
                'items.*.din' => ['nullable', 'regex:/^[0-9]{8}$/'], 'items.*.pan' => ['nullable', 'regex:/^[A-Za-z]{5}[0-9]{4}[A-Za-z]$/'],
                'items.*.designation' => $text(60),
            ],
            'other' => [
                'hp' => ['sometimes', 'array', 'max:50'], 'hp.*.address' => $text(200), 'hp.*.rent' => $money, 'hp.*.municipalTax' => $money, 'hp.*.interest' => $money,
                'cg' => ['sometimes', 'array'], 'cg.stcg111A' => $signed, 'cg.ltcg112A' => $signed, 'cg.ltcgOther' => $signed, 'cg.stcgOther' => $signed, 'cg.vda' => $money,
                'os' => ['sometimes', 'array'], 'os.interest' => $money, 'os.dividend' => $money, 'os.other' => $signed, 'os.winnings' => $money,
            ],
            'losses' => [
                'business' => ['sometimes', 'array', 'max:20'], 'business.*.ay' => $ay, 'business.*.amount' => $money,
                'houseProperty' => $money, 'unabsorbedDepreciation' => $money,
                'matCredit' => ['sometimes', 'array', 'max:20'], 'matCredit.*.ay' => $ay, 'matCredit.*.amount' => $money,
                'amtCredit' => ['sometimes', 'array', 'max:20'], 'amtCredit.*.ay' => $ay, 'amtCredit.*.amount' => $money,
            ],
            'deductions' => [
                'donations' => ['sometimes', 'array', 'max:50'], 'donations.*.name' => ['required', 'string', 'max:125'],
                'donations.*.pan' => ['nullable', 'regex:/^[A-Za-z]{5}[0-9]{4}[A-Za-z]$/'], 'donations.*.amount' => $money,
                'donations.*.pct' => ['nullable', Rule::in([50, 100, '50', '100'])], 'donations.*.limited' => ['sometimes', 'boolean'], 'donations.*.cash' => ['sometimes', 'boolean'],
                'd80GGB' => $money, 'd80GGC' => $money, 'd80IAC' => $money, 'additionalEmployeeCost' => $money, 'dividendDistributed' => $money,
            ],
            'mat' => array_fill_keys(array_keys(CorporateDefaults::empty('company')['mat']), $money),
            'taxes' => [
                'tds' => $money, 'tcs' => $money,
                'advance' => ['sometimes', 'array', 'max:50'], 'advance.*.date' => $date, 'advance.*.amount' => $money, 'advance.*.bsr' => ['nullable', 'regex:/^[0-9]{7}$/'], 'advance.*.challan' => ['nullable', 'regex:/^[0-9]{1,5}$/'],
                'selfAssessment' => ['sometimes', 'array', 'max:50'], 'selfAssessment.*.date' => $date, 'selfAssessment.*.amount' => $money, 'selfAssessment.*.bsr' => ['nullable', 'regex:/^[0-9]{7}$/'], 'selfAssessment.*.challan' => ['nullable', 'regex:/^[0-9]{1,5}$/'],
            ],
        };

        $v = $request->validate($rules, [
            'items.*.share.max' => 'A partner\'s share cannot be more than 100%.',
            '*.regex' => 'This value is not in the right format.',
        ]);
        // only the keys the rules know about are kept
        return self::onlyKnown($v, $rules);
    }

    private static function onlyKnown(array $v, array $rules): array
    {
        $top = array_unique(array_map(fn ($k) => explode('.', $k)[0], array_keys($rules)));

        return array_intersect_key($v, array_flip($top));
    }
}
