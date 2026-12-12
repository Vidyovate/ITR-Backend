<?php

namespace App\Services\Ai;

use App\Tax\Num as N;

/**
 * Free, offline "AI CA": intent matching (English, Hindi, Hinglish) + the user's
 * live numbers. Used when no LLM is configured, and as a fallback.
 */
class RuleBasedCa
{
    public const SUGGESTIONS = [
        'personal' => [['Which ITR form do I need?', 'मुझे कौन-सा ITR फ़ॉर्म भरना है?'], ['Why do you need my bank account?', 'बैंक खाता क्यों चाहिए?'], ['What is still missing?', 'अभी क्या बाकी है?']],
        'documents' => [['What is Form 16?', 'फॉर्म 16 क्या है?'], ['What is AIS and TIS?', 'AIS और TIS क्या है?'], ['How do I download 26AS?', '26AS कैसे डाउनलोड करें?']],
        'income' => [['Is FD interest taxable?', 'क्या FD ब्याज पर टैक्स लगता है?'], ['How is HRA calculated?', 'HRA कैसे गिना जाता है?'], ['Tax on shares I sold?', 'बेचे गए शेयर पर टैक्स?']],
        'business' => [['What is 44ADA?', '44ADA क्या है?'], ['Do I need a tax audit?', 'क्या मुझे टैक्स ऑडिट चाहिए?'], ['Do I have to pay advance tax?', 'क्या एडवांस टैक्स भरना होगा?']],
        'deductions' => [['How can I save more tax?', 'और टैक्स कैसे बचाऊँ?'], ['What is 80C?', '80C क्या है?'], ['What is 80D?', '80D क्या है?']],
        'tax' => [['Explain old vs new regime', 'पुरानी बनाम नई व्यवस्था समझाएँ'], ['Which regime is better for me?', 'मेरे लिए कौन-सी व्यवस्था बेहतर है?'], ['Why is interest added?', 'ब्याज क्यों जुड़ा?']],
        'validation' => [['What is still missing?', 'अभी क्या बाकी है?'], ['Will I get a tax notice?', 'क्या मुझे टैक्स नोटिस आएगा?'], ['What is 26AS?', '26AS क्या है?']],
        'summary' => [['What is the last date to file?', 'फाइल करने की अंतिम तारीख क्या है?'], ['How do I upload the JSON?', 'JSON कैसे अपलोड करें?'], ['How do I e-verify?', 'ई-वेरिफ़ाई कैसे करें?']],
    ];

    /**
     * Language the user typed in: 'hi' for Devanagari or Hinglish (Roman Hindi), 'en' for English, null if unclear.
     */
    public static function detectLang(string $text): ?string
    {
        if (preg_match('/\p{Devanagari}/u', $text)) {
            return 'hi';
        }
        $words = preg_split('/[^a-z]+/', strtolower($text), -1, PREG_SPLIT_NO_EMPTY);
        $hinglish = ['kya', 'kyu', 'kyun', 'kyon', 'kitna', 'kitni', 'kitne', 'kaise', 'kaisa', 'kab', 'kaun', 'kaunsa', 'kahan', 'mera', 'meri', 'mere', 'mujhe', 'hai', 'hain', 'nahi', 'nhi', 'karna', 'krna', 'karu', 'karun', 'aur', 'batao', 'bataye', 'chahiye', 'hoga', 'hogi', 'raha', 'rha', 'kuch', 'abhi', 'wala', 'wali', 'bhi', 'toh', 'ko', 'ka', 'ki', 'ke', 'se', 'me', 'mein', 'paisa', 'bacha', 'bachaye', 'bharna', 'bhare'];
        $hits = count(array_intersect($words, $hinglish));

        return $hits >= 2 ? 'hi' : ($words ? 'en' : null);
    }

