<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Filing;
use App\Services\FilingService;
use App\Support\Bi;
use App\Tax\Num;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Step 4: Chapter VI-A deductions with limits, regime applicability and "save more" hints. */
class DeductionController extends Controller
{
    private const MONEY = ['nullable', 'numeric', 'min:0', 'max:99999999999999'];

    public function __construct(private FilingService $filings)
    {
    }

    public function show(Request $request, Filing $filing)
    {
        $this->own($request, $filing);
        $this->individualOnly($filing);
        $cmp = $this->filings->compare($filing);
        $old = $cmp['old']['deduction_detail'];
        $new = $cmp['new']['deduction_detail'];
        $items = array_map(function ($i) use ($new) {
            $n = $new['by_section'][$i['section']] ?? null;

            return $i + ['allowed_old' => $i['eligible'], 'allowed_new' => $n['allowed'] ?? 0];
        }, $old['items']);

        return $this->ok([
            'deductions' => $filing->deductions,
            'field_sources' => $filing->field_sources ?? (object) [],
            'items' => $items,
            'total_old' => $cmp['old']['deductions'],
            'total_new' => $cmp['new']['deductions'],
            'hints' => $this->hints($filing, $cmp),
            'checks' => array_values(array_filter($filing->validation['checks'] ?? [], fn ($c) => $c['step'] === 4)),
        ]);
    }

    public function update(Request $request, Filing $filing)
    {
        $this->own($request, $filing);
        $this->individualOnly($filing);
        $this->filings->ensureUnlocked($filing, 4);
        $m = self::MONEY;
        $v = $request->validate([
            'epf' => $m, 'ppf' => $m, 'elss' => $m, 'lic' => $m, 'homeLoanPrincipal' => $m, 'tuitionFees' => $m,
            'nsc' => $m, 'ssy' => $m, 'fd5yr' => $m, 'other80C' => $m,
            'ccc80' => $m, 'ccd1' => $m, 'ccd1b' => $m, 'ccd2' => $m, 'cch80' => $m,
            'd80Self' => $m, 'd80Parents' => $m, 'd80PreventiveSelf' => ['nullable', 'numeric', 'min:0', 'max:5000'], 'd80PreventiveParents' => ['nullable', 'numeric', 'min:0', 'max:5000'],
            'parentsSenior' => ['sometimes', 'boolean'], 'spouseSenior' => ['sometimes', 'boolean'], 'd80PaidInCash' => ['sometimes', 'boolean'],
            'dd80' => ['sometimes', 'array'], 'dd80.amount' => $m, 'dd80.severe' => ['sometimes', 'boolean'],
            'u80' => ['sometimes', 'array'], 'u80.claim' => ['sometimes', 'boolean'], 'u80.severe' => ['sometimes', 'boolean'],
            'ddb80' => ['sometimes', 'array'], 'ddb80.amount' => $m, 'ddb80.senior' => ['sometimes', 'boolean'],
            'e80' => $m, 'ee80' => $m, 'eea80' => $m, 'eeb80' => $m, 'ggc80' => $m, 'gg80Rent' => $m,
            'donations80G' => ['sometimes', 'array', 'max:50'],
            'donations80G.*.amount' => ['required', 'numeric', 'min:1'],
            'donations80G.*.category' => ['required', Rule::in(['100_no_limit', '50_no_limit', '100_limit', '50_limit'])],
            'donations80G.*.mode' => ['nullable', Rule::in(['cash', 'other'])],
            'donations80G.*.name' => ['nullable', 'string', 'max:125'],
            'donations80G.*.pan' => ['nullable', 'regex:/^[A-Za-z]{5}[0-9]{4}[A-Za-z]$/'],
        ]);
        $ded = $filing->deductions ?? Filing::emptyDeductions();
        $sources = $filing->field_sources ?? [];
        foreach ($v as $k => $val) {
            $ded[$k] = is_array($val) && !array_is_list($val) && is_array($ded[$k] ?? null) ? array_merge($ded[$k], $val) : $val;
            unset($sources["d.$k"]);
        }
        $filing->deductions = $ded;
        $filing->field_sources = $sources;
        $filing->save();
        $filing = $this->filings->refresh($filing);

        return $this->show($request, $filing);
    }

    /** "Aur kitna tax bacha sakte ho" — head-room with the actual tax saving it would bring. */
    private function hints(Filing $filing, array $cmp): array
    {
        $unused = $cmp['old']['deduction_detail']['unused'] ?? [];
        $hints = [];
        $field = ['80C' => 'ppf', '80CCD(1B)' => 'ccd1b', '80D' => 'd80Self'];
        foreach ($unused as $sec => $room) {
            $sim = $this->filings->compare($filing, ['deductions' => [$field[$sec] => (float) (($filing->deductions[$field[$sec]] ?? 0)) + $room]]);
            $saving = max(0, $cmp['old']['net_tax_liability'] - $sim['old']['net_tax_liability']);
            $beatsNew = $sim['old']['net_tax_liability'] < $cmp['new']['net_tax_liability'];
            $hints[] = [
                'section' => $sec, 'room' => (int) $room, 'old_regime_saving' => (int) $saving, 'makes_old_cheaper' => $beatsNew,
                'text' => Bi::t(
                    "You can still claim " . Num::inr($room) . " under $sec. In the old regime this saves about " . Num::inr($saving) . '.' . ($cmp['best'] === 'new' && !$beatsNew ? ' But the new regime would still be cheaper for you.' : ''),
                    "$sec में आप अभी " . Num::inr($room) . ' और क्लेम कर सकते हैं। पुरानी व्यवस्था में इससे लगभग ' . Num::inr($saving) . ' बचेंगे।' . ($cmp['best'] === 'new' && !$beatsNew ? ' फिर भी आपके लिए नई व्यवस्था सस्ती रहेगी।' : '')
                ),
            ];
        }
        if (($filing->personal['employer_category'] ?? 'private') !== 'none' && (float) ($filing->deductions['ccd2'] ?? 0) <= 0 && (float) ($filing->income['salary']['gross'] ?? 0) > 0) {
            $hints[] = ['section' => '80CCD(2)', 'room' => null, 'old_regime_saving' => null, 'makes_old_cheaper' => null,
                'text' => Bi::t('Ask your employer to route part of your salary to NPS (80CCD(2)) — up to 14% of basic + DA is deductible even in the new regime.', 'अपने नियोक्ता से सैलरी का कुछ हिस्सा NPS (80CCD(2)) में डालने को कहें — नई व्यवस्था में भी बेसिक + DA का 14% तक कटौती योग्य है।')];
        }

        return $hints;
    }
}
