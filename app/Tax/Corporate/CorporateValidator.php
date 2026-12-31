<?php

namespace App\Tax\Corporate;

use App\Tax\Documents\DocumentCatalog;
use App\Tax\Num as N;

/**
 * Checks for a company / firm return. Same result shape as App\Tax\ReturnValidator so the
 * Validation screen, "Fix" and "Why?" work unchanged.
 */
class CorporateValidator
{
    public const STEPS = ['profile' => 1, 'documents' => 2, 'financials' => 3, 'business' => 4, 'other' => 5, 'tax' => 6, 'validation' => 7, 'summary' => 8];

    /** Notices the user cannot change from any step (no "Fix" button). */
    protected const NO_FIX = ['interest', 'window', 'mat', 'amt'];

    protected array $C = [];

    protected function add(string $id, string $status, string $step, array $title, array $detail, ?array $why = null, ?string $field = null): void
    {
        $this->C[] = [
            'id' => $id, 'status' => $status, 'blocking' => $status === 'error',
            'step' => self::STEPS[$step] ?? 7, 'step_key' => $step,
            'title' => $title, 'detail' => $detail, 'why' => $why,
            'fix' => $status === 'pass' || in_array($id, static::NO_FIX, true) ? null : ['step' => self::STEPS[$step] ?? 7, 'step_key' => $step, 'field' => $field],
        ];
    }

    protected static function b(string $en, string $hi): array
    {
        return ['en' => $en, 'hi' => $hi];
    }