    /**
     * @param array $ctx from ContextBuilder::build()
     * @return array{en:string,hi:string}
     */
    public function reply(string $question, array $ctx): array
    {
        $q = mb_strtolower($question);
        $has = function (string ...$w) use ($q) {
            foreach ($w as $x) {
                if (str_contains($q, mb_strtolower($x))) {
                    return true;
                }
            }

            return false;
        };
        $inr = fn ($v) => N::inr((float) $v);
        $cmp = $ctx['comparison'] ?? null;
        $itr = $ctx['itr'] ?? null;
        $biz = $ctx['business'] ?? null;
        $checks = $ctx['checks'] ?? [];
        $due = $ctx['due_date'] ?? null;
        $year = $ctx['year_label'] ?? ['en' => 'this year', 'hi' => 'इस वर्ष'];

        // explain a specific check (from the "Why?" button)
        if ($has('explain:', 'समझाएँ:', 'why:')) {
            foreach ($checks as $c) {
                if (str_contains($q, mb_strtolower($c['id'])) || str_contains($q, mb_strtolower($c['title']['en'])) || str_contains($q, $c['title']['hi'])) {
                    return $this->explainCheck($c);
                }
            }
        }

        if ($has('regime', 'व्यवस्था', 'purani', 'nayi', 'old vs', 'new vs', 'better for me', 'बेहतर', 'kaunsa better')) {
            if (!$cmp) {
                return ['en' => 'Old regime: higher rates but you can claim HRA, 80C, 80D, home-loan interest etc. New regime (default): lower rates, ₹75,000 standard deduction and zero tax up to ₹12 lakh taxable income (via 87A rebate), but almost no deductions. Upload your documents and I will compare both with your actual numbers.',
                    'hi' => 'पुरानी व्यवस्था: दरें ज़्यादा, पर HRA, 80C, 80D, होम-लोन ब्याज आदि मिलते हैं। नई व्यवस्था (डिफ़ॉल्ट): कम दरें, ₹75,000 स्टैंडर्ड डिडक्शन और ₹12 लाख तक की टैक्सेबल आय पर ज़ीरो टैक्स (87A रिबेट से), पर लगभग कोई कटौती नहीं। दस्तावेज़ अपलोड करें, मैं आपके असली आंकड़ों से दोनों की तुलना करूँगा।'];
            }
            $b = $cmp['best'];

            return [
                'en' => 'With your numbers: new regime tax = ' . $inr($cmp['new']['net_tax_liability']) . ', old regime tax = ' . $inr($cmp['old']['net_tax_liability']) . ". The $b regime saves you " . $inr($cmp['saving']) . '. Old regime deductions available to you: ' . $inr($cmp['old']['deductions']) . '. ' . ($b === 'new' ? 'The lower slabs and ₹75,000 standard deduction beat your deductions.' : 'Your deductions are large enough to beat the lower new-regime slabs.'),
                'hi' => 'आपके आंकड़ों से: नई व्यवस्था में टैक्स = ' . $inr($cmp['new']['net_tax_liability']) . ', पुरानी में = ' . $inr($cmp['old']['net_tax_liability']) . '। ' . ($b === 'new' ? 'नई' : 'पुरानी') . ' व्यवस्था से ' . $inr($cmp['saving']) . ' की बचत। पुरानी व्यवस्था में आपकी कटौतियाँ: ' . $inr($cmp['old']['deductions']) . '। ' . ($b === 'new' ? 'नई व्यवस्था के कम स्लैब और ₹75,000 स्टैंडर्ड डिडक्शन आपकी कटौतियों से ज़्यादा फ़ायदेमंद हैं।' : 'आपकी कटौतियाँ इतनी बड़ी हैं कि पुरानी व्यवस्था सस्ती पड़ती है।'),
            ];
        }
        if ($has('itr-3', 'itr 3', 'itr3', 'itr-4', 'itr 4', 'itr4', 'sugam')) {
            return ['en' => 'ITR-4 (Sugam) is for residents with presumptive business / professional income (44AD, 44ADA, 44AE), total income up to ₹50 lakh, at most one house and no capital gains except LTCG u/s 112A up to ₹1.25 lakh. ITR-3 is for business income from regular books, or presumptive income combined with anything ITR-4 does not allow.' . ($itr ? " You need {$itr['type']}." : ''),
                'hi' => 'ITR-4 (सुगम) उन निवासियों के लिए है जिनकी अनुमानित बिज़नेस / प्रोफेशनल आय (44AD, 44ADA, 44AE) है, कुल आय ₹50 लाख तक, अधिकतम एक मकान और 112A में ₹1.25 लाख तक LTCG के अलावा कोई कैपिटल गेन नहीं। ITR-3 नियमित खातों वाली बिज़नेस आय के लिए है, या ऐसी अनुमानित आय जिसके साथ कुछ ऐसा हो जो ITR-4 में नहीं चलता।' . ($itr ? " आपको {$itr['type']} भरना है।" : '')];
        }
        if ($has('44ada', 'freelanc', 'फ्रीलांस', 'consultant')) {
            return ['en' => 'Section 44ADA is for professionals and freelancers (doctors, CAs, engineers, IT consultants, designers…). If gross receipts are up to ₹50 lakh (₹75 lakh if cash receipts are at most 5%), 50% of receipts is treated as profit — no books, no audit, no expense proofs.' . (!empty($biz['ada_income']) ? ' For you: receipts ' . $inr($biz['ada_receipts']) . ' → profit ' . $inr($biz['ada_income']) . '.' : ''),
                'hi' => 'धारा 44ADA प्रोफेशनल और फ्रीलांसरों के लिए है (डॉक्टर, CA, इंजीनियर, IT कंसल्टेंट, डिज़ाइनर…)। कुल प्राप्तियाँ ₹50 लाख तक हों (नकद 5% तक हो तो ₹75 लाख), तो प्राप्तियों का 50% मुनाफ़ा माना जाता है — न खाते, न ऑडिट, न खर्च के बिल।' . (!empty($biz['ada_income']) ? ' आपके लिए: प्राप्तियाँ ' . $inr($biz['ada_receipts']) . ' → मुनाफ़ा ' . $inr($biz['ada_income']) . '।' : '')];
        }
        if ($has('44ae', 'vehicle', 'truck', 'वाहन', 'ट्रक', 'transport')) {
            return ['en' => 'Section 44AE is for transporters owning up to 10 goods vehicles. Profit is fixed per vehicle: ₹7,500 per month for vehicles up to 12 tons, and ₹1,000 per ton of gross vehicle weight per month above 12 tons. You can declare more than this.',
                'hi' => 'धारा 44AE उन ट्रांसपोर्टरों के लिए है जिनके पास अधिकतम 10 मालवाहक वाहन हैं। मुनाफ़ा प्रति वाहन तय: 12 टन तक के वाहन पर ₹7,500 प्रति माह, और 12 टन से भारी वाहन पर ₹1,000 प्रति टन प्रति माह। आप इससे ज़्यादा भी घोषित कर सकते हैं।'];
        }
        if ($has('44ad', 'presumptive', 'प्रिज़म्प्टिव', 'अनुमानित')) {
            return ['en' => 'Section 44AD is for small businesses (trading, shops, contracts). If turnover is up to ₹2 crore (₹3 crore if cash receipts are at most 5%), profit is taken as 6% of digital receipts and 8% of cash receipts. No books or audit are needed, but once you opt out you cannot come back for 5 years.' . (!empty($biz['ad_income']) ? ' For you: turnover ' . $inr($biz['ad_turnover']) . ' → profit ' . $inr($biz['ad_income']) . '.' : ''),
                'hi' => 'धारा 44AD छोटे बिज़नेस (व्यापार, दुकान, ठेका) के लिए है। टर्नओवर ₹2 करोड़ तक हो (नकद 5% तक हो तो ₹3 करोड़), तो डिजिटल प्राप्ति का 6% और नकद का 8% मुनाफ़ा माना जाता है। खाते या ऑडिट की ज़रूरत नहीं, पर एक बार छोड़ने पर 5 साल तक वापस नहीं आ सकते।' . (!empty($biz['ad_income']) ? ' आपके लिए: टर्नओवर ' . $inr($biz['ad_turnover']) . ' → मुनाफ़ा ' . $inr($biz['ad_income']) . '।' : '')];
        }
        if ($has('audit', 'ऑडिट', '44ab')) {
            $a = $biz['checks']['audit'] ?? null;
            if ($a) {
                return $a['required']
                    ? ['en' => 'Yes. A CA must audit your books (Form 3CA/3CB + 3CD). Your due date becomes ' . ($ctx['audit_due_date'] ?? '') . '. We prepare the ITR; the CA uploads the audit report.', 'hi' => 'हाँ। CA से खातों का ऑडिट ज़रूरी है (फॉर्म 3CA/3CB + 3CD)। आपकी अंतिम तारीख ' . ($ctx['audit_due_date'] ?? '') . ' होगी। ITR हम तैयार करेंगे; ऑडिट रिपोर्ट CA अपलोड करेगा।']
                    : ['en' => 'No. Your turnover ' . $inr($a['turnover']) . ' is within ' . $inr($a['limit']) . ', so no tax audit is needed.', 'hi' => 'नहीं। आपका टर्नओवर ' . $inr($a['turnover']) . ' सीमा ' . $inr($a['limit']) . ' के अंदर है, इसलिए टैक्स ऑडिट की ज़रूरत नहीं।'];
            }

            return ['en' => 'A tax audit (44AB) is needed if business turnover exceeds ₹1 crore (₹10 crore if cash is at most 5%) or professional receipts exceed ₹50 lakh — or if you declare profit below the presumptive rate with income above the basic exemption. Presumptive cases within the limits need no audit.',
                'hi' => 'टैक्स ऑडिट (44AB) तब ज़रूरी है जब बिज़नेस टर्नओवर ₹1 करोड़ से ज़्यादा हो (नकद 5% तक हो तो ₹10 करोड़) या प्रोफेशनल प्राप्तियाँ ₹50 लाख से ज़्यादा हों — या मूल छूट से अधिक आय के साथ अनुमानित दर से कम मुनाफ़ा दिखाया हो। सीमा के अंदर प्रिज़म्प्टिव केस में ऑडिट नहीं चाहिए।'];
        }
        if ($has('interest', 'ब्याज') && $has('234', 'added', 'why', 'क्यों', 'jud')) {
            $I = $cmp[$cmp['best'] ?? 'new']['interest'] ?? null;

            return ['en' => 'Interest u/s 234B and 234C is charged when tax after TDS is ₹10,000 or more and advance tax was not paid on time (15% by 15 Jun, 45% by 15 Sep, 75% by 15 Dec, 100% by 15 Mar), and 234A when the return is filed late with tax unpaid. It is 1% per month.' . ($I !== null ? ' Your interest: ' . $inr($I) . '.' : ''),
                'hi' => '234B और 234C का ब्याज तब लगता है जब TDS के बाद टैक्स ₹10,000 या ज़्यादा हो और एडवांस टैक्स समय पर न भरा हो (15 जून तक 15%, 15 सितंबर तक 45%, 15 दिसंबर तक 75%, 15 मार्च तक 100%), और 234A तब जब देय टैक्स के साथ रिटर्न देर से भरा जाए। दर 1% प्रति माह है।' . ($I !== null ? ' आपका ब्याज: ' . $inr($I) . '।' : '')];
        }
        if ($has('advance', 'एडवांस')) {
            return ['en' => 'If your tax after TDS is ₹10,000 or more, you must pay advance tax during the year: 15% by 15 June, 45% by 15 Sept, 75% by 15 Dec and 100% by 15 March. Presumptive (44AD/44ADA) taxpayers can pay all of it by 15 March. Senior citizens without business income are exempt. Late or short payment adds interest u/s 234B/234C.',
                'hi' => 'TDS के बाद टैक्स ₹10,000 या ज़्यादा हो तो साल के दौरान एडवांस टैक्स भरना होता है: 15 जून तक 15%, 15 सितंबर तक 45%, 15 दिसंबर तक 75% और 15 मार्च तक 100%। प्रिज़म्प्टिव (44AD/44ADA) करदाता पूरा 15 मार्च तक भर सकते हैं। बिना बिज़नेस आय वाले वरिष्ठ नागरिकों को छूट है। देर या कम भुगतान पर 234B/234C ब्याज लगता है।'];
        }
        if ($has('gst')) {
            return ['en' => 'GST and income tax are separate, but the department compares them: the turnover in your ITR should match your GST returns (GSTR-1 / 3B). Upload the GST summary and I check it automatically.',
                'hi' => 'GST और इनकम टैक्स अलग हैं, पर विभाग दोनों की तुलना करता है: ITR का टर्नओवर GST रिटर्न (GSTR-1 / 3B) से मेल खाना चाहिए। GST सारांश अपलोड करें, मैं अपने-आप जाँच लूँगा।'];
        }
        if ($has('form 16', 'form16', 'फॉर्म 16', 'form-16')) {
            return ['en' => 'Form 16 is the TDS certificate your employer gives you by mid-June. Part A shows TDS deposited against your PAN; Part B shows the salary break-up, exemptions (like HRA) and deductions you declared. I read both parts automatically — just upload the PDF.',
                'hi' => 'फॉर्म 16 वह TDS सर्टिफिकेट है जो नियोक्ता जून के मध्य तक देता है। Part A में आपके PAN पर जमा TDS, Part B में सैलरी का ब्रेक-अप, छूट (जैसे HRA) और आपकी घोषित कटौतियाँ होती हैं। मैं दोनों हिस्से अपने-आप पढ़ता हूँ — बस PDF अपलोड करें।'];
        }
        if ($has('26as')) {
            return ['en' => 'Form 26AS is your tax passbook. Log in to incometax.gov.in → e-File → Income Tax Returns → View Form 26AS → confirm → TRACES → select the year → download PDF (password: date of birth DDMMYYYY). The TDS you claim must not exceed this.',
                'hi' => 'फॉर्म 26AS आपकी टैक्स पासबुक है। incometax.gov.in पर लॉग-इन → e-File → Income Tax Returns → View Form 26AS → कन्फ़र्म → TRACES → वर्ष चुनें → PDF डाउनलोड करें (पासवर्ड: जन्मतिथि DDMMYYYY)। आपका क्लेम किया TDS इससे ज़्यादा नहीं होना चाहिए।'];
        }
        if ($has('ais', 'tis')) {
            return ['en' => 'AIS (Annual Information Statement) lists everything reported about you — salary, interest, dividends, share sales, big purchases. TIS is its processed summary. If your return shows less income than AIS, you may get a notice — that is why I reconcile every line against it. Download it from incometax.gov.in → AIS (JSON is best).',
                'hi' => 'AIS (वार्षिक सूचना विवरण) में आपके बारे में रिपोर्ट हुई हर जानकारी होती है — सैलरी, ब्याज, डिविडेंड, शेयर बिक्री, बड़ी खरीद। TIS उसका प्रोसेस्ड सारांश है। रिटर्न में AIS से कम आय दिखे तो नोटिस आ सकता है — इसीलिए मैं हर लाइन मिलाता हूँ। incometax.gov.in → AIS से डाउनलोड करें (JSON सबसे अच्छा)।'];
        }
        if ($has('80c')) {
            return ['en' => '80C lets you reduce taxable income by up to ₹1.5 lakh for EPF, PPF, ELSS, LIC, home-loan principal, children\'s tuition fees, SSY, NSC, 5-year FD. Only in the old regime.' . (isset($ctx['unused']['80C']) ? ' You can still invest ' . $inr($ctx['unused']['80C']) . ' more under 80C.' : ''),
                'hi' => '80C से EPF, PPF, ELSS, LIC, होम-लोन मूलधन, बच्चों की ट्यूशन फीस, SSY, NSC, 5 साल की FD पर ₹1.5 लाख तक टैक्सेबल आय घटती है। केवल पुरानी व्यवस्था में।' . (isset($ctx['unused']['80C']) ? ' आप 80C में अभी ' . $inr($ctx['unused']['80C']) . ' और निवेश कर सकते हैं।' : '')];
        }
        if ($has('80d', 'health', 'स्वास्थ्य', 'medical', 'mediclaim')) {
            return ['en' => '80D: health-insurance premium deduction — up to ₹25,000 for self/family (₹50,000 if you are 60+), plus ₹25,000 for parents (₹50,000 if they are senior citizens). Preventive health check-up up to ₹5,000 is included. Premium must be paid by a non-cash mode. Old regime only.',
                'hi' => '80D: स्वास्थ्य बीमा प्रीमियम पर कटौती — स्वयं/परिवार के लिए ₹25,000 तक (आप 60+ हों तो ₹50,000), और माता-पिता के लिए ₹25,000 (वरिष्ठ नागरिक हों तो ₹50,000)। ₹5,000 तक की प्रिवेंटिव जाँच इसी में शामिल। प्रीमियम नकद के अलावा किसी माध्यम से भरा हो। केवल पुरानी व्यवस्था में।'];
        }
        if ($has('hra', 'rent', 'किराया', 'kiraya')) {
            return ['en' => 'HRA exemption = the least of (1) HRA received, (2) rent paid − 10% of basic + DA, (3) 50% of basic + DA in Delhi/Mumbai/Kolkata/Chennai or 40% elsewhere. I calculate it automatically from your Form 16 and rent receipts. It only applies in the old regime. If you get no HRA, 80GG gives up to ₹60,000.',
                'hi' => 'HRA छूट = इनमें सबसे कम: (1) प्राप्त HRA, (2) दिया किराया − बेसिक + DA का 10%, (3) दिल्ली/मुंबई/कोलकाता/चेन्नई में बेसिक + DA का 50%, बाकी जगह 40%। मैं फॉर्म 16 और किराया रसीद से अपने-आप गिनता हूँ। यह केवल पुरानी व्यवस्था में मिलती है। HRA न मिले तो 80GG में ₹60,000 तक मिलता है।'];
        }
        if ($has('nps')) {
            return ['en' => 'NPS: your own contribution gets an extra ₹50,000 deduction under 80CCD(1B) over and above 80C (old regime). The employer\'s contribution under 80CCD(2) is allowed in both regimes — up to 14% of basic + DA in the new regime.',
                'hi' => 'NPS: आपके अपने योगदान पर 80C के ऊपर 80CCD(1B) में ₹50,000 की अतिरिक्त कटौती (पुरानी व्यवस्था)। नियोक्ता का योगदान 80CCD(2) दोनों व्यवस्थाओं में मिलता है — नई व्यवस्था में बेसिक + DA के 14% तक।'];
        }
        if ($has('itr', 'which form', 'kaun', 'कौन', 'form chahiye')) {
            if ($itr) {
                return ['en' => "You need {$itr['type']}. Reasons: " . implode('; ', array_column($itr['reasons'], 'en')) . '.', 'hi' => "आपको {$itr['type']} भरना है। कारण: " . implode('; ', array_column($itr['reasons'], 'hi')) . '।'];
            }
        }
        if ($has('fd', 'interest', 'ब्याज', 'byaj')) {
            return ['en' => 'Yes — savings and FD interest are fully taxable at your slab rate under "Income from other sources", even if the bank did not deduct TDS. In the old regime, 80TTA allows up to ₹10,000 on savings interest (80TTB: ₹50,000 on all bank interest for senior citizens).',
                'hi' => 'हाँ — सेविंग्स और FD ब्याज "अन्य स्रोतों से आय" में आपकी स्लैब दर पर पूरी तरह टैक्सेबल है, बैंक ने TDS न काटा हो तब भी। पुरानी व्यवस्था में 80TTA से सेविंग्स ब्याज पर ₹10,000 तक (वरिष्ठ नागरिकों को 80TTB से सभी बैंक ब्याज पर ₹50,000) की छूट।'];
        }
        if ($has('share', 'capital', 'mutual', 'शेयर', 'stock', 'crypto')) {
            return ['en' => 'Listed equity / equity MF: held > 12 months → LTCG u/s 112A, first ₹1.25 lakh per year tax-free, then 12.5%. Held ≤ 12 months → STCG u/s 111A at 20%. Crypto / VDA: 30% flat, no set-off of losses. ITR-1/ITR-4 allow only LTCG 112A up to ₹1.25 lakh; otherwise ITR-2/ITR-3.',
                'hi' => 'लिस्टेड शेयर / इक्विटी MF: 12 महीने से ज़्यादा रखा → 112A में LTCG, हर साल पहले ₹1.25 लाख टैक्स-फ्री, फिर 12.5%। 12 महीने या कम → 111A में STCG 20%। क्रिप्टो / VDA: 30% फ्लैट, घाटे का सेट-ऑफ नहीं। ITR-1/ITR-4 में केवल ₹1.25 लाख तक का 112A LTCG चलता है; वरना ITR-2/ITR-3।'];
        }
        if ($has('refund', 'रिफंड', 'wapas', 'वापस')) {
            $res = (array) ($ctx['result'] ?? []);
            $r = (float) ($res['refund'] ?? 0);
            $why = '';
            $whyHi = '';
            if ($res && $has('why', 'kyu', 'kyun', 'kyon', 'क्यों', 'kaise', 'how much', 'kitna', 'कितना', 'breakup', 'hisab', 'हिसाब')) {
                $paid = (float) ($res['taxes_paid'] ?? 0);
                $tax = (float) ($res['net_tax_liability'] ?? 0);
                $int = (float) ($res['interest'] ?? 0);
                $fee = (float) ($res['fee_234f'] ?? 0);
                $extra = $int + $fee;
                $why = 'Here is the working: taxes already paid (TDS / TCS / advance tax) ' . $inr($paid) . ' − your final tax ' . $inr($tax)
                    . ($extra > 0 ? ' − interest & late fee ' . $inr($extra) : '') . ' = ' . ($r > 0 ? 'refund ' . $inr($r) : 'payable ' . $inr($res['payable'] ?? 0))
                    . '. You get money back because more tax was deducted during the year than you actually owe.';
                $whyHi = 'हिसाब: पहले से कटा/भरा टैक्स (TDS / TCS / एडवांस टैक्स) ' . $inr($paid) . ' − आपका असली टैक्स ' . $inr($tax)
                    . ($extra > 0 ? ' − ब्याज व लेट फीस ' . $inr($extra) : '') . ' = ' . ($r > 0 ? 'रिफंड ' . $inr($r) : 'देय ' . $inr($res['payable'] ?? 0))
                    . '। साल भर में जितना टैक्स बनता था उससे ज़्यादा कट गया, इसलिए बाकी पैसा वापस मिलता है।';
                if ($r <= 0) {
                    $why = 'Here is the working: taxes already paid ' . $inr($paid) . ' − your final tax ' . $inr($tax) . ($extra > 0 ? ' − interest & late fee ' . $inr($extra) : '') . ' → no refund; ' . $inr($res['payable'] ?? 0) . ' is still payable.';
                    $whyHi = 'हिसाब: पहले से भरा टैक्स ' . $inr($paid) . ' − आपका असली टैक्स ' . $inr($tax) . ($extra > 0 ? ' − ब्याज व लेट फीस ' . $inr($extra) : '') . ' → रिफंड नहीं; ' . $inr($res['payable'] ?? 0) . ' अभी देना बाकी है।';
                }
            }

            return ['en' => ($r > 0 ? 'Your estimated refund is ' . $inr($r) . '. ' : '') . ($why !== '' ? $why . ' ' : '') . 'Refunds are usually credited within 2–5 weeks after you e-verify the return, directly to your pre-validated bank account. Track it on incometax.gov.in → Refund status.',
                'hi' => ($r > 0 ? 'आपका अनुमानित रिफंड ' . $inr($r) . ' है। ' : '') . ($whyHi !== '' ? $whyHi . ' ' : '') . 'रिटर्न ई-वेरिफ़ाई करने के 2–5 हफ़्तों में रिफंड सीधे आपके प्री-वैलिडेटेड बैंक खाते में आता है। incometax.gov.in → Refund status पर ट्रैक करें।'];
        }
        if ($has('save', 'bacha', 'बचा', 'kam tax', 'कम टैक्स')) {
            $u = $ctx['unused'] ?? [];
            $tips = [];
            if (isset($u['80C'])) {
                $tips[] = ['80C: ' . $inr($u['80C']) . ' more (PPF / ELSS / LIC)', '80C: ' . $inr($u['80C']) . ' और (PPF / ELSS / LIC)'];
            }
            if (isset($u['80CCD(1B)'])) {
                $tips[] = ['NPS 80CCD(1B): up to ' . $inr($u['80CCD(1B)']), 'NPS 80CCD(1B): ' . $inr($u['80CCD(1B)']) . ' तक'];
            }
            if (isset($u['80D'])) {
                $tips[] = ['80D health insurance: ' . $inr($u['80D']) . ' room left', '80D स्वास्थ्य बीमा: ' . $inr($u['80D']) . ' की गुंजाइश'];
            }
            $tips[] = ['ask your employer for NPS 80CCD(2) — it works in the new regime too', 'नियोक्ता से NPS 80CCD(2) के लिए कहें — यह नई व्यवस्था में भी चलता है'];

            return ['en' => 'Ideas: ' . implode('; ', array_column($tips, 0)) . '.' . ($cmp ? " Currently the {$cmp['best']} regime is best for you — old-regime investments only help if they make the old regime cheaper." : ''),
                'hi' => 'सुझाव: ' . implode('; ', array_column($tips, 1)) . '।' . ($cmp ? ' अभी आपके लिए ' . ($cmp['best'] === 'new' ? 'नई' : 'पुरानी') . ' व्यवस्था बेहतर है — पुरानी व्यवस्था वाले निवेश तभी फ़ायदा देते हैं जब पुरानी व्यवस्था सस्ती हो जाए।' : '')];
        }
        if ($has('deadline', 'last date', 'due date', 'तारीख', 'tarikh', 'kab tak')) {
            return ['en' => "For {$year['en']} your due date is " . ($due ?? '—') . '. A belated return can be filed until ' . ($ctx['belated_date'] ?? '31 December') . ' with a late fee of ₹5,000 (₹1,000 if total income ≤ ₹5 lakh).',
                'hi' => "{$year['hi']} के लिए आपकी अंतिम तारीख " . ($due ?? '—') . ' है। विलंबित रिटर्न ' . ($ctx['belated_date'] ?? '31 दिसंबर') . ' तक ₹5,000 लेट फीस (कुल आय ₹5 लाख तक हो तो ₹1,000) के साथ भर सकते हैं।'];
        }
        if ($has('json', 'upload', 'portal', 'file kaise', 'फाइल कैसे')) {
            return ['en' => 'Download the JSON from the summary step, then on incometax.gov.in → e-File → Income Tax Returns → File Income Tax Return → select the year → Offline mode → upload the JSON → verify the pre-filled preview → submit → e-verify with Aadhaar OTP. Direct filing from this app comes in Phase 2 (ERI).',
                'hi' => 'सारांश चरण से JSON डाउनलोड करें, फिर incometax.gov.in → e-File → Income Tax Returns → File Income Tax Return → वर्ष चुनें → Offline मोड → JSON अपलोड करें → प्रीव्यू जाँचें → सबमिट → आधार OTP से ई-वेरिफ़ाई। इस ऐप से सीधी फाइलिंग फेज़ 2 (ERI) में आएगी।'];
        }
        if ($has('verify', 'वेरिफ़', 'verification')) {
            return ['en' => 'After filing, the return must be e-verified within 30 days — Aadhaar OTP is easiest (net-banking, bank account EVC or a signed ITR-V by post also work). Until verified, the return is not treated as filed.',
                'hi' => 'फाइलिंग के बाद 30 दिनों में रिटर्न ई-वेरिफ़ाई करना होता है — आधार OTP सबसे आसान है (नेट-बैंकिंग, बैंक खाता EVC या साइन किया ITR-V डाक से भी चलता है)। वेरिफ़ाई होने तक रिटर्न फाइल नहीं माना जाता।'];
        }
        if ($has('notice', 'नोटिस', 'mismatch')) {
            $bad = array_values(array_filter($checks, fn ($c) => $c['status'] !== 'pass'));

            return $bad
                ? ['en' => 'I found ' . count($bad) . ' item(s) that could trigger questions: ' . implode(', ', array_map(fn ($c) => $c['title']['en'], $bad)) . '. Fix them on the Validation step and the risk drops sharply.', 'hi' => 'मुझे ' . count($bad) . ' बातें मिलीं जिन पर सवाल आ सकते हैं: ' . implode(', ', array_map(fn ($c) => $c['title']['hi'], $bad)) . '। वैलिडेशन चरण पर इन्हें ठीक करें, जोखिम बहुत कम हो जाएगा।']
                : ['en' => 'Your figures match AIS and 26AS — notice risk is low. Keep your proofs for 6 years.', 'hi' => 'आपके आंकड़े AIS और 26AS से मेल खाते हैं — नोटिस का जोखिम कम है। प्रमाण 6 साल तक संभालकर रखें।'];
        }
        if ($has('bank', 'बैंक')) {
            return ['en' => 'Refunds are paid only into a bank account that is pre-validated on the income-tax portal and linked to your PAN. That is why we need the account number and IFSC. At least one bank account is mandatory in every ITR.',
                'hi' => 'रिफंड केवल उसी बैंक खाते में आता है जो इनकम टैक्स पोर्टल पर प्री-वैलिडेटेड और PAN से लिंक हो। इसीलिए खाता संख्या और IFSC चाहिए। हर ITR में कम से कम एक बैंक खाता ज़रूरी है।'];
        }
        if ($has('missing', 'left', 'baki', 'बाकी', 'pending', 'kya reh')) {
            $parts = [];
            if (!empty($ctx['unanswered'])) {
                $parts[] = [count($ctx['unanswered']) . ' profile question(s) unanswered', count($ctx['unanswered']) . ' प्रोफ़ाइल सवाल बाकी'];
            }
            if (!empty($ctx['missing_documents'])) {
                $parts[] = ['documents pending: ' . implode(', ', array_column($ctx['missing_documents'], 'en')), 'बाकी दस्तावेज़: ' . implode(', ', array_column($ctx['missing_documents'], 'hi'))];
            }
            $errs = array_values(array_filter($checks, fn ($c) => $c['status'] === 'error'));
            if ($errs) {
                $parts[] = ['errors to fix: ' . implode(', ', array_map(fn ($c) => $c['title']['en'], $errs)), 'ठीक करने हैं: ' . implode(', ', array_map(fn ($c) => $c['title']['hi'], $errs))];
            }

            return $parts
                ? ['en' => 'Still pending → ' . implode(' · ', array_column($parts, 0)), 'hi' => 'अभी बाकी → ' . implode(' · ', array_column($parts, 1))]
                : ['en' => 'Nothing critical is pending. You are good to go! 🎉', 'hi' => 'कुछ ज़रूरी बाकी नहीं है। आप तैयार हैं! 🎉'];
        }
        if ($has('business', 'बिज़नेस', 'dhandha', 'धंधा', 'dukan', 'दुकान')) {
            return !empty($biz) && ($biz['mode'] ?? 'none') !== 'none'
                ? ['en' => 'Your business / professional income is ' . $inr($biz['total']) . ' (' . ($biz['mode'] === 'presumptive' ? 'presumptive, 44AD/44ADA/44AE' : 'from your books') . '). It is taxed at slab rates along with your other income.' . ($itr ? " You file {$itr['type']}." : ''), 'hi' => 'आपकी बिज़नेस / प्रोफेशनल आय ' . $inr($biz['total']) . ' है (' . ($biz['mode'] === 'presumptive' ? 'अनुमानित, 44AD/44ADA/44AE' : 'आपके खातों से') . ')। इस पर बाकी आय के साथ स्लैब दर से टैक्स लगता है।' . ($itr ? " आप {$itr['type']} भरेंगे।" : '')]
                : ['en' => 'Business income can be declared in two ways: presumptive (44AD / 44ADA / 44AE — a fixed % is profit, ITR-4) or from regular books of accounts (actual profit, ITR-3). Tell me what you do and I will suggest the right one.', 'hi' => 'बिज़नेस आय दो तरह से दिखाई जा सकती है: प्रिज़म्प्टिव (44AD / 44ADA / 44AE — तय % मुनाफ़ा, ITR-4) या नियमित खातों से (असली मुनाफ़ा, ITR-3)। बताइए आप क्या काम करते हैं, मैं सही विकल्प बताऊँगा।'];
        }
        if ($has('hello', 'hi ', 'namaste', 'नमस्ते', 'hey', 'helo')) {
            return ['en' => 'Namaste! 🙏 I am your AI CA. Ask me anything about your return — in Hindi or English.', 'hi' => 'नमस्ते! 🙏 मैं आपका AI CA हूँ। अपने रिटर्न के बारे में कुछ भी पूछिए — हिंदी या अंग्रेज़ी में।'];
        }

        // default: a contextual status line
        $r = $ctx['result'] ?? null;

        return [
            'en' => 'I can help with ITR forms, documents (Form 16, 26AS, AIS), income, deductions, regimes, business income, deadlines and notices.' . ($r ? ' Right now: total income ' . $inr($r['total_income']) . ', tax ' . $inr($r['net_tax_liability']) . ($r['refund'] > 0 ? ', refund ' . $inr($r['refund']) : ($r['payable'] > 0 ? ', payable ' . $inr($r['payable']) : '')) . '.' : '') . ' Try: "Which regime is better for me?"',
            'hi' => 'मैं ITR फ़ॉर्म, दस्तावेज़ (फॉर्म 16, 26AS, AIS), आय, कटौतियाँ, टैक्स व्यवस्था, बिज़नेस आय, अंतिम तारीख और नोटिस में मदद कर सकता हूँ।' . ($r ? ' अभी: कुल आय ' . $inr($r['total_income']) . ', टैक्स ' . $inr($r['net_tax_liability']) . ($r['refund'] > 0 ? ', रिफंड ' . $inr($r['refund']) : ($r['payable'] > 0 ? ', देय ' . $inr($r['payable']) : '')) . '।' : '') . ' पूछकर देखें: "मेरे लिए कौन-सी व्यवस्था बेहतर है?"',
        ];
    }

    public function explainCheck(array $c): array
    {
        $tail = $c['status'] === 'error'
            ? ['This must be fixed before filing, otherwise the return may be rejected or treated as defective.', 'फाइल करने से पहले इसे ठीक करना ज़रूरी है, वरना रिटर्न रिजेक्ट या डिफेक्टिव माना जा सकता है।']
            : ($c['status'] === 'warn' ? ['This is a warning — fixing it reduces the chance of a notice.', 'यह चेतावनी है — इसे ठीक करने से नोटिस की संभावना कम होती है।'] : ['All good here.', 'यहाँ सब ठीक है।']);
        $why = $c['why'] ?? null;

        return [
            'en' => "{$c['title']['en']}: {$c['detail']['en']}" . ($why ? " Why it matters: {$why['en']}" : '') . " {$tail[0]}" . ($c['fix'] ? " Go to step {$c['fix']['step']} to fix it." : ''),
            'hi' => "{$c['title']['hi']}: {$c['detail']['hi']}" . ($why ? " यह क्यों ज़रूरी है: {$why['hi']}" : '') . " {$tail[1]}" . ($c['fix'] ? " ठीक करने के लिए चरण {$c['fix']['step']} पर जाएँ।" : ''),
        ];
    }
}
