<?php

namespace App\Tax;

use App\Tax\Documents\DocumentCatalog;
use App\Tax\Num as N;
use DateTimeImmutable;

/**
 * Validation & reconciliation ("health score").
 * Every check: id, status pass|warn|error, category, step, title, detail, why, fix.
 * Errors block the return (summary / JSON export); warnings reduce the score.
 */
class ReturnValidator
{
    public const STEPS = ['personal' => 1, 'documents' => 2, 'income' => 3, 'deductions' => 4, 'tax' => 5, 'validation' => 6, 'summary' => 7];

    private array $C = [];

    public function __construct(private TaxCalculator $calc, private ItrFormSelector $selector)
    {
    }

    /** Informational warnings the user cannot change from any step (late-filing interest, filing window): no "Fix" button. */
    private const NO_FIX = ['interest', 'window'];

    private function add(string $id, string $status, string $step, array $title, array $detail, ?array $why = null, ?string $field = null): void
    {
        $this->C[] = [
            'id' => $id,
            'status' => $status,
            'blocking' => $status === 'error',
            'step' => self::STEPS[$step] ?? 6,
            'step_key' => $step,
            'title' => $title,
            'detail' => $detail,
            'why' => $why,
            'fix' => $status === 'pass' || in_array($id, self::NO_FIX, true) ? null : ['step' => self::STEPS[$step] ?? 6, 'step_key' => $step, 'field' => $field],
        ];
    }

    private static function bi(string $en, string $hi): array
    {
        return ['en' => $en, 'hi' => $hi];
    }