    /**
     * @param array $b    business data (normalised)
     * @param array $res  CorporateCalculator::compute() for the chosen regime
     * @param array $ctx  kind, docs (aggregated by type), status (running|open|belated|closed), due_date, filing_date, baa (result under 115BAA or null)
     */
    public function run(array $b, array $res, array $ctx): array
    {
        $this->C = [];
        $b_ = fn (string $en, string $hi) => self::b($en, $hi);
        $inr = fn ($v) => N::inr((float) $v);
        $kind = $ctx['kind'];
        $p = (array) $b['profile'];
        $docs = (array) ($ctx['docs'] ?? []);
        $d = fn (string $id) => in_array($docs[$id]['status'] ?? null, ['extracted', 'confirmed'], true) ? (array) ($docs[$id]['data'] ?? []) : null;
        $firm = $kind === 'firm';
        $company = $kind === 'company';
        $person = CorporateCalculator::isPerson($kind);
        $llp = $firm && ($p['entityType'] ?? '') === 'llp';
        $kl = \App\Tax\EntityKinds::LABELS[$kind] ?? ['en' => 'entity', 'hi' => 'संस्था'];

        // ---------------- filing window ----------------
        $status = $ctx['status'];
        $due = $ctx['due_date'];
        match ($status) {
            'running' => $this->add('window', 'warn', 'tax', $b_('Year still running', 'वर्ष अभी चल रहा है'),
                $b_('This financial year has not ended yet. Figures are an estimate; the return can be filed after 31 March once the accounts are audited.', 'यह वित्त वर्ष अभी खत्म नहीं हुआ। आँकड़े अनुमान हैं; खाते ऑडिट होने के बाद 31 मार्च के बाद रिटर्न भरा जा सकेगा।')),
            'belated' => $this->add('window', 'warn', 'tax', $b_('Belated return', 'देरी से रिटर्न'),
                $b_("The due date ($due) has passed. A belated return u/s 139(4) can still be filed until {$ctx['belated_date']}. Late fee u/s 234F: " . $inr($res['fee_234f']) . '. A business loss of this year cannot be carried forward in a belated return.', "देय तिथि ($due) निकल चुकी है। धारा 139(4) में {$ctx['belated_date']} तक देरी से रिटर्न भरा जा सकता है। 234F लेट फीस: " . $inr($res['fee_234f']) . '। देरी से रिटर्न में इस साल का बिज़नेस घाटा आगे नहीं ले जा सकते।'),
                $b_('Section 80: losses (other than unabsorbed depreciation and house-property loss) can be carried forward only if the return is filed by the due date.', 'धारा 80: घाटा (अनएब्ज़ॉर्ब्ड डेप्रिसिएशन और हाउस प्रॉपर्टी घाटे को छोड़कर) तभी आगे जाता है जब रिटर्न देय तिथि तक भरा जाए।')),
            'closed' => $this->add('window', 'error', 'tax', $b_('Filing window closed', 'फाइलिंग की समय-सीमा खत्म'),
                $b_('The last date for a belated return has passed. Only an updated return (ITR-U u/s 139(8A)) is possible now — please consult your CA.', 'देरी से रिटर्न की आखिरी तारीख निकल चुकी है। अब केवल अपडेटेड रिटर्न (ITR-U, धारा 139(8A)) संभव है — कृपया अपने CA से संपर्क करें।')),
            default => $this->add('window', 'pass', 'tax', $b_('Within due date', 'देय तिथि के भीतर'), $b_("Due date: $due.", "देय तिथि: {$due}।")),
        };

        // ---------------- 1. profile ----------------
        $pan = strtoupper((string) ($p['pan'] ?? ''));
        $expected = \App\Tax\EntityKinds::letter($kind) ?? 'C';
        if (strlen($pan) !== 10 || $pan[3] !== $expected) {
            $this->add('pan', 'error', 'profile', $b_('PAN', 'PAN'), $b_('The PAN must belong to a ' . strtolower($kl['en']) . " (4th letter $expected).", 'PAN ' . $kl['hi'] . " (चौथा अक्षर $expected) का होना चाहिए।"), null, 'pan');
        } else {
            $this->add('pan', 'pass', 'profile', $b_('PAN', 'PAN'), $b_("PAN $pan is valid for a " . strtolower($kl['en']) . '.', "PAN $pan " . $kl['hi'] . ' के लिए सही है।'));
        }
        if ($kind === 'aop' && ($p['entityType'] ?? '') === 'cooperative') {
            $this->add('cooperative', 'error', 'profile', $b_('Co-operative society', 'सहकारी समिति'),
                $b_('Co-operative societies (sections 115BAD / 115BAE, 80P) are not supported yet. Please file with your CA.', 'सहकारी समितियाँ (धारा 115BAD / 115BAE, 80P) अभी समर्थित नहीं हैं। कृपया अपने CA से फाइल करें।'), null, 'entityType');
        }
        $missing = [];
        foreach (['name' => 'name', 'incorporationDate' => 'date of incorporation', 'address' => 'address', 'city' => 'city', 'state' => 'state', 'pincode' => 'PIN code', 'email' => 'email', 'mobile' => 'mobile'] as $k => $label) {
            if (trim((string) ($p[$k] ?? '')) === '') {
                $missing[] = $label;
            }
        }
        if ($missing) {
            $this->add('profile', 'error', 'profile', $b_('Business details', 'बिज़नेस विवरण'), $b_('Please fill: ' . implode(', ', $missing) . '.', 'कृपया भरें: ' . implode(', ', $missing) . '।'), null, 'profile');
        } else {
            $this->add('profile', 'pass', 'profile', $b_('Business details', 'बिज़नेस विवरण'), $b_('All basic details are filled.', 'सभी बुनियादी विवरण भरे हैं।'));
        }
        $reg = strtoupper(trim((string) ($p['registrationNo'] ?? '')));
        if ($company) {
            if (!preg_match('/^[LU][0-9]{5}[A-Z]{2}[0-9]{4}[A-Z]{3}[0-9]{6}$/', $reg)) {
                $this->add('cin', 'warn', 'profile', $b_('CIN', 'CIN'), $b_('Enter the 21-character Corporate Identity Number (CIN) issued by MCA, e.g. U72200KA2019PTC123456.', 'MCA से मिला 21 अक्षरों का CIN डालें, जैसे U72200KA2019PTC123456।'), null, 'registrationNo');
            }
        } elseif ($llp && !preg_match('/^[A-Z]{3}-[0-9]{4}$/', $reg)) {
            $this->add('llpin', 'warn', 'profile', $b_('LLPIN', 'LLPIN'), $b_('Enter the LLP Identification Number, e.g. AAB-1234.', 'LLP पहचान संख्या डालें, जैसे AAB-1234।'), null, 'registrationNo');
        }
        $bank = (array) ($p['bank'] ?? []);
        if (!preg_match('/^[0-9]{9,18}$/', (string) ($bank['accountNo'] ?? '')) || !preg_match('/^[A-Z]{4}0[A-Z0-9]{6}$/', strtoupper((string) ($bank['ifsc'] ?? '')))) {
            $this->add('bank', 'error', 'profile', $b_('Bank account', 'बैंक खाता'), $b_('Enter a valid bank account number and IFSC of the ' . strtolower($kl['en']) . ' — refunds go only to a pre-validated account.', 'सही बैंक खाता संख्या और IFSC डालें — रिफंड केवल प्री-वैलिडेटेड खाते में आता है।'), null, 'bank');
        } else {
            $this->add('bank', 'pass', 'profile', $b_('Bank account', 'बैंक खाता'), $b_('Refund account: ' . substr((string) $bank['accountNo'], -4) . ' (' . strtoupper((string) $bank['ifsc']) . ').', 'रिफंड खाता: ' . substr((string) $bank['accountNo'], -4) . ' (' . strtoupper((string) $bank['ifsc']) . ')।'));
        }
        if ($person) {
            // 167B: members and their shares
            $members = array_values(array_filter((array) ($p['members'] ?? []), 'is_array'));
            if (in_array($kind, ['aop', 'boi'], true)) {
                $shareTotal = array_sum(array_map(fn ($m) => (float) ($m['share'] ?? 0), $members));
                if (($p['sharesDeterminate'] ?? true) === false) {
                    $this->add('members', 'warn', 'profile', $b_('Members\' shares', 'सदस्यों के हिस्से'),
                        $b_('Shares of members are not fixed, so the whole income is taxed at the maximum marginal rate (section 167B(1)).', 'सदस्यों के हिस्से तय नहीं हैं, इसलिए पूरी आय पर अधिकतम सीमांत दर लगती है (धारा 167B(1))।'), null, 'members');
                } elseif (!$members) {
                    $this->add('members', 'error', 'profile', $b_('Members', 'सदस्य'), $b_('Add the members with their share of income.', 'सदस्य और आय में उनका हिस्सा जोड़ें।'), null, 'members');
                } elseif (abs($shareTotal - 100) > 0.01) {
                    $this->add('members', 'error', 'profile', $b_('Members\' shares', 'सदस्यों के हिस्से'), $b_("Members' shares add up to $shareTotal% — they must total 100%.", "सदस्यों का हिस्सा कुल $shareTotal% है — यह 100% होना चाहिए।"), null, 'members');
                } else {
                    $mmr = array_filter($members, fn ($m) => !empty($m['incomeAboveExemption']));
                    $this->add('members', $mmr ? 'warn' : 'pass', 'profile', $b_('Members\' shares', 'सदस्यों के हिस्से'),
                        $mmr ? $b_(count($mmr) . ' member(s) have their own income above the basic exemption limit, so their share of the income is taxed at the maximum marginal rate (section 167B(2)).', count($mmr) . ' सदस्य की अपनी आय मूल छूट सीमा से अधिक है, इसलिए उनके हिस्से की आय पर अधिकतम सीमांत दर लगती है (धारा 167B(2))।')
                            : $b_(count($members) . ' members, shares total 100%; income is taxed at slab rates.', count($members) . ' सदस्य, कुल हिस्सा 100%; आय पर स्लैब दरें लगती हैं।'));
                }
            }
            if ($kind === 'trust') {
                $this->add('trust_mmr', 'warn', 'tax', $b_('Trust not claiming exemption', 'छूट न लेने वाला ट्रस्ट'),
                    $b_('A trust that does not claim exemption u/s 11 / 10(23C) is taxed at the maximum marginal rate (section 164). If the beneficiaries and their shares are known and fixed, the tax may be lower — check with your CA.', 'धारा 11 / 10(23C) की छूट न लेने वाले ट्रस्ट पर अधिकतम सीमांत दर लगती है (धारा 164)। लाभार्थी और उनके हिस्से तय हों तो टैक्स कम हो सकता है — अपने CA से पूछें।'));
            }
        }
        if ($company) {
            $regime = (string) ($p['regime'] ?? 'normal');
            if (!empty($p['regimeOptedEarlier']) && $regime === 'normal') {
                $this->add('regime', 'error', 'profile', $b_('Section 115BAA option', '115BAA विकल्प'),
                    $b_('You said the company opted for 115BAA / 115BAB in an earlier year. That option cannot be withdrawn — select it again.', 'आपने बताया कि कंपनी ने पहले 115BAA / 115BAB चुना था। यह विकल्प वापस नहीं लिया जा सकता — उसे फिर से चुनें।'),
                    $b_('Section 115BAA(5): once exercised, the option applies to all later years and cannot be withdrawn.', 'धारा 115BAA(5): एक बार चुना गया विकल्प आगे के सभी वर्षों पर लागू रहता है और वापस नहीं लिया जा सकता।'), 'regime');
            } elseif ($regime !== 'normal' && empty($p['regimeOptedEarlier']) && in_array($status, ['belated', 'closed'], true)
                && (trim((string) ($p['regimeFormDate'] ?? '')) === '' || (string) $p['regimeFormDate'] > (string) $due)) {
                $this->add('regime', 'warn', 'profile', $b_("Section $regime in a belated return", "देरी से रिटर्न में धारा $regime"),
                    $b_("The $regime option has to be exercised (Form " . (['115BAA' => '10-IC', '115BAB' => '10-ID', '115BA' => '10-IB'][$regime] ?? '10-IC') . ") on or before the due date ($due). It cannot be chosen for the first time in a belated return unless the form was filed in time — otherwise use normal provisions.", "$regime विकल्प (फॉर्म " . (['115BAA' => '10-IC', '115BAB' => '10-ID', '115BA' => '10-IB'][$regime] ?? '10-IC') . ") देय तिथि ($due) तक चुनना होता है। फॉर्म समय पर न भरा हो तो देरी से रिटर्न में इसे पहली बार नहीं चुना जा सकता — तब सामान्य प्रावधान चुनें।"),
                    $b_('Section 115BAA(5) / 115BAB(7): the option must be exercised on or before the due date u/s 139(1).', 'धारा 115BAA(5) / 115BAB(7): विकल्प धारा 139(1) की देय तिथि तक चुनना ज़रूरी है।'), 'regime');
            } elseif ($regime !== 'normal' && empty($p['regimeOptedEarlier']) && trim((string) ($p['regimeFormAck'] ?? '')) === '') {
                $form = ['115BAA' => '10-IC', '115BAB' => '10-ID', '115BA' => '10-IB'][$regime] ?? '10-IC';
                $this->add('regime', 'warn', 'profile', $b_("Form $form", "फॉर्म $form"),
                    $b_("To be taxed u/s $regime for the first time, Form $form must be filed on or before the due date. Enter its acknowledgement number.", "पहली बार $regime में टैक्स के लिए फॉर्म $form देय तिथि तक भरना ज़रूरी है। उसकी पावती संख्या डालें।"), null, 'regimeFormAck');
            }
            if ($regime === '115BAB' && empty($p['manufacturing'])) {
                $this->add('regime115bab', 'warn', 'profile', $b_('Section 115BAB', '115BAB'), $b_('115BAB is only for new manufacturing companies (set up after 1 Oct 2019). Please check the choice.', '115BAB केवल नई मैन्युफैक्चरिंग कंपनियों (1 अक्टूबर 2019 के बाद) के लिए है। चुनाव जाँचें।'), null, 'regime');
            }
        }
        $audit = (array) ($p['audit'] ?? []);
        if (!empty($audit['liable'])) {
            if (trim((string) ($audit['reportDate'] ?? '')) === '' || trim((string) ($audit['ackNo'] ?? '')) === '') {
                $this->add('audit', 'warn', 'profile', $b_('Tax audit report', 'टैक्स ऑडिट रिपोर्ट'),
                    $b_('Enter the date and acknowledgement number of the tax audit report (Form 3CA/3CB-3CD). It must be filed on the portal before the return.', 'टैक्स ऑडिट रिपोर्ट (फॉर्म 3CA/3CB-3CD) की तारीख और पावती संख्या डालें। यह रिटर्न से पहले पोर्टल पर फाइल होनी चाहिए।'),
                    $b_('Section 44AB: if the audit report is not furnished, a penalty u/s 271B of up to ₹1.5 lakh can apply.', 'धारा 44AB: ऑडिट रिपोर्ट न देने पर 271B में ₹1.5 लाख तक जुर्माना लग सकता है।'), 'audit');
            } else {
                $this->add('audit', 'pass', 'profile', $b_('Tax audit report', 'टैक्स ऑडिट रिपोर्ट'), $b_('Audit report details are filled.', 'ऑडिट रिपोर्ट का विवरण भरा है।'));
            }
        }

        // ---------------- 2. documents ----------------
        $needed = [];
        foreach (DocumentCatalog::ids() as $id) {
            if (DocumentCatalog::required($id, ['_kind' => $kind, 'audit' => !empty($audit['liable']), '_itr' => 'ITR-' . ($company ? '6' : '5')]) && !in_array($docs[$id]['status'] ?? null, ['extracted', 'confirmed', 'not_applicable'], true)) {
                $needed[] = DocumentCatalog::get($id)['name'];
            }
        }
        if ($needed) {
            $this->add('docs_required', 'error', 'documents', $b_('Required documents', 'ज़रूरी दस्तावेज़'),
                $b_('Upload, type in, or mark "I don\'t have it" for: ' . implode(', ', array_column($needed, 'en')) . '.', 'अपलोड करें, खुद भरें या "मेरे पास नहीं है" चुनें: ' . implode(', ', array_column($needed, 'hi')) . '।'), null, 'documents');
        } else {
            $this->add('docs_required', 'pass', 'documents', $b_('Required documents', 'ज़रूरी दस्तावेज़'), $b_('All required documents are in.', 'सभी ज़रूरी दस्तावेज़ मौजूद हैं।'));
        }

        // ---------------- 3. financial statements ----------------
        $pl = (array) $b['pl'];
        $bs = (array) $b['bs'];
        $revenue = N::n($pl['revenue'] ?? 0);
        if ($revenue <= 0 && CorporateCalculator::otherIncome($pl) <= 0) {
            $this->add('revenue', 'warn', 'financials', $b_('Profit & loss', 'लाभ-हानि'), $b_('No revenue or other income is entered in the P&L.', 'P&L में कोई आय नहीं भरी गई।'), null, 'pl.revenue');
        }
        $liab = N::n($bs['shareCapital'] ?? 0) + N::n($bs['reserves'] ?? 0) + N::n($bs['ltBorrowings'] ?? 0) + N::n($bs['stBorrowings'] ?? 0) + N::n($bs['tradePayables'] ?? 0) + N::n($bs['otherLiabilities'] ?? 0) + N::n($bs['provisions'] ?? 0);
        $assets = 0;
        foreach (['ppe', 'cwip', 'intangibles', 'investments', 'inventories', 'receivables', 'cash', 'loansAdvances', 'otherAssets'] as $k) {
            $assets += N::n($bs[$k] ?? 0);
        }
        if ($liab + $assets <= 0) {
            $this->add('bs', 'error', 'financials', $b_('Balance sheet', 'बैलेंस शीट'), $b_('Enter the balance sheet (equity, liabilities and assets).', 'बैलेंस शीट भरें (पूँजी, देनदारियाँ और संपत्तियाँ)।'), null, 'bs');
        } elseif (abs($liab - $assets) > 1000) {
            $this->add('bs', 'error', 'financials', $b_('Balance sheet does not tally', 'बैलेंस शीट मेल नहीं खा रही'),
                $b_('Equity + liabilities = ' . $inr($liab) . ' but assets = ' . $inr($assets) . ' (difference ' . $inr(abs($liab - $assets)) . '). Check the figures against the audited accounts.', 'पूँजी + देनदारियाँ = ' . $inr($liab) . ' पर संपत्तियाँ = ' . $inr($assets) . ' (अंतर ' . $inr(abs($liab - $assets)) . ')। ऑडिटेड खातों से जाँचें।'), null, 'bs');
        } else {
            $this->add('bs', 'pass', 'financials', $b_('Balance sheet', 'बैलेंस शीट'), $b_('Balance sheet tallies at ' . $inr($assets) . '.', 'बैलेंस शीट ' . $inr($assets) . ' पर मेल खाती है।'));
        }
        if (($fin = $d('financials')) && N::n($fin['pbt'] ?? 0) != 0 && abs(N::n($fin['pbt']) - CorporateCalculator::pbt($pl)) > 1000) {
            $this->add('pbt_doc', 'warn', 'financials', $b_('Profit before tax', 'कर-पूर्व लाभ'),
                $b_('Profit before tax in the P&L you entered (' . $inr(CorporateCalculator::pbt($pl)) . ') differs from the uploaded accounts (' . $inr($fin['pbt']) . ').', 'आपके भरे P&L का कर-पूर्व लाभ (' . $inr(CorporateCalculator::pbt($pl)) . ') अपलोड किए खातों (' . $inr($fin['pbt']) . ') से अलग है।'), null, 'pl');
        }
        $ais = $d('ais');
        $aisTurnover = $ais ? max(N::n($ais['gstTurnover'] ?? 0), N::n($ais['professionalFees194J'] ?? 0) + N::n($ais['contractReceipts194C'] ?? 0)) : 0;
        if ($aisTurnover > 0 && $revenue + 1000 < $aisTurnover) {
            $this->add('turnover_ais', 'warn', 'financials', $b_('Turnover ↔ AIS / GST', 'टर्नओवर ↔ AIS / GST'),
                $b_('AIS / GST shows receipts of ' . $inr($aisTurnover) . ' but revenue in the P&L is ' . $inr($revenue) . '. Explain or correct the difference — it is a common reason for notices.', 'AIS / GST में ' . $inr($aisTurnover) . ' की प्राप्तियाँ हैं पर P&L में आय ' . $inr($revenue) . ' है। अंतर ठीक करें या समझाएँ — नोटिस का यह आम कारण है।'), null, 'pl.revenue');
        } elseif ($aisTurnover > 0) {
            $this->add('turnover_ais', 'pass', 'financials', $b_('Turnover ↔ AIS / GST', 'टर्नओवर ↔ AIS / GST'), $b_('Revenue covers the receipts reported in AIS / GST.', 'P&L की आय AIS / GST की प्राप्तियों को कवर करती है।'));
        }

        // ---------------- 4. business income ----------------
        $dep3cd = N::pos(($d('taxaudit') ?? [])['taxDepreciation'] ?? 0);
        $taxDep = $res['depreciation']['total'];
        if ($taxDep <= 0 && ($dep3cd > 0 || N::n($pl['depreciation'] ?? 0) > 0)) {
            $this->add('depreciation', 'warn', 'business', $b_('Tax depreciation', 'टैक्स डेप्रिसिएशन'),
                $dep3cd > 0
                    ? $b_('The tax audit report (3CD clause 18) allows depreciation of ' . $inr($dep3cd) . ', but no asset blocks are entered, so the return claims no depreciation and income is overstated. Add the blocks (opening WDV, additions, sales) in step 4.', 'टैक्स ऑडिट रिपोर्ट (3CD क्लॉज़ 18) में ' . $inr($dep3cd) . ' डेप्रिसिएशन स्वीकार्य है, पर कोई एसेट ब्लॉक नहीं भरा, इसलिए रिटर्न में डेप्रिसिएशन शून्य है और आय ज़्यादा दिख रही है। चरण 4 में ब्लॉक (प्रारंभिक WDV, खरीद, बिक्री) जोड़ें।')
                    : $b_('Depreciation is charged in the books, but no asset blocks are entered, so no depreciation is allowed under the Income-tax Act. Add the blocks (WDV, additions, sales).', 'बुक्स में डेप्रिसिएशन है, पर कोई एसेट ब्लॉक नहीं भरा, इसलिए टैक्स डेप्रिसिएशन शून्य है। ब्लॉक (WDV, खरीद, बिक्री) जोड़ें।'),
                null, 'depreciation');
        } elseif ($dep3cd > 0 && abs($taxDep - $dep3cd) > max(1000, $dep3cd * 0.01)) {
            $this->add('depreciation', 'warn', 'business', $b_('Tax depreciation ↔ tax audit', 'टैक्स डेप्रिसिएशन ↔ टैक्स ऑडिट'),
                $b_('Depreciation worked out from the blocks is ' . $inr($taxDep) . ', but the tax audit report (3CD clause 18) shows ' . $inr($dep3cd) . '. Check the opening WDV, additions and sales.', 'ब्लॉक से निकला डेप्रिसिएशन ' . $inr($taxDep) . ' है, पर टैक्स ऑडिट रिपोर्ट (3CD क्लॉज़ 18) में ' . $inr($dep3cd) . ' है। प्रारंभिक WDV, खरीद और बिक्री जाँचें।'),
                $b_('The department compares the return with Form 3CD; a difference can lead to an adjustment.', 'विभाग रिटर्न को फॉर्म 3CD से मिलाता है; अंतर पर एडजस्टमेंट हो सकता है।'), 'depreciation');
        } elseif ($dep3cd > 0) {
            $this->add('depreciation', 'pass', 'business', $b_('Tax depreciation ↔ tax audit', 'टैक्स डेप्रिसिएशन ↔ टैक्स ऑडिट'), $b_('Depreciation ' . $inr($taxDep) . ' matches the tax audit report.', 'डेप्रिसिएशन ' . $inr($taxDep) . ' टैक्स ऑडिट रिपोर्ट से मेल खाता है।'));
        }

        // P&L "other income" kept as business income while AIS shows interest / dividend: probably counted twice
        $aisDoc = $d('ais') ?? [];
        $aisInt = N::pos($aisDoc['savingsInterest'] ?? 0) + N::pos($aisDoc['fdInterest'] ?? 0) + N::pos($aisDoc['dividend'] ?? 0);
        $plBizOther = N::pos($pl['otherIncomeBusiness'] ?? 0);
        $plSplit = N::pos($pl['otherIncomeInterest'] ?? 0) + N::pos($pl['otherIncomeDividend'] ?? 0);
        if ($aisInt > 1000 && $plBizOther > 1000 && $plSplit + 1000 < $aisInt) {
            $this->add('other_income_split', 'warn', 'financials', $b_('Other income in the P&L', 'P&L की अन्य आय'),
                $b_('The P&L shows other business income of ' . $inr($plBizOther) . ' and AIS shows interest / dividend of ' . $inr($aisInt) . '. If the interest / dividend is part of that other income, move it to "Interest income" / "Dividend income" in step 3 — otherwise it is taxed twice (once as business income and again under other sources).', 'P&L में अन्य बिज़नेस आय ' . $inr($plBizOther) . ' है और AIS में ब्याज / डिविडेंड ' . $inr($aisInt) . ' है। अगर यह ब्याज / डिविडेंड उसी अन्य आय में शामिल है, तो चरण 3 में इसे "ब्याज आय" / "डिविडेंड आय" में डालें — नहीं तो इस पर दो बार टैक्स लगेगा (बिज़नेस आय में और अन्य स्रोत में)।'),
                null, 'pl.otherIncomeInterest');
        }

        if ($ta = $d('taxaudit')) {
            $a = (array) $b['adjustments'];
            $gaps = [];
            foreach (['tdsDefaultExpense' => '40(a)(ia)', 'cashPaymentsOverLimit' => '40A(3)', 'unpaid43B' => '43B', 'msmeInterest' => 'MSME interest', 'deemed41' => '41'] as $k => $sec) {
                if (N::pos($ta[$k] ?? 0) > 0 && N::pos($a[$k] ?? 0) <= 0) {
                    $gaps[] = "$sec (" . $inr($ta[$k]) . ')';
                }
            }
            if ($gaps) {
                $this->add('audit_adjust', 'warn', 'business', $b_('Tax audit ↔ return', 'टैक्स ऑडिट ↔ रिटर्न'),
                    $b_('The tax audit report shows ' . implode(', ', $gaps) . ' but the return does not add it back.', 'टैक्स ऑडिट रिपोर्ट में ' . implode(', ', $gaps) . ' है पर रिटर्न में यह वापस नहीं जोड़ा गया।'),
                    $b_('The department compares Form 3CD with the return; a difference leads to an adjustment u/s 143(1)(a).', 'विभाग फॉर्म 3CD को रिटर्न से मिलाता है; अंतर पर 143(1)(a) में एडजस्टमेंट होता है।'), 'adjustments');
            } else {
                $this->add('audit_adjust', 'pass', 'business', $b_('Tax audit ↔ return', 'टैक्स ऑडिट ↔ रिटर्न'), $b_('Disallowances in the audit report are reflected in the return.', 'ऑडिट रिपोर्ट के अस्वीकार्य खर्च रिटर्न में शामिल हैं।'));
            }
        }
        // income removed from business (it belongs to other heads) must be shown under those heads
        $pl = (array) $b['pl'];
        $os = (array) ($b['other']['os'] ?? []);
        $cg = (array) ($b['other']['cg'] ?? []);
        $miss = [];
        if (N::n($pl['otherIncomeInterest'] ?? 0) - N::n($os['interest'] ?? 0) - N::n($os['other'] ?? 0) > 1000) {
            $miss[] = ['interest ' . N::inr($pl['otherIncomeInterest']), 'ब्याज ' . N::inr($pl['otherIncomeInterest'])];
        }
        if (N::n($pl['otherIncomeDividend'] ?? 0) - N::n($os['dividend'] ?? 0) > 1000) {
            $miss[] = ['dividend ' . N::inr($pl['otherIncomeDividend']), 'डिविडेंड ' . N::inr($pl['otherIncomeDividend'])];
        }
        if (N::n($pl['otherIncomeRent'] ?? 0) > 1000 && !array_filter((array) ($b['other']['hp'] ?? []), fn ($h) => N::n($h['rent'] ?? 0) > 0)) {
            $miss[] = ['rent ' . N::inr($pl['otherIncomeRent']), 'किराया ' . N::inr($pl['otherIncomeRent'])];
        }
        if (N::n($pl['otherIncomeGains'] ?? 0) > 1000 && !array_filter($cg, fn ($v) => N::n($v) != 0) && empty($res['depreciation']['stcg_50'])) {
            $miss[] = ['profit on sale of assets ' . N::inr($pl['otherIncomeGains']), 'संपत्ति बिक्री पर लाभ ' . N::inr($pl['otherIncomeGains'])];
        }
        if ($miss) {
            $this->add('other_heads', 'warn', 'other', $b_('Income under other heads', 'अन्य मदों की आय'),
                $b_('The P&L shows ' . implode(', ', array_column($miss, 0)) . '. It is taken out of business income, so enter it under other sources / house property / capital gains — otherwise it is not taxed at all.', 'P&L में ' . implode(', ', array_column($miss, 1)) . ' दिख रहा है। यह बिज़नेस आय से हटाया जाता है, इसलिए इसे अन्य स्रोत / हाउस प्रॉपर्टी / कैपिटल गेन में भरें — नहीं तो यह टैक्स से छूट जाएगा।'),
                $b_('Income left out of the return is caught when the department matches it with AIS / 26AS.', 'रिटर्न से छूटी आय विभाग AIS / 26AS से मिलाकर पकड़ लेता है।'), 'other');
        }

        if ($firm) {
            $pt = $res['business']['partners'];
            if (!$b['partners']) {
                $this->add('partners', 'error', 'business', $b_('Partners', 'पार्टनर'), $b_('Add the partners with their profit-sharing ratio.', 'पार्टनर और उनका लाभ-अनुपात जोड़ें।'), null, 'partners');
            } elseif (abs(($pt['share_total'] ?? 0) - 100) > 0.01) {
                $this->add('partners', 'error', 'business', $b_('Profit-sharing ratio', 'लाभ-अनुपात'), $b_('Partners\' shares add up to ' . ($pt['share_total'] ?? 0) . '% — they must total 100%.', 'पार्टनर का हिस्सा कुल ' . ($pt['share_total'] ?? 0) . '% है — यह 100% होना चाहिए।'), null, 'partners');
            } else {
                $this->add('partners', 'pass', 'business', $b_('Partners', 'पार्टनर'), $b_(count($b['partners']) . ' partners, shares total 100%.', count($b['partners']) . ' पार्टनर, कुल हिस्सा 100%।'));
            }
            if ($pt && ($pt['remuneration_disallowed'] > 0 || $pt['interest_disallowed'] > 0)) {
                $this->add('40b', 'warn', 'business', $b_('Section 40(b) limit', '40(b) सीमा'),
                    $b_('Partners\' remuneration / interest above the 40(b) limit is added back: remuneration ' . $inr($pt['remuneration_disallowed']) . ', interest ' . $inr($pt['interest_disallowed']) . '. Limit on remuneration: ' . $inr($pt['remuneration_limit']) . ' (book profit ' . $inr($pt['book_profit']) . ').', '40(b) सीमा से ऊपर पार्टनर पारिश्रमिक / ब्याज वापस जोड़ा गया: पारिश्रमिक ' . $inr($pt['remuneration_disallowed']) . ', ब्याज ' . $inr($pt['interest_disallowed']) . '। पारिश्रमिक सीमा: ' . $inr($pt['remuneration_limit']) . ' (बुक प्रॉफ़िट ' . $inr($pt['book_profit']) . ')।'),
                    $b_('Interest is allowed up to 12% a year on capital; remuneration to working partners up to ₹3 lakh or 90% of the first ₹6 lakh of book profit (higher), plus 60% of the rest.', 'पूँजी पर 12% सालाना तक ब्याज; कार्यरत पार्टनर को पहले ₹6 लाख बुक प्रॉफ़िट पर ₹3 लाख या 90% (जो ज़्यादा) और बाकी पर 60% तक पारिश्रमिक मान्य है।'), 'partners');
            }
        }
        if ($res['business']['income'] < 0 && $ctx['status'] === 'belated') {
            $this->add('loss_late', 'warn', 'business', $b_('Business loss', 'बिज़नेस घाटा'), $b_('This year\'s business loss of ' . $inr(-$res['business']['income']) . ' cannot be carried forward because the return is belated.', 'देरी से रिटर्न होने के कारण इस साल का ' . $inr(-$res['business']['income']) . ' का घाटा आगे नहीं जाएगा।'), null, null);
        }

        // ---------------- 5. other income, losses, deductions ----------------
        $lapsed = array_sum(array_column($res['set_off']['brought_forward']['business'], 'lapsed'));
        if ($lapsed > 0) {
            $this->add('bf_lapsed', 'warn', 'other', $b_('Old losses', 'पुराने घाटे'), $b_('Business losses of ' . $inr($lapsed) . ' are older than 8 years and can no longer be set off.', $inr($lapsed) . ' का बिज़नेस घाटा 8 साल से पुराना है और अब सेट-ऑफ़ नहीं हो सकता।'), null, 'losses');
        }
        if (($os = $d('ais')) && N::n($os['fdInterest'] ?? 0) + N::n($os['savingsInterest'] ?? 0) > $res['other_sources']['interest'] + 100) {
            $aisInt = N::n($os['fdInterest'] ?? 0) + N::n($os['savingsInterest'] ?? 0);
            $this->add('interest_ais', 'warn', 'other', $b_('Interest ↔ AIS', 'ब्याज ↔ AIS'), $b_('AIS shows interest of ' . $inr($aisInt) . ' but only ' . $inr($res['other_sources']['interest']) . ' is reported.', 'AIS में ' . $inr($aisInt) . ' ब्याज है पर केवल ' . $inr($res['other_sources']['interest']) . ' दिखाया गया है।'), null, 'other.os.interest');
        }

        // ---------------- 6. tax ----------------
        $alt = $res['alternate'];
        if ($kind === 'company' && $alt['applicable']) {
            $this->add('mat', 'warn', 'tax', $b_('MAT applies', 'MAT लागू'),
                $b_('Tax on book profit u/s 115JB (' . $inr($alt['total']) . ') is higher than normal tax (' . $inr($res['normal']['total']) . '), so MAT is payable. MAT credit of ' . $inr($alt['credit_created']) . ' is carried forward for 15 years.', 'बुक प्रॉफ़िट पर 115JB टैक्स (' . $inr($alt['total']) . ') सामान्य टैक्स (' . $inr($res['normal']['total']) . ') से ज़्यादा है, इसलिए MAT देना होगा। ' . $inr($alt['credit_created']) . ' का MAT क्रेडिट 15 साल आगे जाएगा।'),
                $b_('Section 115JB: a company pays at least 15% of its book profit; the extra paid becomes MAT credit (115JAA).', 'धारा 115JB: कंपनी कम से कम बुक प्रॉफ़िट का 15% देती है; अतिरिक्त राशि MAT क्रेडिट (115JAA) बनती है।'));
        }
        if (!$company && $alt['applicable']) {
            $this->add('amt', 'warn', 'tax', $b_('AMT applies', 'AMT लागू'), $b_('Alternate minimum tax u/s 115JC (' . $inr($alt['total']) . ') is higher than normal tax, so AMT is payable. Credit of ' . $inr($alt['credit_created']) . ' is carried forward.', '115JC का AMT (' . $inr($alt['total']) . ') सामान्य टैक्स से ज़्यादा है, इसलिए AMT देना होगा। ' . $inr($alt['credit_created']) . ' का क्रेडिट आगे जाएगा।'));
        }
        // the 115BAA option can be exercised only in a return filed by the due date u/s 139(1) (s. 115BAA(5))
        $canOpt = !in_array($status, ['belated', 'closed'], true);
        if ($canOpt && !empty($ctx['baa']) && ($p['regime'] ?? 'normal') === 'normal' && empty($p['regimeOptedEarlier'])) {
            // compare what is actually payable: normal/MAT tax after MAT credit vs 115BAA (no MAT credit)
            $save = $res['net_tax_liability'] - $ctx['baa']['net_tax_liability'];
            if ($save > 0) {
                $this->add('baa_cheaper', 'warn', 'tax', $b_('Section 115BAA could save tax', '115BAA से टैक्स बच सकता है'),
                    $b_('Under 115BAA (22% + 10% surcharge, no MAT) the tax would be ' . $inr($ctx['baa']['net_tax_liability']) . ' instead of ' . $inr($res['net_tax_liability']) . ' — about ' . $inr($save) . ' less. The option needs Form 10-IC by the due date and can never be withdrawn; MAT credit and some deductions are lost. Discuss with your CA.', '115BAA (22% + 10% सरचार्ज, MAT नहीं) में टैक्स ' . $inr($res['net_tax_liability']) . ' की जगह ' . $inr($ctx['baa']['net_tax_liability']) . ' होगा — लगभग ' . $inr($save) . ' कम। इसके लिए देय तिथि तक फॉर्म 10-IC चाहिए और यह विकल्प कभी वापस नहीं होता; MAT क्रेडिट और कुछ कटौतियाँ खत्म हो जाती हैं। अपने CA से चर्चा करें।'), null, 'regime');
            }
        }
        $tdsDoc = $d('form26as');
        if ($tdsDoc) {
            $docTds = N::n($tdsDoc['tdsSalary'] ?? 0) + N::n($tdsDoc['tdsBank'] ?? 0) + N::n($tdsDoc['tdsBusiness'] ?? 0) + N::n($tdsDoc['tdsOther'] ?? 0);
            if ($res['taxes_paid']['tds'] > $docTds + 100) {
                $this->add('tds_26as', 'error', 'tax', $b_('TDS claimed ↔ 26AS', 'दावा किया TDS ↔ 26AS'), $b_('TDS claimed (' . $inr($res['taxes_paid']['tds']) . ') is more than the TDS in Form 26AS (' . $inr($docTds) . '). Only TDS shown in 26AS is given as credit.', 'दावा किया TDS (' . $inr($res['taxes_paid']['tds']) . ') फॉर्म 26AS के TDS (' . $inr($docTds) . ') से ज़्यादा है। केवल 26AS वाला TDS ही मिलता है।'), null, 'taxes.tds');
            } else {
                $this->add('tds_26as', 'pass', 'tax', $b_('TDS claimed ↔ 26AS', 'दावा किया TDS ↔ 26AS'), $b_('TDS claimed is within Form 26AS.', 'दावा किया TDS फॉर्म 26AS के भीतर है।'));
            }
        }
        $int = $res['interest'];
        if ($int['total_interest'] > 0) {
            $this->add('interest', 'warn', 'tax', $b_('Interest u/s 234A/B/C', 'धारा 234A/B/C ब्याज'),
                $b_('Interest of ' . $inr($int['total_interest']) . ' is added (234A ' . $inr($int['234A']['amount']) . ', 234B ' . $inr($int['234B']['amount']) . ', 234C ' . $inr($int['234C']['amount']) . ').', $inr($int['total_interest']) . ' ब्याज जोड़ा गया (234A ' . $inr($int['234A']['amount']) . ', 234B ' . $inr($int['234B']['amount']) . ', 234C ' . $inr($int['234C']['amount']) . ')।'),
                $b_('234B/234C apply when advance tax was short or late; 234A when the return is filed after the due date.', 'एडवांस टैक्स कम या देर से भरने पर 234B/234C, और देय तिथि के बाद रिटर्न भरने पर 234A लगता है।'));
        }
        if ($res['payable'] > 0) {
            $this->add('payable', 'warn', 'tax', $b_('Tax payable', 'देय टैक्स'),
                $b_($inr($res['payable']) . ' is payable. Pay self-assessment tax (Challan ITNS 280, minor head 300) before filing and add the challan.', $inr($res['payable']) . ' देय है। फाइल करने से पहले सेल्फ-असेसमेंट टैक्स (चालान ITNS 280, माइनर हेड 300) भरें और चालान जोड़ें।'), null, 'taxes.selfAssessment');
        } else {
            $this->add('payable', 'pass', 'tax', $b_('Taxes paid', 'टैक्स भुगतान'), $res['refund'] > 0 ? $b_('Refund due: ' . $inr($res['refund']) . '.', 'रिफंड: ' . $inr($res['refund']) . '।') : $b_('No tax payable.', 'कोई टैक्स देय नहीं।'));
        }

        return $this->result($status, $due);
    }

    protected function result(string $status, string $due): array
    {
        $errors = count(array_filter($this->C, fn ($c) => $c['status'] === 'error'));
        $warns = count(array_filter($this->C, fn ($c) => $c['status'] === 'warn'));
        $order = ['error' => 0, 'warn' => 1, 'pass' => 2];
        $checks = $this->C;
        usort($checks, fn ($x, $y) => [$order[$x['status']], $x['step']] <=> [$order[$y['status']], $y['step']]);
        $score = 100;
        foreach ($this->C as $c) {
            $score -= $c['status'] === 'error' ? 15 : ($c['status'] === 'warn' ? 5 : 0);
        }

        return [
            'checks' => $checks,
            'health_score' => max(0, $score),
            'errors' => $errors,
            'warnings' => $warns,
            'passed' => count($this->C) - $errors - $warns,
            'can_proceed' => $errors === 0,
            'filing_status' => $status,
            'due_date' => $due,
        ];
    }
}
