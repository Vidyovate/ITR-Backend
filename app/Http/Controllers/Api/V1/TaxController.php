<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Filing;
use App\Services\FilingService;
use App\Support\Bi;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Step 5: old vs new regime side by side, slab-wise working, 87A, surcharge, cess, interest. */
class TaxController extends Controller
{
    public function __construct(private FilingService $filings)
    {
    }

    public function show(Request $request, Filing $filing)
    {
        $this->own($request, $filing);
        $this->individualOnly($filing);
        $cmp = $this->filings->compare($filing, $this->dateOverride($request));
        $chosen = $this->filings->chosenRegime($filing, $cmp);
        $business = ($filing->answers['business'] ?? 'none') !== 'none';
        $notes = [];
        if ($business && $chosen === 'old') {
            $notes[] = Bi::t('Old regime with business income needs Form 10-IEA filed on the portal before the due date.', 'बिज़नेस आय के साथ पुरानी व्यवस्था के लिए अंतिम तारीख से पहले पोर्टल पर फॉर्म 10-IEA भरना ज़रूरी है।');
        }
        if ($cmp[$chosen]['interest']['advance_tax_applicable']) {
            $notes[] = Bi::t('Your tax after TDS is ₹10,000 or more, so advance tax applies (15 Jun 15%, 15 Sep 45%, 15 Dec 75%, 15 Mar 100%' . ($business ? '; presumptive 44AD/44ADA: 100% by 15 Mar' : '') . ').', 'TDS के बाद आपका टैक्स ₹10,000 या ज़्यादा है, इसलिए एडवांस टैक्स लागू है (15 जून 15%, 15 सितंबर 45%, 15 दिसंबर 75%, 15 मार्च 100%' . ($business ? '; प्रिज़म्प्टिव 44AD/44ADA: 15 मार्च तक 100%' : '') . ')।');
        }

        return $this->ok([
            'best' => $cmp['best'],
            'chosen' => $chosen,
            'auto' => !in_array($filing->regime_choice, ['new', 'old'], true),
            'saving' => $cmp['saving'],
            'new' => $cmp['new'],
            'old' => $cmp['old'],
            'notes' => $notes,
            'itr_form' => $filing->itr_form,
        ]);
    }

    /** Body: { regime: "new" | "old" | "auto" } — auto lets the AI pick the cheaper one. */
    public function setRegime(Request $request, Filing $filing)
    {
        $this->own($request, $filing);
        $this->individualOnly($filing);
        $this->filings->ensureUnlocked($filing, 5);
        $v = $request->validate(['regime' => ['required', Rule::in(['new', 'old', 'auto'])]]);
        $filing->regime_choice = $v['regime'] === 'auto' ? null : $v['regime'];
        $filing->save();
        $filing->log('regime_set', ['regime' => $v['regime']]);
        $this->filings->refresh($filing);

        return $this->show($request, $filing);
    }

    /** Try changes without saving: { income: {...}, deductions: {...}, filing_date } */
    public function whatIf(Request $request, Filing $filing)
    {
        $this->own($request, $filing);
        $this->individualOnly($filing);
        $v = $request->validate([
            'income' => ['sometimes', 'array'],
            'deductions' => ['sometimes', 'array'],
            'personal' => ['sometimes', 'array'],
            'filing_date' => ['sometimes', 'date'],
        ]);
        $now = $this->filings->compare($filing);
        $sim = $this->filings->compare($filing, array_filter(['income' => $v['income'] ?? null, 'deductions' => $v['deductions'] ?? null, 'personal' => $v['personal'] ?? null, 'filing_date' => $v['filing_date'] ?? null]));
        $pick = fn ($c) => ['best' => $c['best'], 'new' => FilingService::summary($c['new']), 'old' => FilingService::summary($c['old'])];

        return $this->ok(['current' => $pick($now), 'what_if' => $pick($sim), 'difference' => [
            'new' => $sim['new']['net_tax_liability'] - $now['new']['net_tax_liability'],
            'old' => $sim['old']['net_tax_liability'] - $now['old']['net_tax_liability'],
        ]]);
    }

    private function dateOverride(Request $request): array
    {
        return $request->filled('filing_date') && strtotime((string) $request->query('filing_date')) ? ['filing_date' => date('Y-m-d', strtotime((string) $request->query('filing_date')))] : [];
    }
}
