<?php

namespace App\Tax\Exempt;

use App\Tax\Corporate\CorporateValidator;
use App\Tax\Documents\DocumentCatalog;
use App\Tax\EntityKinds;
use App\Tax\Num as N;

/**
 * Checks for an ITR-7 return (trust / institution / political party). Same result shape as the
 * other validators. Step keys: profile 1, documents 2, financials 3 (receipts), business 4 (application),
 * other 5 (accumulation / conditions), tax 6, validation 7, summary 8.
 */
class ExemptValidator extends CorporateValidator
{
    protected const NO_FIX = ['interest', 'window', 'anonymous', 'lapse'];

    public function run(array $b, array $res, array $ctx): array
    {
        $this->C = [];
        $b_ = fn (string $en, string $hi) => self::b($en, $hi);
        $inr = fn ($v) => N::inr((float) $v);
        $kind = $ctx['kind'];
        $p = (array) $b['profile'];
        $x = (array) ($b['exempt'] ?? []);
        $e = (array) ($res['exempt'] ?? []);
        $docs = (array) ($ctx['docs'] ?? []);
        $d = fn (string $id) => in_array($docs[$id]['status'] ?? null, ['extracted', 'confirmed'], true) ? (array) ($docs[$id]['data'] ?? []) : null;
        $status = $ctx['status'];
        $due = $ctx['due_date'];
        $fyStart = (int) ($ctx['fy_start'] ?? 0);
        $party = ($p['exemption'] ?? '') === 'sec13A';

        // ---------------- filing window ----------------
        match ($status) {
            'running' => $this->add('window', 'warn', 'tax', $b_('Year still running', 'वर्ष अभी चल रहा है'), $b_('This financial year has not ended yet; figures are an estimate.', 'यह वित्त वर्ष अभी खत्म नहीं हुआ; आँकड़े अनुमान हैं।')),
            'belated' => $this->add('window', 'warn', 'tax', $b_('Return after the due date', 'देय तिथि के बाद रिटर्न'),
                $party ? $b_("The due date ($due) has passed. A political party loses the section 13A exemption when the return is not filed by the due date — the whole income becomes taxable.", "देय तिथि ($due) निकल चुकी है। देय तिथि तक रिटर्न न भरने पर राजनीतिक दल की धारा 13A छूट खत्म हो जाती है — पूरी आय पर टैक्स लगता है।")
                    : $b_("The due date ($due) has passed. Exemption u/s 11 / 10(23C) can be denied when the return is not filed in time — talk to your CA before filing a belated return.", "देय तिथि ($due) निकल चुकी है। समय पर रिटर्न न भरने पर धारा 11 / 10(23C) की छूट रोकी जा सकती है — देरी से रिटर्न भरने से पहले अपने CA से बात करें।"),
                $b_('Sections 12A(1)(ba) / 10(23C) and the third proviso to 13A make the return within time a condition of the exemption.', 'धारा 12A(1)(ba) / 10(23C) और 13A का तीसरा परंतुक समय पर रिटर्न को छूट की शर्त बनाते हैं।')),
            'closed' => $this->add('window', 'error', 'tax', $b_('Filing window closed', 'फाइलिंग की समय-सीमा खत्म'), $b_('The last date for a belated return has passed — please consult your CA.', 'देरी से रिटर्न की आखिरी तारीख निकल चुकी है — कृपया अपने CA से संपर्क करें।')),
            default => $this->add('window', 'pass', 'tax', $b_('Within due date', 'देय तिथि के भीतर'), $b_("Due date: $due.", "देय तिथि: {$due}।")),
        };

        // ---------------- 1. profile ----------------
        $pan = strtoupper((string) ($p['pan'] ?? ''));
        $letter = EntityKinds::letter($kind) ?? 'T';
        $this->add('pan', strlen($pan) === 10 && $pan[3] === $letter ? 'pass' : 'error', 'profile', $b_('PAN', 'PAN'),
            strlen($pan) === 10 && $pan[3] === $letter ? $b_("PAN $pan is valid.", "PAN $pan सही है।") : $b_("The PAN's 4th letter must be $letter for this taxpayer.", "इस करदाता के PAN का चौथा अक्षर $letter होना चाहिए।"), null, 'pan');
        $missing = [];
        foreach (['name' => 'name', 'incorporationDate' => 'date of formation', 'address' => 'address', 'city' => 'city', 'state' => 'state', 'pincode' => 'PIN code', 'email' => 'email', 'mobile' => 'mobile'] as $k => $label) {
            if (trim((string) ($p[$k] ?? '')) === '') {
                $missing[] = $label;
            }
        }
        $this->add('profile', $missing ? 'error' : 'pass', 'profile', $b_('Basic details', 'बुनियादी विवरण'),
            $missing ? $b_('Please fill: ' . implode(', ', $missing) . '.', 'कृपया भरें: ' . implode(', ', $missing) . '।') : $b_('All basic details are filled.', 'सभी बुनियादी विवरण भरे हैं।'), null, 'profile');
        $bank = (array) ($p['bank'] ?? []);
        $bankOk = preg_match('/^[0-9]{9,18}$/', (string) ($bank['accountNo'] ?? '')) && preg_match('/^[A-Z]{4}0[A-Z0-9]{6}$/', strtoupper((string) ($bank['ifsc'] ?? '')));
        $this->add('bank', $bankOk ? 'pass' : 'error', 'profile', $b_('Bank account', 'बैंक खाता'),
            $bankOk ? $b_('Refund account: ' . substr((string) $bank['accountNo'], -4) . '.', 'रिफंड खाता: ' . substr((string) $bank['accountNo'], -4) . '।') : $b_('Enter a valid bank account number and IFSC — refunds go only to a pre-validated account.', 'सही बैंक खाता संख्या और IFSC डालें — रिफंड केवल प्री-वैलिडेटेड खाते में आता है।'), null, 'bank');

        if (!$party) {
            $reg = (array) ($p['registration'] ?? []);
            $fyFrom = sprintf('%d-04-01', $fyStart);
            $fyTo = sprintf('%d-03-31', $fyStart + 1);
            $num = trim((string) ($reg['number'] ?? ''));
            $from = (string) ($reg['validFrom'] ?? '');
            $to = (string) ($reg['validTo'] ?? '');
            if ($num === '' || $from === '' || $to === '') {
                $this->add('registration', 'error', 'profile', $b_('Registration', 'पंजीकरण'),
                    $b_('Enter the registration / approval number (' . (($p['exemption'] ?? '') === 'sec10_23C' ? '10(23C)' : '12AB') . ') and its validity — exemption is available only with a valid registration.', 'पंजीकरण / अनुमोदन संख्या (' . (($p['exemption'] ?? '') === 'sec10_23C' ? '10(23C)' : '12AB') . ') और उसकी वैधता डालें — छूट केवल वैध पंजीकरण पर मिलती है।'), null, 'registration');
            } elseif ($from > $fyTo || $to < $fyFrom) {
                $this->add('registration', 'error', 'profile', $b_('Registration validity', 'पंजीकरण की वैधता'),
                    $b_("The registration ($from to $to) does not cover this year ($fyFrom to $fyTo). Without a valid registration the trust cannot claim exemption — it would file ITR-5 at the maximum marginal rate.", "पंजीकरण ($from से $to) इस वर्ष ($fyFrom से $fyTo) को कवर नहीं करता। वैध पंजीकरण के बिना छूट नहीं मिलती — तब ITR-5 में अधिकतम सीमांत दर लगती है।"), null, 'registration');
            } else {
                $this->add('registration', 'pass', 'profile', $b_('Registration', 'पंजीकरण'), $b_("Registration $num is valid for the year.", "पंजीकरण $num इस वर्ष के लिए वैध है।"));
            }
            $audit = (array) ($p['audit'] ?? []);
            $rd = (string) ($audit['reportDate'] ?? '');
            $f10b = $d('form10b');
            if ($rd === '' && !$f10b) {
                $this->add('audit', 'error', 'profile', $b_('Audit report 10B / 10BB', 'ऑडिट रिपोर्ट 10B / 10BB'),
                    $b_('Enter the date and acknowledgement of the audit report in Form 10B / 10BB (or upload it). It is compulsory for the exemption.', 'फॉर्म 10B / 10BB की ऑडिट रिपोर्ट की तारीख और पावती डालें (या अपलोड करें)। छूट के लिए यह अनिवार्य है।'), null, 'audit');
            } else {
                $limit = date('Y-m-d', strtotime($due . ' -1 month'));
                $filed = (string) ($audit['reportFiledDate'] ?? ($f10b['reportDate'] ?? $rd));
                $this->add('audit', $filed !== '' && $filed > $limit ? 'warn' : 'pass', 'profile', $b_('Audit report 10B / 10BB', 'ऑडिट रिपोर्ट 10B / 10BB'),
                    $filed !== '' && $filed > $limit ? $b_("The audit report has to be furnished by $limit (one month before the due date). Filed on $filed — late filing can cost the exemption.", "ऑडिट रिपोर्ट $limit (देय तिथि से एक महीना पहले) तक देनी होती है। $filed को दी गई — देरी से छूट पर असर पड़ सकता है।")
                        : $b_('Audit report details are filled.', 'ऑडिट रिपोर्ट का विवरण भरा है।'), null, 'audit');
            }
        }

        // ---------------- 2. documents ----------------
        $needed = [];
        $answers = ['_kind' => $kind, '_itr' => 'ITR-7', '_exemption' => $p['exemption'] ?? 'sec11', 'audit' => true];
        foreach (DocumentCatalog::ids() as $id) {
            if (DocumentCatalog::required($id, $answers) && !in_array($docs[$id]['status'] ?? null, ['extracted', 'confirmed', 'not_applicable'], true)) {
                $needed[] = DocumentCatalog::get($id)['name'];
            }
        }
        $this->add('docs_required', $needed ? 'error' : 'pass', 'documents', $b_('Required documents', 'ज़रूरी दस्तावेज़'),
            $needed ? $b_('Still needed: ' . implode(', ', array_column($needed, 'en')) . '.', 'अभी चाहिए: ' . implode(', ', array_column($needed, 'hi')) . '।') : $b_('All required documents are in.', 'सभी ज़रूरी दस्तावेज़ आ गए हैं।'));

        if ($party) {
            $this->partyChecks($x, $e, $b_, $inr);
        } else {
            $this->trustChecks($x, $e, $d, $due, $b_, $inr);
        }

        // ---------------- 6. tax ----------------
        $tdsDoc = $d('form26as');
        if ($tdsDoc) {
            $docTds = N::n($tdsDoc['tdsBank'] ?? 0) + N::n($tdsDoc['tdsBusiness'] ?? 0) + N::n($tdsDoc['tdsOther'] ?? 0) + N::n($tdsDoc['tdsSalary'] ?? 0);
            $over = $res['taxes_paid']['tds'] > $docTds + 100;
            $this->add('tds_26as', $over ? 'error' : 'pass', 'tax', $b_('TDS claimed ↔ 26AS', 'दावा किया TDS ↔ 26AS'),
                $over ? $b_('TDS claimed (' . $inr($res['taxes_paid']['tds']) . ') is more than Form 26AS (' . $inr($docTds) . ').', 'दावा किया TDS (' . $inr($res['taxes_paid']['tds']) . ') फॉर्म 26AS (' . $inr($docTds) . ') से ज़्यादा है।') : $b_('TDS claimed is within Form 26AS.', 'दावा किया TDS फॉर्म 26AS के भीतर है।'), null, 'taxes.tds');
        }
        $int = $res['interest'];
        if ($int['total_interest'] > 0) {
            $this->add('interest', 'warn', 'tax', $b_('Interest u/s 234A/B/C', 'धारा 234A/B/C ब्याज'),
                $b_('Interest of ' . $inr($int['total_interest']) . ' is added (234A ' . $inr($int['234A']['amount']) . ', 234B ' . $inr($int['234B']['amount']) . ', 234C ' . $inr($int['234C']['amount']) . ').', $inr($int['total_interest']) . ' ब्याज जोड़ा गया।'));
        }
        if ($res['payable'] > 0) {
            $this->add('payable', 'warn', 'tax', $b_('Tax payable', 'देय टैक्स'), $b_($inr($res['payable']) . ' is payable. Pay self-assessment tax (Challan ITNS 280) before filing and add the challan.', $inr($res['payable']) . ' देय है। फाइल करने से पहले सेल्फ-असेसमेंट टैक्स (चालान ITNS 280) भरें और चालान जोड़ें।'), null, 'taxes.selfAssessment');
        } else {
            $this->add('payable', 'pass', 'tax', $b_('Taxes paid', 'टैक्स भुगतान'), $res['refund'] > 0 ? $b_('Refund due: ' . $inr($res['refund']) . '.', 'रिफंड: ' . $inr($res['refund']) . '।') : $b_('No tax payable.', 'कोई टैक्स देय नहीं।'));
        }

        return $this->result($status, $due);
    }