    public function run(array $f, ?DateTimeImmutable $today = null): array
    {
        $this->C = [];
        $today ??= new DateTimeImmutable('today');
        $p = (array) ($f['personal'] ?? []);
        $a = (array) ($f['answers'] ?? []);
        $inc = (array) ($f['income'] ?? []);
        $ded = (array) ($f['deductions'] ?? []);
        $docs = (array) ($f['docs'] ?? []);
        $d = fn (string $id) => in_array($docs[$id]['status'] ?? null, ['extracted', 'confirmed'], true) ? (array) ($docs[$id]['data'] ?? []) : null;
        $inr = fn ($v) => N::inr((float) $v);
        $fy = (int) ($f['tax_year'] ?? $this->calc->years()->defaultYear($today));
        $years = $this->calc->years();
        $Y = $years->info($fy);
        $R = $years->rules($fy);
        $b = fn (string $en, string $hi) => self::bi($en, $hi);

        // ==================== Step 1: profile ====================
        $pan = strtoupper((string) ($p['pan'] ?? ''));
        $huf = ($f['kind'] ?? 'individual') === 'huf';
        $panOk = (bool) preg_match($huf ? '/^[A-Z]{3}H[A-Z][0-9]{4}[A-Z]$/' : '/^[A-Z]{3}P[A-Z][0-9]{4}[A-Z]$/', $pan);
        $this->add('pan', $panOk ? 'pass' : 'error', 'personal', $b('PAN format', 'PAN फ़ॉर्मेट'),
            $panOk ? ($huf ? $b("PAN $pan is valid for an HUF.", "PAN $pan HUF के लिए सही है।") : $b("PAN $pan is valid for an individual.", "PAN $pan व्यक्ति (Individual) के लिए सही है।"))
                : ($huf ? $b('PAN looks invalid. It must look like ABCHE1234F — the 4th letter is "H" for an HUF.', 'PAN गलत लग रहा है। फ़ॉर्मेट ABCHE1234F होना चाहिए — HUF के PAN में चौथा अक्षर "H" होता है।')
                    : $b('PAN looks invalid. It must look like ABCPE1234F — the 4th letter is "P" for individuals.', 'PAN गलत लग रहा है। फ़ॉर्मेट ABCPE1234F होना चाहिए — व्यक्ति के PAN में चौथा अक्षर "P" होता है।')),
            $b('The return is filed against your PAN. A wrong PAN means the return, TDS credit and refund all go to the wrong place.', 'रिटर्न आपके PAN पर फाइल होता है। गलत PAN से रिटर्न, TDS क्रेडिट और रिफंड सब गलत जगह जाएगा।'), 'pan');

        $missing = [];
        foreach (['name' => ['Name', 'नाम'], 'dob' => $huf ? ['Date of formation', 'गठन की तारीख'] : ['Date of birth', 'जन्मतिथि'], 'mobile' => ['Mobile', 'मोबाइल'], 'email' => ['Email', 'ईमेल'], 'address' => ['Address', 'पता'], 'city' => ['City', 'शहर'], 'state' => ['State', 'राज्य'], 'pincode' => ['PIN code', 'पिन कोड']] as $k => $lbl) {
            if (trim((string) ($p[$k] ?? '')) === '') {
                $missing[] = $lbl;
            }
        }
        $this->add('profile', $missing ? 'error' : 'pass', 'personal', $b('Personal details', 'व्यक्तिगत विवरण'),
            $missing ? $b('Missing: ' . implode(', ', array_column($missing, 0)) . '.', 'बाकी: ' . implode(', ', array_column($missing, 1)) . '।')
                : $b('All personal and address details are filled.', 'सभी व्यक्तिगत और पते के विवरण भरे हैं।'),
            $b('Part A (General) of every ITR needs your name, date of birth, address and contact details; the department sends intimations to this mobile and email.', 'हर ITR के Part A (General) में नाम, जन्मतिथि, पता और संपर्क ज़रूरी है; विभाग इसी मोबाइल और ईमेल पर सूचना भेजता है।'), $missing ? array_key_first(array_filter(['name' => 1, 'dob' => 1, 'mobile' => 1, 'email' => 1, 'address' => 1, 'city' => 1, 'state' => 1, 'pincode' => 1], fn ($v, $k) => trim((string) ($p[$k] ?? '')) === '', ARRAY_FILTER_USE_BOTH)) : null);

        if ($huf) {
            $kp = strtoupper(trim((string) ($p['kartaPan'] ?? '')));
            $kOk = trim((string) ($p['kartaName'] ?? '')) !== '' && preg_match('/^[A-Z]{3}P[A-Z][0-9]{4}[A-Z]$/', $kp);
            $this->add('karta', $kOk ? 'pass' : 'error', 'personal', $b('Karta details', 'कर्ता का विवरण'),
                $kOk ? $b('Karta: ' . $p['kartaName'] . " ($kp).", 'कर्ता: ' . $p['kartaName'] . " ($kp)।")
                    : $b("Enter the karta's name and individual PAN — the karta verifies the HUF's return.", 'कर्ता का नाम और व्यक्तिगत PAN डालें — HUF का रिटर्न कर्ता सत्यापित करता है।'),
                $b('The verification part of an HUF return is signed by the karta in the capacity "Karta".', 'HUF रिटर्न का सत्यापन कर्ता "Karta" की हैसियत से करता है।'), 'kartaName');
            if (N::pos($inc['salary']['gross'] ?? 0) > 0) {
                $this->add('huf_salary', 'warn', 'income', $b('Salary in an HUF return', 'HUF रिटर्न में सैलरी'),
                    $b('An HUF cannot earn salary — salary belongs to the member who works. It is left out of this return.', 'HUF सैलरी नहीं कमा सकता — सैलरी काम करने वाले सदस्य की होती है। इसे इस रिटर्न से बाहर रखा गया है।'), null, 'salary.gross');
            }
        }

        $fmtErr = [];
        if (!empty($p['mobile']) && !preg_match('/^[6-9][0-9]{9}$/', preg_replace('/^(\+91|91|0)/', '', preg_replace('/\D/', '', (string) $p['mobile'])))) {
            $fmtErr[] = $b('mobile must be a 10-digit Indian number', 'मोबाइल 10 अंकों का भारतीय नंबर होना चाहिए');
        }
        if (!empty($p['email']) && !filter_var($p['email'], FILTER_VALIDATE_EMAIL)) {
            $fmtErr[] = $b('email is not valid', 'ईमेल सही नहीं है');
        }
        if (!empty($p['pincode']) && !preg_match('/^[1-9][0-9]{5}$/', (string) $p['pincode'])) {
            $fmtErr[] = $b('PIN code must be 6 digits', 'पिन कोड 6 अंकों का होना चाहिए');
        }
        if (!empty($p['dob']) && strtotime((string) $p['dob']) === false) {
            $fmtErr[] = $b('date of birth is not a valid date', 'जन्मतिथि सही तारीख नहीं है');
        }
        if ($fmtErr) {
            $this->add('formats', 'error', 'personal', $b('Contact details format', 'संपर्क विवरण का फ़ॉर्मेट'),
                $b('Please correct: ' . implode('; ', array_column($fmtErr, 'en')) . '.', 'कृपया ठीक करें: ' . implode('; ', array_column($fmtErr, 'hi')) . '।'),
                $b('The e-filing schema rejects returns with badly formatted mobile, email or PIN code.', 'गलत फ़ॉर्मेट वाले मोबाइल, ईमेल या पिन कोड के साथ ई-फाइलिंग स्कीमा रिटर्न रिजेक्ट कर देता है।'), 'mobile');
        }

        $bank = (array) ($p['bank'] ?? []);
        $acc = preg_replace('/\s/', '', (string) ($bank['accountNo'] ?? ($p['accountNo'] ?? '')));
        $ifsc = strtoupper((string) ($bank['ifsc'] ?? ($p['ifsc'] ?? '')));
        $bankOk = preg_match('/^[0-9]{9,18}$/', $acc) && preg_match('/^[A-Z]{4}0[A-Z0-9]{6}$/', $ifsc);
        $this->add('bank', $bankOk ? 'pass' : 'error', 'personal', $b('Bank account for refund', 'रिफंड के लिए बैंक खाता'),
            $bankOk ? $b('Refund will be credited to A/c ending ' . substr($acc, -4) . " ($ifsc).", 'रिफंड खाता ' . substr($acc, -4) . " ($ifsc) में आएगा।")
                : $b('Add a valid bank account (9–18 digits) and IFSC (e.g. SBIN0001234).', 'सही बैंक खाता (9–18 अंक) और IFSC (जैसे SBIN0001234) जोड़ें।'),
            $b('At least one bank account is mandatory in every ITR, and refunds are paid only to an account pre-validated on the e-filing portal and linked to your PAN.', 'हर ITR में कम से कम एक बैंक खाता ज़रूरी है, और रिफंड केवल उसी खाते में आता है जो ई-फाइलिंग पोर्टल पर प्री-वैलिडेटेड और PAN से लिंक हो।'), 'bank.accountNo');

        $unanswered = ItrFormSelector::unanswered($a);
        $this->add('questions', $unanswered ? 'error' : 'pass', 'personal', $b('Profile questions', 'प्रोफ़ाइल सवाल'),
            $unanswered ? $b(count($unanswered) . ' question(s) unanswered: ' . implode(', ', $unanswered) . '.', count($unanswered) . ' सवाल बाकी: ' . implode(', ', $unanswered) . '।')
                : $b('All 8 questions answered.', 'सभी 8 सवालों के जवाब दिए गए।'),
            $b('These answers decide your ITR form and which schedules must be filled.', 'इन्हीं जवाबों से आपका ITR फ़ॉर्म और भरे जाने वाले शेड्यूल तय होते हैं।'), $unanswered[0] ?? null);

        // ==================== Filing window ====================
        $itrQ = $this->selector->select($f, false)['type'];
        $itrD = $this->selector->select($f, true)['type'];
        $cmp = $this->calc->compare(array_merge($f, ['itr_form' => $itrD]));
        $chosen = in_array($f['regime_choice'] ?? null, ['new', 'old'], true) ? $f['regime_choice'] : $cmp['best'];
        $res = $cmp[$chosen];
        $audit = (bool) $res['business']['audit_required'];
        $status = $years->status($fy, $today, $itrD, $audit);
        $due = $years->dueDate($fy, $itrD, $audit);
        if (!$Y['rules_known']) {
            $this->add('rules', 'warn', 'tax', $b('Tax rules for this year', 'इस वर्ष के टैक्स नियम'),
                $b('Rates for this year are not configured yet — the latest known rules were used.', 'इस वर्ष की दरें अभी कॉन्फ़िगर नहीं हैं — नवीनतम ज्ञात नियम लगाए गए।'), null, null);
        }
        match ($status) {
            'running' => $this->add('window', 'warn', 'summary', $b('Tax year still running', 'कर वर्ष अभी जारी है'),
                $b("The year ends on {$Y['year_end']}. Figures are an estimate; the return can be filed only after the year ends.", "वर्ष {$Y['year_end']} को खत्म होगा। आंकड़े अनुमान हैं; रिटर्न वर्ष खत्म होने के बाद ही फाइल होगा।"),
                $b('A return of income can be filed only after the end of the tax year.', 'आय का रिटर्न कर वर्ष समाप्त होने के बाद ही फाइल किया जा सकता है।')),
            'open' => $this->add('window', 'pass', 'summary', $b('Filing window', 'फाइलिंग की अवधि'), $b("Filing is open. Due date: $due.", "फाइलिंग खुली है। अंतिम तारीख: {$due}।")),
            'belated' => $this->add('window', 'warn', 'summary', $b('Belated return', 'विलंबित रिटर्न'),
                $b("The due date ($due) has passed. You can still file a belated return u/s 139(4) until {$Y['belated_date']}. Late fee u/s 234F: " . $inr($res['fee_234f']) . '.' . (($a['business'] ?? 'none') !== 'none' ? ' With business income the old regime is not available in a belated return unless Form 10-IEA was filed by the due date.' : ''), "अंतिम तारीख ($due) निकल चुकी है। धारा 139(4) में विलंबित रिटर्न {$Y['belated_date']} तक फाइल कर सकते हैं। लेट फीस 234F: " . $inr($res['fee_234f']) . '।' . (($a['business'] ?? 'none') !== 'none' ? ' बिज़नेस आय होने पर विलंबित रिटर्न में पुरानी व्यवस्था तभी मिलेगी जब फॉर्म 10-IEA अंतिम तारीख तक भरा गया हो।' : '')),
                $b('Late returns attract fee u/s 234F, interest u/s 234A, and some losses cannot be carried forward.', 'देर से रिटर्न पर 234F फीस, 234A ब्याज लगता है और कुछ घाटे आगे नहीं ले जा सकते।')),
            default => $this->add('window', 'error', 'summary', $b('Filing window closed', 'फाइलिंग की अवधि खत्म'),
                $b("The last date for a belated return ({$Y['belated_date']}) has passed. Only an updated return (ITR-U) can be filed now — not supported in the MVP.", "विलंबित रिटर्न की अंतिम तारीख ({$Y['belated_date']}) निकल चुकी है। अब केवल अपडेटेड रिटर्न (ITR-U) फाइल हो सकता है — MVP में उपलब्ध नहीं।"),
                $b('Sec 139(4) allows a belated return only up to 31 December after the year; after that only ITR-U u/s 139(8A) with additional tax.', 'धारा 139(4) में विलंबित रिटर्न वर्ष के बाद 31 दिसंबर तक ही; उसके बाद केवल 139(8A) में ITR-U, अतिरिक्त टैक्स के साथ।')),
        };

        // ==================== Step 2: documents ====================
        $missingDocs = [];
        $toReview = [];
        foreach (DocumentCatalog::ids() as $id) {
            $st = $docs[$id]['status'] ?? null;
            $slipsInstead = $id === 'form16' && in_array($docs['salaryslip']['status'] ?? null, ['extracted', 'confirmed'], true);
            if (DocumentCatalog::required($id, $a) && !$slipsInstead && !in_array($st, ['extracted', 'confirmed', 'not_applicable'], true)) {
                $missingDocs[] = DocumentCatalog::get($id)['name'];
            }
            if ($st === 'extracted') {
                $toReview[] = DocumentCatalog::get($id)['name'];
            }
        }
        $this->add('docs_required', $missingDocs ? 'error' : 'pass', 'documents', $b('Required documents', 'ज़रूरी दस्तावेज़'),
            $missingDocs ? $b('Please upload: ' . implode(', ', array_column($missingDocs, 'en')) . '.', 'कृपया अपलोड करें: ' . implode(', ', array_column($missingDocs, 'hi')) . '।')
                : $b('All required documents are available.', 'सभी ज़रूरी दस्तावेज़ उपलब्ध हैं।'),
            $b('Form 26AS and AIS are what the department already knows about you; filing without checking them is the most common reason for notices.', 'फॉर्म 26AS और AIS में वही है जो विभाग पहले से जानता है; इन्हें जाँचे बिना फाइल करना नोटिस का सबसे आम कारण है।'), null);
        if ($toReview) {
            $this->add('docs_review', 'warn', 'documents', $b('Review extracted data', 'निकाले गए डेटा की जाँच करें'),
                $b('Please check and confirm the figures the AI read from: ' . implode(', ', array_column($toReview, 'en')) . '.', 'AI ने जो आंकड़े पढ़े हैं, उन्हें जाँचकर कन्फ़र्म करें: ' . implode(', ', array_column($toReview, 'hi')) . '।'),
                $b('Automatic reading can make mistakes on scanned or unusual documents. You are responsible for the figures you file.', 'स्कैन किए या अलग फ़ॉर्मेट के दस्तावेज़ों में स्वचालित पढ़ाई गलती कर सकती है। फाइल किए आंकड़ों की ज़िम्मेदारी आपकी है।'));
        }
        $f16 = $d('form16');
        $as26 = $d('form26as');
        $ais = $d('ais');

        // ==================== Step 3: income ====================
        $neg = $this->negativeFields($inc);
        if ($neg) {
            $this->add('negative', 'error', 'income', $b('Negative amounts', 'ऋणात्मक राशि'),
                $b('These fields cannot be negative: ' . implode(', ', $neg) . '. Enter losses only where the form allows (e.g. business P&L).', 'ये फ़ील्ड ऋणात्मक नहीं हो सकते: ' . implode(', ', $neg) . '। घाटा केवल वहीं डालें जहाँ फ़ॉर्म अनुमति दे (जैसे बिज़नेस P&L)।'), null, $neg[0]);
        }
        $s = (array) ($inc['salary'] ?? []);
        if (!empty($a['salary'])) {
            $gross = N::pos($s['gross'] ?? 0);
            $this->add('salary_filled', $gross > 0 ? 'pass' : 'error', 'income', $b('Salary income', 'सैलरी आय'),
                $gross > 0 ? $b('Gross salary ' . $inr($gross) . ' entered.', 'कुल सैलरी ' . $inr($gross) . ' दर्ज है।')
                    : $b('You said you received salary / pension, but no salary is entered.', 'आपने बताया कि सैलरी / पेंशन मिली, पर कोई सैलरी दर्ज नहीं है।'),
                $b('Missing salary is the most common mismatch with Form 16 and AIS.', 'सैलरी छूटना Form 16 और AIS से सबसे आम मिसमैच है।'), 'salary.gross');
            if (N::pos($inc['taxesPaid']['tdsSalary'] ?? 0) > 0 && !preg_match('/^[A-Z]{4}[0-9]{5}[A-Z]$/', strtoupper((string) ($s['employerTan'] ?? ($f16['tan'] ?? ''))))) {
                $this->add('employer_tan', 'warn', 'income', $b('Employer TAN', 'नियोक्ता TAN'),
                    $b('TDS on salary is claimed but the employer TAN (e.g. BLRA12345E) is missing or invalid.', 'सैलरी पर TDS क्लेम है पर नियोक्ता का TAN (जैसे BLRA12345E) नहीं है या गलत है।'),
                    $b('Schedule TDS-1 needs the deductor TAN; without it the TDS credit is not matched.', 'शेड्यूल TDS-1 में कटौतीकर्ता का TAN ज़रूरी है; इसके बिना TDS क्रेडिट मैच नहीं होता।'), 'salary.employerTan');
            }
        }
        if ($f16 && $ais && N::pos($ais['salary'] ?? 0) > 0) {
            $diff = N::pos($s['gross'] ?? 0) - N::pos($ais['salary']);
            $ok = abs($diff) < 1;
            $this->add('sal_ais', $ok ? 'pass' : 'warn', 'income', $b('Salary: Form 16 ↔ AIS', 'सैलरी: फॉर्म 16 ↔ AIS'),
                $ok ? $b('Reported salary ' . $inr($s['gross'] ?? 0) . ' matches AIS exactly.', 'दर्ज सैलरी ' . $inr($s['gross'] ?? 0) . ' AIS से पूरी तरह मेल खाती है।')
                    : ($diff < 0
                        ? $b('Reported salary is ' . $inr(abs($diff)) . ' LESS than AIS. If you changed jobs, upload the other employer\'s Form 16 too.', 'दर्ज सैलरी AIS से ' . $inr(abs($diff)) . ' कम है। नौकरी बदली हो तो दूसरी कंपनी का Form 16 भी अपलोड करें।')
                        : $b('Reported salary is ' . $inr($diff) . ' MORE than AIS. Check for a duplicate Form 16, or the employer may not have filed its TDS return yet — keep the Form 16 figure if it is correct.', 'दर्ज सैलरी AIS से ' . $inr($diff) . ' ज़्यादा है। देखें कि कोई Form 16 दो बार तो नहीं जुड़ा, या हो सकता है नियोक्ता ने अभी TDS रिटर्न नहीं भरा — अगर Form 16 सही है तो वही रखें।')),
                $diff < 0
                    ? $b('The department compares your return line by line with AIS; a lower salary triggers an adjustment u/s 143(1)(a).', 'विभाग आपके रिटर्न की AIS से हर लाइन मिलाता है; कम सैलरी पर 143(1)(a) में एडजस्टमेंट होता है।')
                    : $b('Reporting more than AIS is not a problem for the department, but a duplicate entry would make you pay extra tax.', 'AIS से ज़्यादा दिखाना विभाग के लिए समस्या नहीं है, पर डुप्लिकेट एंट्री से आप ज़्यादा टैक्स भर देंगे।'), 'salary.gross');
        }

        // Salary slips without Form 16: are all months there?
        $slips = $docs['salaryslip'] ?? null;
        if (!empty($a['salary']) && !$f16 && $slips && in_array($slips['status'] ?? null, ['extracted', 'confirmed'], true)) {
            $months = (int) round((float) ($slips['data']['months'] ?? 0));
            $this->add('salary_slips', $months >= 12 ? 'pass' : 'warn', 'documents', $b('Salary slips', 'सैलरी स्लिप'),
                $months >= 12 ? $b("Salary slips for $months months were added up.", "$months महीनों की सैलरी स्लिप जोड़ी गईं।")
                    : $b("Only $months month(s) of salary slips were uploaded. Upload the remaining months or Form 16 — otherwise your salary will be under-reported.", "केवल $months महीने की सैलरी स्लिप अपलोड हुई हैं। बाकी महीने या फॉर्म 16 अपलोड करें — वरना सैलरी कम दिखेगी।"),
                $b('Salary must be reported for the whole year; AIS / 26AS show the full-year salary and TDS from your employer.', 'पूरे साल की सैलरी दिखानी होती है; AIS / 26AS में नियोक्ता की ओर से पूरे साल की सैलरी और TDS दिखता है।'), 'salary.gross');
        }
        $emps = array_values(array_filter((array) ($s['employers'] ?? []), 'is_array'));
        if (count($emps) > 1) {
            $badTan = array_filter($emps, fn ($e) => !preg_match('/^[A-Z]{4}[0-9]{5}[A-Z]$/', strtoupper((string) ($e['tan'] ?? ''))));
            $this->add('employers', $badTan ? 'warn' : 'pass', 'income', $b('More than one employer', 'एक से ज़्यादा नियोक्ता'),
                $b(count($emps) . ' Form 16s were combined. ' . ($badTan ? 'Some Form 16s have no valid TAN — check them in documents.' : 'Remember: each employer gave the ₹75,000 / ₹50,000 standard deduction and slab benefit separately, so extra tax is often payable.'), count($emps) . ' फॉर्म 16 जोड़े गए। ' . ($badTan ? 'कुछ फॉर्म 16 में सही TAN नहीं है — दस्तावेज़ों में जाँचें।' : 'ध्यान दें: हर नियोक्ता ने अलग से स्टैंडर्ड डिडक्शन और स्लैब का लाभ दिया होगा, इसलिए अक्सर अतिरिक्त टैक्स देना पड़ता है।')),
                $b('With two employers the TDS of each is calculated as if it were your only income, so the combined TDS is usually short.', 'दो नियोक्ता होने पर हर एक TDS ऐसे काटता है जैसे वही आपकी पूरी आय हो, इसलिए कुल TDS अक्सर कम पड़ता है।'), null);
        }

        // House property
        $props = TaxCalculator::properties($inc);
        if (in_array($a['houseProperty'] ?? 'none', ['one', 'multiple'], true) && !$props) {
            $this->add('hp_filled', 'error', 'income', $b('House property details', 'हाउस प्रॉपर्टी विवरण'),
                $b('You said you own a house, but no house-property details are entered (type, rent, home-loan interest).', 'आपने बताया कि मकान है, पर हाउस प्रॉपर्टी का विवरण (प्रकार, किराया, होम-लोन ब्याज) नहीं भरा।'),
                $b('Every house you own must be reported — a self-occupied house with no loan shows nil income but is still reported.', 'आपके हर मकान की जानकारी देनी होती है — बिना लोन के खुद रहने वाले मकान की आय शून्य होती है, फिर भी बताना ज़रूरी है।'), 'houseProperty.type');
        }
        foreach ($props as $i => $h) {
            if (($h['type'] ?? '') === 'let' && N::pos($h['rent'] ?? 0) <= 0) {
                $this->add("hp_rent_$i", 'warn', 'income', $b('Rent for let-out house', 'किराए पर दिए मकान का किराया'),
                    $b('A let-out house shows ₹0 rent. Enter the annual rent received (or choose self-occupied).', 'किराए पर दिए मकान का किराया ₹0 है। सालाना प्राप्त किराया दर्ज करें (या "खुद रहते हैं" चुनें)।'), null, "houseProperties.$i.rent");
            }
        }
        if (count(array_filter($props, fn ($h) => ($h['type'] ?? '') === 'self')) > $R['house_property']['max_self_occupied']) {
            $this->add('hp_sop', 'warn', 'income', $b('Self-occupied houses', 'खुद रहने वाले मकान'),
                $b('Only two houses can be treated as self-occupied; the rest are "deemed let-out" and taxed on expected rent.', 'केवल दो मकान "खुद रहने वाले" माने जा सकते हैं; बाकी "डीम्ड लेट-आउट" होकर अनुमानित किराए पर टैक्स होते हैं।'), null, 'houseProperties');
        }

        // Taxes paid vs 26AS
        if ($as26) {
            $claimed = N::pos($inc['taxesPaid']['tdsSalary'] ?? 0) + N::pos($inc['taxesPaid']['tdsOther'] ?? 0);
            $avail = N::pos($as26['tdsSalary'] ?? 0) + N::pos($as26['tdsBank'] ?? 0) + N::pos($as26['tdsBusiness'] ?? 0) + N::pos($as26['tdsOther'] ?? 0);
            $ok = $claimed <= $avail + 1;
            $this->add('tds', $ok ? 'pass' : 'error', 'income', $b('TDS claimed ↔ Form 26AS', 'क्लेम किया TDS ↔ फॉर्म 26AS'),
                $ok ? $b('TDS credit of ' . $inr($claimed) . ' is fully available in 26AS.' . ($avail - $claimed > 1 ? ' 26AS shows ' . $inr($avail - $claimed) . ' more — claim it if it belongs to this year.' : ''), $inr($claimed) . ' का TDS क्रेडिट 26AS में पूरी तरह उपलब्ध है।' . ($avail - $claimed > 1 ? ' 26AS में ' . $inr($avail - $claimed) . ' और है — इसी वर्ष का हो तो क्लेम करें।' : ''))
                    : $b('You are claiming ' . $inr($claimed) . ' but 26AS shows only ' . $inr($avail) . '. Excess credit will be rejected and become a demand.', 'आप ' . $inr($claimed) . ' क्लेम कर रहे हैं पर 26AS में केवल ' . $inr($avail) . ' है। अधिक क्रेडिट रिजेक्ट होकर डिमांड बन जाएगा।'),
                $b('CPC allows TDS credit only up to what is in Form 26AS / AIS against your PAN.', 'CPC केवल उतना TDS क्रेडिट देता है जितना आपके PAN पर फॉर्म 26AS / AIS में है।'), 'taxesPaid.tdsOther');
            $advClaimed = N::pos($inc['taxesPaid']['advanceTax'] ?? 0) + array_sum(array_map(fn ($x) => N::pos($x['amount'] ?? 0), (array) ($inc['taxesPaid']['advanceTaxPayments'] ?? [])));
            if ($advClaimed > N::pos($as26['advanceTax'] ?? 0) + 1) {
                $this->add('adv_26as', 'warn', 'income', $b('Advance tax ↔ 26AS', 'एडवांस टैक्स ↔ 26AS'),
                    $b('Advance tax entered (' . $inr($advClaimed) . ') is more than 26AS shows (' . $inr($as26['advanceTax'] ?? 0) . '). Check the challan (BSR code, date, serial no.).', 'दर्ज एडवांस टैक्स (' . $inr($advClaimed) . ') 26AS (' . $inr($as26['advanceTax'] ?? 0) . ') से ज़्यादा है। चालान (BSR कोड, तारीख, सीरियल नं.) जाँचें।'), null, 'taxesPaid.advanceTax');
            }
        }

        // AIS reconciliation
        $os = (array) ($inc['otherSources'] ?? []);
        $cg = (array) ($inc['capitalGains'] ?? []);
        if ($ais) {
            $rep = N::pos($os['savings'] ?? 0) + N::pos($os['fd'] ?? 0);
            $aisInt = N::pos($ais['savingsInterest'] ?? 0) + N::pos($ais['fdInterest'] ?? 0);
            $this->add('int', $rep >= $aisInt ? 'pass' : 'warn', 'income', $b('Interest income ↔ AIS', 'ब्याज आय ↔ AIS'),
                $rep >= $aisInt ? $b('All interest (' . $inr($aisInt) . ') reported in AIS is included.', 'AIS में दिखाया गया पूरा ब्याज (' . $inr($aisInt) . ') शामिल है।')
                    : $b('AIS shows ' . $inr($aisInt) . ' interest but you reported ' . $inr($rep) . '. Under-reporting can lead to a notice u/s 143(1).', 'AIS में ' . $inr($aisInt) . ' ब्याज है पर आपने ' . $inr($rep) . ' दर्ज किया। कम दिखाने पर 143(1) का नोटिस आ सकता है।'),
                $b('Interest is taxable even when no TDS is deducted, and banks report it to the department.', 'TDS न कटे तब भी ब्याज टैक्सेबल है, और बैंक इसकी जानकारी विभाग को देते हैं।'), 'otherSources.fd');
            if (N::pos($ais['dividend'] ?? 0) > N::pos($os['dividend'] ?? 0)) {
                $this->add('div', 'warn', 'income', $b('Dividend income', 'डिविडेंड आय'),
                    $b('AIS shows ' . $inr($ais['dividend']) . ' dividend; you reported ' . $inr($os['dividend'] ?? 0) . '.', 'AIS में ' . $inr($ais['dividend']) . ' डिविडेंड है; दर्ज ' . $inr($os['dividend'] ?? 0) . '।'),
                    $b('Dividends are fully taxable at slab rates since 2020-21.', '2020-21 से डिविडेंड पूरी तरह स्लैब रेट पर टैक्सेबल है।'), 'otherSources.dividend');
            }
            $cgRep = N::n($cg['ltcg112A'] ?? 0) + N::n($cg['stcg111A'] ?? 0) + N::n($cg['ltcgOther'] ?? 0) + N::n($cg['stcgOther'] ?? 0) + N::n($cg['other'] ?? 0);
            if (N::pos($ais['equitySale'] ?? 0) > 0) {
                $this->add('cg', $cgRep != 0 ? 'pass' : 'error', 'income', $b('Share / MF sale in AIS', 'AIS में शेयर / MF बिक्री'),
                    $cgRep != 0 ? $b('Capital gains of ' . $inr($cgRep) . ' reported against sale of ' . $inr($ais['equitySale']) . '.', $inr($ais['equitySale']) . ' की बिक्री पर ' . $inr($cgRep) . ' कैपिटल गेन दर्ज है।')
                        : $b('AIS shows sale of securities worth ' . $inr($ais['equitySale']) . ', but no capital gains are reported. Add it — the department already knows.', 'AIS में ' . $inr($ais['equitySale']) . ' की सिक्योरिटीज़ बिक्री दिख रही है, पर कैपिटल गेन दर्ज नहीं है। इसे जोड़ें — विभाग को पहले से पता है।'),
                    $b('Every sale must be reported, even at a loss — a loss reported in time can be carried forward for 8 years.', 'हर बिक्री दिखानी होती है, घाटा हो तब भी — समय पर दिखाया घाटा 8 साल तक आगे ले जा सकते हैं।'), 'capitalGains.ltcg112A');
            }
            if (N::pos($ais['rentReceived'] ?? 0) > 0 && !array_filter($props, fn ($h) => in_array($h['type'] ?? '', ['let', 'deemed'], true))) {
                $this->add('rent_ais', 'warn', 'income', $b('Rent received in AIS', 'AIS में प्राप्त किराया'),
                    $b('AIS shows rent of ' . $inr($ais['rentReceived']) . ' but no let-out property is reported.', 'AIS में ' . $inr($ais['rentReceived']) . ' किराया दिख रहा है पर कोई किराए का मकान दर्ज नहीं है।'), null, 'houseProperty.type');
            }
        }
        if (!empty($a['capitalGains']) && (N::n($cg['ltcg112A'] ?? 0) + N::n($cg['stcg111A'] ?? 0) + N::n($cg['ltcgOther'] ?? 0) + N::n($cg['stcgOther'] ?? 0) + N::n($cg['other'] ?? 0) + N::n($cg['vda'] ?? 0)) == 0) {
            $this->add('cg_filled', 'warn', 'income', $b('Capital gains missing', 'कैपिटल गेन नहीं भरा'),
                $b('You said you sold shares / MF / property / crypto, but no gain or loss is entered.', 'आपने बताया कि शेयर / MF / प्रॉपर्टी / क्रिप्टो बेचा, पर कोई गेन या लॉस दर्ज नहीं है।'), null, 'capitalGains.ltcg112A');
        }

        // ---------------- Business / profession ----------------
        $mode = $a['business'] ?? 'none';
        if ($mode !== 'none') {
            $bz = (array) ($inc['business'] ?? []);
            $bi = $res['business'];
            $ch = $bi['checks'];
            $receipts = $mode === 'presumptive' ? N::pos($bz['adDigital'] ?? 0) + N::pos($bz['adCash'] ?? 0) + N::pos($bz['adaReceipts'] ?? 0) : N::pos($bz['turnover'] ?? 0);

            if ($receipts <= 0 && $bi['ae_income'] <= 0) {
                $this->add('biz_empty', 'error', 'income', $b('Business income missing', 'बिज़नेस आय नहीं भरी'),
                    $b('You said you have business / professional income, but no turnover or receipts are entered.', 'आपने बताया कि बिज़नेस / प्रोफेशनल आय है, पर कोई टर्नओवर या प्राप्ति नहीं भरी गई।'), null, $mode === 'presumptive' ? 'business.adaReceipts' : 'business.turnover');
            }
            if (!empty($bz['gstin']) && !preg_match('/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/', strtoupper((string) $bz['gstin']))) {
                $this->add('gstin', 'error', 'income', $b('GSTIN format', 'GSTIN फ़ॉर्मेट'), $b('GSTIN must be 15 characters like 29ABCDE1234F1Z5.', 'GSTIN 15 अक्षरों का होना चाहिए, जैसे 29ABCDE1234F1Z5।'), null, 'business.gstin');
            }
            if ($ais) {
                $aisBiz = N::pos($ais['professionalFees194J'] ?? 0) + N::pos($ais['contractReceipts194C'] ?? 0);
                if ($aisBiz > 0) {
                    $ok = $receipts >= $aisBiz;
                    $this->add('biz_ais', $ok ? 'pass' : 'error', 'income', $b('Business receipts ↔ AIS', 'बिज़नेस प्राप्तियाँ ↔ AIS'),
                        $ok ? $b('Reported receipts ' . $inr($receipts) . ' cover the ' . $inr($aisBiz) . ' shown in AIS (194J / 194C).', 'दर्ज प्राप्तियाँ ' . $inr($receipts) . ' AIS में दिखे ' . $inr($aisBiz) . ' (194J / 194C) को कवर करती हैं।')
                            : $b('AIS shows ' . $inr($aisBiz) . ' of fees / contract receipts, but you reported only ' . $inr($receipts) . '. Report at least the AIS amount.', 'AIS में ' . $inr($aisBiz) . ' की फीस / ठेका प्राप्तियाँ हैं, पर आपने केवल ' . $inr($receipts) . ' दर्ज किया। कम से कम AIS की राशि दर्ज करें।'),
                        $b('Clients report payments with TDS u/s 194J / 194C; lower receipts in the ITR is a direct mismatch.', 'क्लाइंट 194J / 194C में TDS के साथ भुगतान रिपोर्ट करते हैं; ITR में कम प्राप्ति सीधा मिसमैच है।'), $mode === 'presumptive' ? 'business.adaReceipts' : 'business.turnover');
                }
            }
            $gst = $d('gst');
            if ($gst && N::pos($gst['turnover'] ?? 0) > 0) {
                $gt = N::pos($gst['turnover']);
                $diff = $receipts - $gt;
                $tol = max(1000, 0.01 * $gt);
                $st = abs($diff) <= $tol ? 'pass' : ($diff < 0 ? 'error' : 'warn');
                $this->add('gst', $st, 'income', $b('Turnover ↔ GST returns', 'टर्नओवर ↔ GST रिटर्न'),
                    $st === 'pass' ? $b('Turnover matches GST returns (' . $inr($gt) . ').', 'टर्नओवर GST रिटर्न (' . $inr($gt) . ') से मेल खाता है।')
                        : ($diff < 0 ? $b('GST returns show ' . $inr($gt) . ' but the ITR shows ' . $inr($receipts) . '. Lower turnover than GST is a common notice trigger.', 'GST रिटर्न में ' . $inr($gt) . ' है पर ITR में ' . $inr($receipts) . '। GST से कम टर्नओवर पर अक्सर नोटिस आता है।')
                            : $b('ITR turnover is ' . $inr($diff) . ' higher than GST (' . $inr($gt) . '). Fine if part of it is exempt / non-GST income — keep the reason ready.', 'ITR टर्नओवर GST (' . $inr($gt) . ') से ' . $inr($diff) . ' ज़्यादा है। अगर कुछ हिस्सा छूट / गैर-GST आय है तो ठीक है — कारण तैयार रखें।')),
                    $b('The department matches ITR turnover with GSTR-1 / 3B data.', 'विभाग ITR टर्नओवर को GSTR-1 / 3B डेटा से मिलाता है।'), $mode === 'presumptive' ? 'business.adDigital' : 'business.turnover');
            }
            if ($ch['ad']) {
                $this->add('44ad', $ch['ad']['ok'] ? 'pass' : 'error', 'income', $b('44AD turnover limit', '44AD टर्नओवर सीमा'),
                    $ch['ad']['ok'] ? $b('Turnover ' . $inr($ch['ad']['turnover']) . ' is within the ' . $inr($ch['ad']['limit']) . ' limit.', 'टर्नओवर ' . $inr($ch['ad']['turnover']) . ' सीमा ' . $inr($ch['ad']['limit']) . ' के अंदर है।')
                        : $b('Turnover ' . $inr($ch['ad']['turnover']) . ' exceeds ' . $inr($ch['ad']['limit']) . '. 44AD is not available — choose "maintain books" in step 1 (ITR-3).', 'टर्नओवर ' . $inr($ch['ad']['turnover']) . ' सीमा ' . $inr($ch['ad']['limit']) . ' से अधिक है। 44AD उपलब्ध नहीं — चरण 1 में "खाते रखता हूँ" चुनें (ITR-3)।'),
                    $b('44AD: ₹2 crore limit, raised to ₹3 crore when cash receipts are at most 5% of turnover.', '44AD: ₹2 करोड़ की सीमा, नकद प्राप्ति 5% तक हो तो ₹3 करोड़।'), 'answers.business');
            }
            if ($ch['ada']) {
                $this->add('44ada', $ch['ada']['ok'] ? 'pass' : 'error', 'income', $b('44ADA receipts limit', '44ADA प्राप्ति सीमा'),
                    $ch['ada']['ok'] ? $b('Professional receipts ' . $inr($ch['ada']['turnover']) . ' are within the ' . $inr($ch['ada']['limit']) . ' limit.', 'प्रोफेशनल प्राप्तियाँ ' . $inr($ch['ada']['turnover']) . ' सीमा ' . $inr($ch['ada']['limit']) . ' के अंदर हैं।')
                        : $b('Receipts ' . $inr($ch['ada']['turnover']) . ' exceed ' . $inr($ch['ada']['limit']) . '. 44ADA is not available — choose "maintain books" in step 1 (ITR-3).', 'प्राप्तियाँ ' . $inr($ch['ada']['turnover']) . ' सीमा ' . $inr($ch['ada']['limit']) . ' से अधिक हैं। 44ADA उपलब्ध नहीं — चरण 1 में "खाते रखता हूँ" चुनें (ITR-3)।'),
                    $b('44ADA: ₹50 lakh limit, raised to ₹75 lakh when cash receipts are at most 5%.', '44ADA: ₹50 लाख की सीमा, नकद प्राप्ति 5% तक हो तो ₹75 लाख।'), 'answers.business');
            }
            if ($ch['ae'] && !$ch['ae']['ok']) {
                $this->add('44ae', 'error', 'income', $b('44AE vehicle limit', '44AE वाहन सीमा'),
                    $b('44AE allows at most ' . $ch['ae']['limit'] . ' goods vehicles; you have ' . $ch['ae']['vehicles'] . '.', '44AE में अधिकतम ' . $ch['ae']['limit'] . ' मालवाहक वाहन; आपके पास ' . $ch['ae']['vehicles'] . ' हैं।'), null, 'business.aeVehicles');
            }
            if (($ch['ad']['declared_low'] ?? false) || ($ch['ada']['declared_low'] ?? false)) {
                $this->add('lowprofit', 'warn', 'income', $b('Profit below presumptive rate', 'अनुमानित दर से कम मुनाफ़ा'),
                    $b('Declared profit was below the presumptive minimum, so the minimum has been used. Lower profit needs books of accounts (ITR-3) and a tax audit if income exceeds the basic exemption.', 'घोषित मुनाफ़ा अनुमानित न्यूनतम से कम था, इसलिए न्यूनतम लिया गया। कम मुनाफ़े के लिए खाते (ITR-3) और मूल छूट से अधिक आय पर टैक्स ऑडिट ज़रूरी।'),
                    $b('Sec 44AD(5) / 44ADA(4): declaring less than the presumptive profit requires books and audit u/s 44AB.', 'धारा 44AD(5) / 44ADA(4): अनुमानित से कम मुनाफ़ा दिखाने पर खाते और 44AB ऑडिट ज़रूरी।'), 'business.adDeclared');
            }
            if ($ch['audit']) {
                $req = $ch['audit']['required'];
                $this->add('audit', $req ? 'warn' : 'pass', 'income', $b('Tax audit (44AB)', 'टैक्स ऑडिट (44AB)'),
                    $req ? $b('A CA must audit your books (Form 3CA/3CB + 3CD) — turnover ' . $inr($ch['audit']['turnover']) . ($ch['audit']['limit'] ? ' is above ' . $inr($ch['audit']['limit']) : ' with profit below the presumptive rate') . ". The due date becomes {$Y['due_dates']['audit']}. We prepare the ITR; the audit report is uploaded by the CA.", 'CA से खातों का ऑडिट ज़रूरी (फॉर्म 3CA/3CB + 3CD) — टर्नओवर ' . $inr($ch['audit']['turnover']) . ($ch['audit']['limit'] ? ' सीमा ' . $inr($ch['audit']['limit']) . ' से अधिक' : ', अनुमानित दर से कम मुनाफ़ा') . "। अंतिम तारीख {$Y['due_dates']['audit']} होगी। ITR हम तैयार करेंगे; ऑडिट रिपोर्ट CA अपलोड करेगा।")
                        : $b('Turnover ' . $inr($ch['audit']['turnover']) . ' is within ' . $inr($ch['audit']['limit']) . ' — no tax audit needed.', 'टर्नओवर ' . $inr($ch['audit']['turnover']) . ' सीमा ' . $inr($ch['audit']['limit']) . ' के अंदर — टैक्स ऑडिट की ज़रूरत नहीं।'),
                    $b('Business: ₹1 crore (₹10 crore if cash ≤ 5%). Profession: ₹50 lakh. Penalty u/s 271B for not getting audited.', 'बिज़नेस: ₹1 करोड़ (नकद ≤ 5% हो तो ₹10 करोड़)। प्रोफेशन: ₹50 लाख। ऑडिट न कराने पर 271B में पेनल्टी।'), 'business.turnover');
            }
            if ($mode === 'regular' && !$d('books')) {
                $this->add('books', 'warn', 'documents', $b('Books of accounts', 'खाते (बुक्स)'),
                    $b('ITR-3 figures were typed in without a P&L / balance sheet. Upload them so the numbers can be verified.', 'ITR-3 के आंकड़े बिना P&L / बैलेंस शीट के भरे गए। सत्यापन के लिए इन्हें अपलोड करें।'), null, null);
            }
            if ($chosen === 'old') {
                $this->add('10iea', 'warn', 'tax', $b('Form 10-IEA for old regime', 'पुरानी व्यवस्था हेतु फॉर्म 10-IEA'),
                    $b("With business income the old regime is allowed only if Form 10-IEA is filed on the portal by the due date ($due). Without it the new regime applies.", "बिज़नेस आय होने पर पुरानी व्यवस्था तभी मिलेगी जब अंतिम तारीख ($due) तक पोर्टल पर फॉर्म 10-IEA भरा जाए। वरना नई व्यवस्था लागू होगी।"),
                    $b('Sec 115BAC(6): business taxpayers opt out of the new regime through Form 10-IEA, and can come back to the old regime only once.', 'धारा 115BAC(6): बिज़नेस करदाता फॉर्म 10-IEA से नई व्यवस्था से बाहर होते हैं, और वापस पुरानी व्यवस्था में केवल एक बार आ सकते हैं।'), 'regime');
            }
        }

        // ITR form: questionnaire vs data
        $rank = ['ITR-1' => 1, 'ITR-4' => 2, 'ITR-2' => 3, 'ITR-3' => 4];
        if ($itrQ === $itrD) {
            $this->add('itr', 'pass', 'personal', $b('Correct ITR form', 'सही ITR फ़ॉर्म'),
                $b("$itrD fits all your income sources.", "$itrD आपकी सभी आय के लिए सही है।"), null, null);
        } elseif (($rank[$itrD] ?? 0) < ($rank[$itrQ] ?? 0)) {
            // figures fit a simpler form than the answers suggested (e.g. LTCG u/s 112A within ₹1.25 lakh in ITR-1) — nothing to fix
            $this->add('itr', 'pass', 'personal', $b('Correct ITR form', 'सही ITR फ़ॉर्म'),
                $b("Your answers pointed to $itrQ, but your actual figures fit the simpler $itrD, so $itrD is used. Nothing to do.", "आपके जवाबों से $itrQ लग रहा था, पर आपके असली आंकड़े आसान $itrD में फिट होते हैं, इसलिए $itrD लिया गया है। कुछ करने की ज़रूरत नहीं।"),
                $b('A return in the wrong form is "defective" u/s 139(9) and must be filed again.', 'गलत फ़ॉर्म में भरा रिटर्न धारा 139(9) में "डिफेक्टिव" होता है और दोबारा भरना पड़ता है।'), null);
        } else {
            $this->add('itr', 'warn', 'personal', $b('Correct ITR form', 'सही ITR फ़ॉर्म'),
                $b("Your figures need $itrD (your answers suggested $itrQ), so we switched to $itrD. Please check your answers in step 1 so they match your income.", "आपके आंकड़ों के लिए $itrD ज़रूरी है (जवाबों से $itrQ लग रहा था), इसलिए $itrD कर दिया गया है। कृपया चरण 1 के जवाब जाँच लें ताकि वे आपकी आय से मेल खाएँ।"),
                $b('A return in the wrong form is "defective" u/s 139(9) and must be filed again.', 'गलत फ़ॉर्म में भरा रिटर्न धारा 139(9) में "डिफेक्टिव" होता है और दोबारा भरना पड़ता है।'), null);
        }

        // HRA
        $rentPaid = N::pos($s['rentPaid'] ?? 0);
        if ($rentPaid > 0 && $chosen === 'old' && !$d('rent')) {
            $this->add('hra', 'warn', 'documents', $b('HRA proof', 'HRA प्रमाण'),
                $b('HRA claimed without rent receipts uploaded. Keep proofs ready.', 'किराया रसीद अपलोड किए बिना HRA क्लेम किया गया है। प्रमाण तैयार रखें।'), null, null);
        }
        $llPan = strtoupper((string) ($s['landlordPan'] ?? ($d('rent')['landlordPan'] ?? '')));
        if ($rentPaid > $R['hra']['landlord_pan_rent_limit'] && $chosen === 'old' && !preg_match('/^[A-Z]{5}[0-9]{4}[A-Z]$/', $llPan)) {
            $this->add('llpan', 'warn', 'income', $b('Landlord PAN', 'मकान-मालिक PAN'),
                $b('Rent above ₹1 lakh a year needs the landlord\'s PAN to claim HRA.', '₹1 लाख सालाना से अधिक किराये पर HRA के लिए मकान-मालिक का PAN ज़रूरी है।'), null, 'salary.landlordPan');
        }
        if (N::pos($ded['gg80Rent'] ?? 0) > 0 && N::pos($s['hraReceived'] ?? 0) > 0) {
            $this->add('80gg_hra', 'error', 'deductions', $b('80GG with HRA', 'HRA के साथ 80GG'),
                $b('80GG (rent deduction) cannot be claimed when you receive HRA. Remove one of them.', 'HRA मिलने पर 80GG (किराया कटौती) नहीं मिलती। दोनों में से एक हटाएँ।'), null, 'deductions.gg80Rent');
        }

        // ==================== Step 4: deductions ====================
        $old = $cmp['old'];
        $dd = $old['deduction_detail']['by_section'];
        $c80 = (float) ($dd['80C']['claimed'] ?? 0);
        if ($c80 > $R['deductions']['80C_aggregate']) {
            $this->add('80c', 'pass', 'deductions', $b('80C limit applied', '80C सीमा लागू'),
                $b('You entered ' . $inr($c80) . ' under 80C; only ₹1,50,000 is allowed — we capped it automatically.', 'आपने 80C में ' . $inr($c80) . ' दर्ज किया; केवल ₹1,50,000 की अनुमति है — हमने अपने-आप सीमित कर दिया।'));
        }
        if ((N::pos($ded['d80Self'] ?? 0) + N::pos($ded['d80Parents'] ?? 0)) > 0) {
            if (!empty($ded['d80PaidInCash'])) {
                $this->add('80d_cash', 'error', 'deductions', $b('80D paid in cash', '80D नकद भुगतान'),
                    $b('Health-insurance premium paid in cash is not deductible (only preventive check-up up to ₹5,000 may be paid in cash).', 'नकद में भरा स्वास्थ्य बीमा प्रीमियम कटौती योग्य नहीं (केवल ₹5,000 तक की प्रिवेंटिव जाँच नकद में चल सकती है)।'), null, 'deductions.d80Self');
            } elseif (!$d('health') && $chosen === 'old') {
                $this->add('80d', 'warn', 'documents', $b('80D proof', '80D प्रमाण'),
                    $b('Health premium claimed without receipt. Keep the policy receipt ready.', 'रसीद के बिना स्वास्थ्य प्रीमियम क्लेम किया है। पॉलिसी रसीद तैयार रखें।'), null, null);
            }
        }
        if (($dd['80G']['cash_rejected'] ?? 0) > 0) {
            $this->add('80g_cash', 'warn', 'deductions', $b('Cash donation not allowed', 'नकद दान मान्य नहीं'),
                $b('Cash donations above ₹2,000 (' . $inr($dd['80G']['cash_rejected']) . ') are not deductible and were ignored.', '₹2,000 से अधिक नकद दान (' . $inr($dd['80G']['cash_rejected']) . ') कटौती योग्य नहीं, इसलिए हटा दिया गया।'), null, 'deductions.donations80G');
        }
        if ($res['age'] >= $R['senior_age'] && N::pos($os['savings'] ?? 0) > 0) {
            $this->add('80ttb', 'pass', 'deductions', $b('80TTB for senior citizens', 'वरिष्ठ नागरिक हेतु 80TTB'),
                $b('As you are 60+, 80TTB (up to ₹50,000 on all bank interest) is applied instead of 80TTA.', 'आप 60+ हैं, इसलिए 80TTA की जगह 80TTB (सभी बैंक ब्याज पर ₹50,000 तक) लगाया गया।'));
        }

        // ==================== Step 5: tax ====================
        $this->add('regime', $chosen === $cmp['best'] ? 'pass' : 'warn', 'tax', $b('Tax regime', 'टैक्स व्यवस्था'),
            $chosen === $cmp['best'] ? $b(($chosen === 'new' ? 'New' : 'Old') . ' regime selected — the cheaper option for you.', ($chosen === 'new' ? 'नई' : 'पुरानी') . ' व्यवस्था चुनी गई — आपके लिए सस्ता विकल्प।')
                : $b("You chose the $chosen regime, which costs " . $inr($cmp['saving']) . " more than the {$cmp['best']} regime.", 'आपकी चुनी व्यवस्था ' . $inr($cmp['saving']) . ' महँगी है। ' . ($cmp['best'] === 'new' ? 'नई' : 'पुरानी') . ' व्यवस्था बेहतर है।'),
            $b('Salaried people can choose the regime every year in the ITR itself.', 'सैलरी वाले हर साल ITR में ही व्यवस्था चुन सकते हैं।'), 'regime');

        if ($res['interest']['total_interest'] > 0) {
            $I = $res['interest'];
            $this->add('interest', 'warn', 'tax', $b('Interest u/s 234A/B/C', 'धारा 234A/B/C का ब्याज'),
                $b('Interest of ' . $inr($I['total_interest']) . ' is added (234A ' . $inr($I['234A']['amount']) . ', 234B ' . $inr($I['234B']['amount']) . ', 234C ' . $inr($I['234C']['amount']) . ').', $inr($I['total_interest']) . ' ब्याज जोड़ा गया (234A ' . $inr($I['234A']['amount']) . ', 234B ' . $inr($I['234B']['amount']) . ', 234C ' . $inr($I['234C']['amount']) . ')।'),
                $b('234B/234C apply when tax after TDS is ₹10,000 or more and advance tax was not paid on time; 234A applies when the return is filed after the due date with tax unpaid.', '234B/234C तब लगते हैं जब TDS के बाद टैक्स ₹10,000 या अधिक हो और एडवांस टैक्स समय पर न भरा हो; 234A तब जब देय टैक्स के साथ रिटर्न अंतिम तारीख के बाद भरा जाए।'), 'taxesPaid.advanceTax');
        }
        if ($res['balance'] > 0) {
            $this->add('pay', 'warn', 'tax', $b('Tax payable', 'देय टैक्स'),
                $b($inr($res['balance']) . ' is payable. Pay self-assessment tax (Challan ITNS 280, minor head 300) before filing and enter the challan details.', $inr($res['balance']) . ' देय है। फाइलिंग से पहले सेल्फ-असेसमेंट टैक्स (चालान ITNS 280, माइनर हेड 300) भरें और चालान विवरण दर्ज करें।'),
                $b('A return filed without paying the tax due is treated as defective u/s 139(9).', 'देय टैक्स भरे बिना फाइल किया रिटर्न धारा 139(9) में डिफेक्टिव माना जाता है।'), 'taxesPaid.selfAssessment');
        } elseif ($res['refund'] > 0) {
            $this->add('refund', 'pass', 'tax', $b('Refund', 'रिफंड'),
                $b('Estimated refund: ' . $inr($res['refund']) . '.', 'अनुमानित रिफंड: ' . $inr($res['refund']) . '।'));
        }

        if (empty($a['salary']) && $mode === 'none' && N::pos($os['savings'] ?? 0) + N::pos($os['fd'] ?? 0) + N::pos($os['dividend'] ?? 0) <= 0 && !$props) {
            $this->add('empty', 'warn', 'income', $b('Income looks low', 'आय कम दिख रही है'),
                $b('Very little income reported — double-check your sources.', 'बहुत कम आय दर्ज है — अपने स्रोत दोबारा जाँचें।'), null, null);
        }
        if ($res['gross_total_income'] <= $res['basic_exemption']) {
            $this->add('below_exemption', 'pass', 'tax', $b('Filing optional', 'फाइलिंग वैकल्पिक'),
                $b('Your income is below the basic exemption limit, so filing is optional — but filing is still recommended to claim refunds and keep a record.', 'आपकी आय मूल छूट सीमा से कम है, इसलिए फाइलिंग वैकल्पिक है — फिर भी रिफंड और रिकॉर्ड के लिए फाइल करना बेहतर है।'));
        }

        return $this->result($cmp, $chosen, $itrD, $status, $due);
    }