    private function trustChecks(array $x, array $e, callable $d, string $due, callable $b_, callable $inr): void
    {
        // receipts
        $gross = (float) ($e['gross_receipts'] ?? 0);
        $this->add('receipts', $gross > 0 ? 'pass' : 'warn', 'financials', $b_('Income and receipts', 'आय और प्राप्तियाँ'),
            $gross > 0 ? $b_('Receipts of ' . $inr($gross) . ' entered (corpus ' . $inr($e['corpus'] ?? 0) . ').', $inr($gross) . ' की प्राप्तियाँ दर्ज हैं (कॉर्पस ' . $inr($e['corpus'] ?? 0) . ')।') : $b_('No income or donations are entered yet.', 'अभी कोई आय या दान दर्ज नहीं है।'), null, 'receipts');
        if (($f = $d('form10b')) && N::pos($f['grossReceipts'] ?? 0) > 0 && abs(N::pos($f['grossReceipts']) - $gross) > max(1000, 0.01 * $gross)) {
            $this->add('receipts_10b', 'warn', 'financials', $b_('Receipts ↔ audit report', 'प्राप्तियाँ ↔ ऑडिट रिपोर्ट'),
                $b_('The audit report shows receipts of ' . $inr($f['grossReceipts']) . ' but the return has ' . $inr($gross) . '.', 'ऑडिट रिपोर्ट में ' . $inr($f['grossReceipts']) . ' की प्राप्तियाँ हैं पर रिटर्न में ' . $inr($gross) . ' हैं।'), null, 'receipts');
        }
        if (($e['corpus_not_invested'] ?? 0) > 0) {
            $this->add('corpus', 'warn', 'financials', $b_('Corpus not invested', 'कॉर्पस निवेश नहीं'),
                $b_('Corpus donations of ' . $inr($e['corpus_not_invested']) . ' are not invested in section 11(5) modes, so they are treated as income to be applied.', $inr($e['corpus_not_invested']) . ' के कॉर्पस दान धारा 11(5) के तरीकों में निवेश नहीं हैं, इसलिए इन्हें उपयोग की जाने वाली आय माना गया।'), null, 'receipts.corpusNotInvested');
        }
        if (($e['anonymous_taxable'] ?? 0) > 0) {
            $this->add('anonymous', 'warn', 'tax', $b_('Anonymous donations (115BBC)', 'गुमनाम दान (115BBC)'),
                $b_('Anonymous donations above ' . $inr($e['anonymous_free']) . ' (higher of ₹1 lakh or 5% of total donations) are taxed at 30%: ' . $inr($e['anonymous_taxable']) . '.', 'गुमनाम दान ' . $inr($e['anonymous_free']) . ' (₹1 लाख या कुल दान का 5%, जो ज़्यादा हो) से अधिक होने पर 30% टैक्स: ' . $inr($e['anonymous_taxable']) . '।'),
                $b_('Section 115BBC; keep the name and address of every donor to avoid this.', 'धारा 115BBC; इससे बचने के लिए हर दाता का नाम और पता रखें।'));
        }

        // application
        $pct = (float) ($e['applied_pct'] ?? 0);
        $short = (float) ($e['shortfall'] ?? 0);
        $this->add('application', $short > 0 ? 'warn' : 'pass', 'business', $b_('85% application', '85% उपयोग'),
            $short > 0 ? $b_("Only $pct% of the income is applied. " . $inr($short) . ' above the 15% allowed is neither applied nor validly accumulated, so it is taxed at 30% u/s 115BBI.', "आय का केवल $pct% उपयोग हुआ। 15% की छूट से अधिक " . $inr($short) . ' न उपयोग हुई, न सही तरीके से संचित — इस पर 115BBI में 30% टैक्स लगेगा।')
                : $b_("$pct% of the income is applied or validly set apart.", "आय का $pct% उपयोग हुआ या सही तरीके से अलग रखा गया।"),
            $b_('Sections 11(1)(a) / 10(23C): at least 85% of the income must be applied to the objects in the year; the rest can be accumulated with Form 10.', 'धारा 11(1)(a) / 10(23C): साल में आय का कम से कम 85% उद्देश्यों पर लगना चाहिए; बाकी फॉर्म 10 के साथ संचित हो सकती है।'), 'application.revenue');
        $ad = (array) ($e['applied_detail'] ?? []);
        if (($ad['donations_to_trusts'] ?? 0) > 0) {
            $this->add('donations_85', 'pass', 'business', $b_('Donations to other trusts', 'दूसरे ट्रस्टों को दान'),
                $b_('Only 85% of donations to other registered trusts (' . $inr($ad['donations_counted_85']) . ' of ' . $inr($ad['donations_to_trusts']) . ') counts as application.', 'दूसरे पंजीकृत ट्रस्टों को दिए दान का केवल 85% (' . $inr($ad['donations_to_trusts']) . ' में से ' . $inr($ad['donations_counted_85']) . ') उपयोग माना जाता है।'));
        }
        if (($ad['from_corpus'] ?? 0) + ($ad['from_loans'] ?? 0) > 0) {
            $this->add('corpus_loans', 'warn', 'business', $b_('Spent out of corpus / loans', 'कॉर्पस / कर्ज़ से खर्च'),
                $b_('Spending out of corpus (' . $inr($ad['from_corpus']) . ') or borrowed funds (' . $inr($ad['from_loans']) . ') is not application now; it counts when the corpus is restored or the loan is repaid.', 'कॉर्पस (' . $inr($ad['from_corpus']) . ') या कर्ज़ (' . $inr($ad['from_loans']) . ') से खर्च अभी उपयोग नहीं माना जाता; कॉर्पस वापस भरने या कर्ज़ चुकाने पर माना जाएगा।'), null, 'application.fromCorpus');
        }
        if (($ad['tds_default_disallowed'] ?? 0) + ($ad['cash_disallowed'] ?? 0) > 0) {
            $this->add('application_disallowed', 'warn', 'business', $b_('Expenses not counted', 'खर्च जो नहीं गिने गए'),
                $b_('Not counted as application: 30% of expenses without TDS (' . $inr($ad['tds_default_disallowed']) . ') and cash payments above ₹10,000 (' . $inr($ad['cash_disallowed']) . ').', 'उपयोग में नहीं गिना: बिना TDS वाले खर्च का 30% (' . $inr($ad['tds_default_disallowed']) . ') और ₹10,000 से अधिक नकद भुगतान (' . $inr($ad['cash_disallowed']) . ')।'), null, 'application.tdsDefault');
        }
        if (($ad['outside_india'] ?? 0) > 0) {
            $this->add('outside_india', 'warn', 'business', $b_('Application outside India', 'भारत से बाहर उपयोग'), $b_('Income applied outside India without CBDT approval is not counted.', 'CBDT की अनुमति के बिना भारत से बाहर उपयोग नहीं गिना जाता।'), null, 'application.outsideIndia');
        }

        // accumulation / deemed application
        $acc = (array) ($x['accumulation'] ?? []);
        if (N::pos($acc['amount'] ?? 0) > 0) {
            $ok = !empty($e['form10_in_time']);
            $early = date('Y-m-d', strtotime($due . ' -2 months'));
            $date = (string) ($acc['form10Date'] ?? '');
            $this->add('form10', $ok ? ($date > $early ? 'warn' : 'pass') : 'error', 'other', $b_('Accumulation – Form 10', 'संचय – फॉर्म 10'),
                !$ok ? $b_('Accumulation of ' . $inr($acc['amount']) . ' is claimed but Form 10 is not filed by the due date (' . $due . '), so it is not allowed.', $inr($acc['amount']) . ' का संचय मांगा गया पर फॉर्म 10 देय तिथि (' . $due . ') तक नहीं भरा, इसलिए यह मान्य नहीं है।')
                    : ($date > $early ? $b_("Form 10 should be filed two months before the due date ($early); CBDT allows it up to the due date, which is met.", "फॉर्म 10 देय तिथि से दो महीने पहले ($early) भरना चाहिए; CBDT देय तिथि तक मानता है, जो पूरी है।")
                        : $b_('Accumulation of ' . $inr($e['accumulated']) . ' is allowed with Form 10.', 'फॉर्म 10 के साथ ' . $inr($e['accumulated']) . ' का संचय मान्य है।')),
                $b_('Section 11(2): accumulate for up to 5 years for stated purposes, invested in 11(5) modes, with Form 10 filed on time.', 'धारा 11(2): बताए उद्देश्यों के लिए 5 साल तक संचय, 11(5) में निवेश, समय पर फॉर्म 10।'), 'accumulation');
        }
        $d9 = (array) ($x['deemed9A'] ?? []);
        if (N::pos($d9['amount'] ?? 0) > 0 && empty($e['form9a_in_time'])) {
            $this->add('form9a', 'error', 'other', $b_('Deemed application – Form 9A', 'मानित उपयोग – फॉर्म 9A'),
                $b_('Deemed application is claimed but Form 9A is not filed by the due date, so it is not allowed.', 'मानित उपयोग मांगा गया पर फॉर्म 9A देय तिथि तक नहीं भरा, इसलिए यह मान्य नहीं है।'), null, 'deemed9A');
        }
        foreach ((array) ($e['prior_accumulations'] ?? []) as $row) {
            if ($row['taxed_now'] > 0) {
                $this->add('lapse', 'warn', 'tax', $b_('Unused accumulation (11(3))', 'बिना उपयोग का संचय (11(3))'),
                    $b_('Accumulation of AY ' . $row['ay'] . ' has ' . $inr($row['taxed_now']) . ' unused after 5 years — it is taxed this year at 30%.', 'AY ' . $row['ay'] . ' के संचय में 5 साल बाद ' . $inr($row['taxed_now']) . ' बिना उपयोग बचा — इस साल 30% टैक्स लगेगा।'));
            } elseif ($row['expires_next_year']) {
                $this->add('lapse_soon', 'warn', 'other', $b_('Accumulation ending soon', 'संचय की अवधि खत्म होने वाली'),
                    $b_('Accumulation of AY ' . $row['ay'] . ' has ' . $inr($row['balance']) . ' left; this is the last year to use it.', 'AY ' . $row['ay'] . ' के संचय में ' . $inr($row['balance']) . ' बचा है; इसका उपयोग करने का यह आखिरी साल है।'), null, 'priorAccumulations');
            }
        }
        if (($e['violation_13'] ?? 0) > 0) {
            $this->add('violation13', 'warn', 'other', $b_('Benefit to related persons / wrong investment', 'संबंधित व्यक्तियों को लाभ / गलत निवेश'),
                $b_($inr($e['violation_13']) . ' is not exempt because of section 13(1)(c) / (d) and is taxed at 30%.', $inr($e['violation_13']) . ' धारा 13(1)(c) / (d) के कारण छूट में नहीं है और इस पर 30% टैक्स लगेगा।'), null, 'violation13');
        }
        if (($e['excess_application'] ?? 0) > 0) {
            $this->add('excess', 'pass', 'business', $b_('Excess application', 'अतिरिक्त उपयोग'),
                $b_('Application exceeds income by ' . $inr($e['excess_application']) . '. It cannot be carried to next year.', 'उपयोग आय से ' . $inr($e['excess_application']) . ' अधिक है। इसे अगले साल नहीं ले जा सकते।'));
        }
    }

    private function partyChecks(array $x, array $e, callable $b_, callable $inr): void
    {
        $pc = (array) ($x['party'] ?? []);
        foreach ([
            'booksMaintained' => ['Books of account', 'खाते', 'Keep books of account so that income can be worked out.', 'खाते रखें ताकि आय निकाली जा सके।'],
            'audited' => ['CA audit', 'CA ऑडिट', 'Get the accounts audited by a chartered accountant.', 'खातों का चार्टर्ड अकाउंटेंट से ऑडिट कराएँ।'],
            'contributionReportFiled' => ['Contribution report (29C)', 'योगदान रिपोर्ट (29C)', 'Give the report of contributions above ₹20,000 to the Election Commission before the due date.', '₹20,000 से अधिक के योगदान की रिपोर्ट देय तिथि से पहले चुनाव आयोग को दें।'],
        ] as $k => [$en, $hi, $msg, $msgHi]) {
            $this->add('party_' . $k, !empty($pc[$k]) ? 'pass' : 'error', 'other', $b_($en, $hi), !empty($pc[$k]) ? $b_('Condition met.', 'शर्त पूरी है।') : $b_($msg . ' Without it the 13A exemption is lost.', $msgHi . ' इसके बिना 13A छूट खत्म हो जाती है।'), null, 'party.' . $k);
        }
        $cash = N::pos($pc['cashDonationsAbove2000'] ?? 0);
        $this->add('party_cash', $cash > 0 ? 'error' : 'pass', 'other', $b_('Cash donations above ₹2,000', '₹2,000 से अधिक नकद दान'),
            $cash > 0 ? $b_($inr($cash) . ' was received in cash in donations above ₹2,000. This breaks a 13A condition and the whole income becomes taxable.', '₹2,000 से अधिक के दान में ' . $inr($cash) . ' नकद लिया गया। इससे 13A की शर्त टूटती है और पूरी आय पर टैक्स लगता है।') : $b_('No donation above ₹2,000 was received in cash.', '₹2,000 से अधिक का कोई दान नकद नहीं लिया गया।'), null, 'party.cashDonationsAbove2000');
        $this->add('party_exempt', !empty($e['exemption_available']) ? 'pass' : 'warn', 'tax', $b_('Section 13A exemption', 'धारा 13A छूट'),
            !empty($e['exemption_available']) ? $b_('All conditions are met — the income of ' . $inr($e['exempt_income']) . ' is exempt.', 'सभी शर्तें पूरी हैं — ' . $inr($e['exempt_income']) . ' की आय कर-मुक्त है।')
                : $b_('The exemption is lost because ' . implode('; ', array_column($e['conditions_broken'] ?? [], 'en')) . '. The whole income is taxed.', 'छूट नहीं मिलेगी क्योंकि ' . implode('; ', array_column($e['conditions_broken'] ?? [], 'hi')) . '। पूरी आय पर टैक्स लगेगा।'));
    }
}