    private function result(array $cmp, string $chosen, string $itr, string $status, string $due): array
    {
        $errors = count(array_filter($this->C, fn ($c) => $c['status'] === 'error'));
        $warns = count(array_filter($this->C, fn ($c) => $c['status'] === 'warn'));

        // errors first, then warnings, then passes
        $order = ['error' => 0, 'warn' => 1, 'pass' => 2];
        $checks = $this->C;
        usort($checks, fn ($x, $y) => [$order[$x['status']], $x['step']] <=> [$order[$y['status']], $y['step']]);

        return [
            'checks' => $checks,
            'health_score' => self::score($this->C),
            'errors' => $errors,
            'warnings' => $warns,
            'passed' => count($this->C) - $errors - $warns,
            'can_proceed' => $errors === 0,
            'itr_form' => $itr,
            'regime' => $chosen,
            'filing_status' => $status,
            'due_date' => $due,
        ];
    }

    public static function score(array $checks): int
    {
        $s = 100;
        foreach ($checks as $c) {
            $s -= $c['status'] === 'error' ? 15 : ($c['status'] === 'warn' ? 5 : 0);
        }

        return max(0, $s);
    }

    /** Fields where a negative number makes no sense. */
    private function negativeFields(array $inc): array
    {
        $bad = [];
        $scan = [
            'salary' => ['gross', 'basic', 'hraReceived', 'rentPaid', 'profTax', 'perquisites'],
            'otherSources' => ['savings', 'fd', 'dividend', 'other', 'familyPension', 'winnings', 'agricultural'],
            'taxesPaid' => ['tdsSalary', 'tdsOther', 'tcs', 'advanceTax', 'selfAssessment'],
            'business' => ['adDigital', 'adCash', 'adaReceipts', 'adaCash', 'turnover', 'turnoverCash', 'expenses', 'depreciation'],
        ];
        foreach ($scan as $sec => $keys) {
            foreach ($keys as $k) {
                if (isset($inc[$sec][$k]) && N::n($inc[$sec][$k]) < 0) {
                    $bad[] = "$sec.$k";
                }
            }
        }

        return $bad;
    }
}
