<?php

namespace App\Tax\Documents;

/**
 * Document catalogue: what each document is, when it is required, which fields
 * the AI extracts from it, and whether several files of that type are allowed
 * (e.g. two Form 16s after a job change, 12 salary slips, several bank certificates).
 */
class DocumentCatalog
{
    /** Field types: money | number | text | pan | tan | gstin | bool | percent | date */
    public static function all(): array
    {
        return [
            'form16' => [
                'multiple' => true,
                'icon' => '🧾', 'group' => 'income',
                'name' => ['en' => 'Form 16 (from employer)', 'hi' => 'फॉर्म 16 (नियोक्ता से)'],
                'what' => ['en' => 'Salary certificate from your employer. Shows total salary, allowances like HRA, and the TDS your employer has already deducted and deposited.', 'hi' => 'आपके नियोक्ता (कंपनी) का सैलरी सर्टिफिकेट। इसमें कुल सैलरी, HRA जैसे भत्ते और कंपनी द्वारा काटा गया TDS होता है।'],
                'where' => ['en' => 'Ask HR / payroll portal', 'hi' => 'HR या पेरोल पोर्टल से लें'],
                'fields' => [
                    'employer' => ['text', 'Employer', 'नियोक्ता'], 'tan' => ['tan', 'TAN', 'TAN'],
                    'grossSalary' => ['money', 'Gross salary', 'कुल सैलरी'], 'basic' => ['money', 'Basic salary + DA', 'बेसिक + DA'],
                    'hraReceived' => ['money', 'HRA received', 'प्राप्त HRA'], 'perquisites' => ['money', 'Perquisites 17(2)', 'अनुलाभ 17(2)'],
                    'profTax' => ['money', 'Professional tax', 'प्रोफेशनल टैक्स'], 'employerNps' => ['money', 'Employer NPS 80CCD(2)', 'नियोक्ता NPS 80CCD(2)'],
                    'epf' => ['money', 'Employee PF', 'कर्मचारी PF'], 'tds' => ['money', 'TDS on salary', 'सैलरी पर TDS'],
                ],
            ],
            'salaryslip' => [
                'multiple' => true,
                'icon' => '💵', 'group' => 'income',
                'name' => ['en' => 'Salary slips (if no Form 16)', 'hi' => 'सैलरी स्लिप (फॉर्म 16 न हो तो)'],
                'what' => ['en' => 'Monthly pay slips. Useful when your employer has not given Form 16 or you changed jobs. Upload all months at once — the AI adds them up. If Form 16 is uploaded, Form 16 is used for the yearly totals.', 'hi' => 'हर महीने की सैलरी स्लिप। तब काम आती है जब नियोक्ता ने फॉर्म 16 न दिया हो या नौकरी बदली हो। सभी महीने एक साथ अपलोड करें — AI इन्हें जोड़ देगा। फॉर्म 16 अपलोड हो तो सालाना आंकड़े उसी से लिए जाते हैं।'],
                'where' => ['en' => 'HR / payroll portal → Payslips', 'hi' => 'HR / पेरोल पोर्टल → पे-स्लिप'],
                'fields' => [
                    'month' => ['text', 'Month', 'महीना'], 'employer' => ['text', 'Employer', 'नियोक्ता'],
                    'months' => ['number', 'Number of months in this file', 'इस फ़ाइल में कितने महीने'],
                    'grossSalary' => ['money', 'Gross earnings', 'कुल कमाई'], 'basic' => ['money', 'Basic + DA', 'बेसिक + DA'],
                    'hraReceived' => ['money', 'HRA', 'HRA'], 'epf' => ['money', 'Employee PF', 'कर्मचारी PF'],
                    'profTax' => ['money', 'Professional tax', 'प्रोफेशनल टैक्स'], 'tds' => ['money', 'Income tax (TDS)', 'इनकम टैक्स (TDS)'],
                    'employerNps' => ['money', 'Employer NPS', 'नियोक्ता NPS'],
                ],
            ],
            'form26as' => [
                'multiple' => false,
                'icon' => '🏛️', 'group' => 'tax',
                'name' => ['en' => 'Form 26AS', 'hi' => 'फॉर्म 26AS'],
                'what' => ['en' => 'Your tax passbook from the Income Tax Department. Lists every rupee of TDS/TCS deducted against your PAN, and advance/self-assessment tax paid.', 'hi' => 'इनकम टैक्स विभाग की आपकी "टैक्स पासबुक"। आपके PAN पर कटे हर TDS/TCS और जमा किए गए एडवांस टैक्स की जानकारी।'],
                'where' => ['en' => 'incometax.gov.in → e-File → Income Tax Returns → View Form 26AS', 'hi' => 'incometax.gov.in → e-File → Income Tax Returns → Form 26AS देखें'],
                'password_hint' => ['en' => 'PDF password is your date of birth as DDMMYYYY', 'hi' => 'PDF पासवर्ड आपकी जन्मतिथि DDMMYYYY है'],
                'fields' => [
                    'tdsSalary' => ['money', 'TDS – salary (192)', 'TDS – सैलरी (192)'], 'tdsBank' => ['money', 'TDS – interest (194A)', 'TDS – ब्याज (194A)'],
                    'tdsBusiness' => ['money', 'TDS – fees / contracts (194J / 194C)', 'TDS – फीस / ठेका (194J / 194C)'], 'tdsOther' => ['money', 'TDS – other sections', 'TDS – अन्य धाराएँ'],
                    'tcs' => ['money', 'TCS', 'TCS'], 'advanceTax' => ['money', 'Advance tax', 'एडवांस टैक्स'], 'selfAssessment' => ['money', 'Self-assessment tax', 'सेल्फ-असेसमेंट टैक्स'],
                ],
            ],
            'ais' => [
                'multiple' => false,
                'icon' => '📊', 'group' => 'tax',
                'name' => ['en' => 'AIS (Annual Information Statement)', 'hi' => 'AIS (वार्षिक सूचना विवरण)'],
                'what' => ['en' => 'Everything the tax department knows about your money — salary, bank interest, dividends, share/MF sales, high-value purchases. Mismatches with your return can trigger a notice.', 'hi' => 'आपके पैसों के बारे में विभाग के पास जो कुछ है — सैलरी, ब्याज, डिविडेंड, शेयर/MF बिक्री, बड़े खर्चे। रिटर्न से मेल न खाने पर नोटिस आ सकता है।'],
                'where' => ['en' => 'incometax.gov.in → AIS → Download (PDF or JSON)', 'hi' => 'incometax.gov.in → AIS → डाउनलोड (PDF या JSON)'],
                'password_hint' => ['en' => 'PDF password: PAN in lowercase + DOB as DDMMYYYY (e.g. abcde1234f01011990)', 'hi' => 'PDF पासवर्ड: PAN छोटे अक्षरों में + जन्मतिथि DDMMYYYY (जैसे abcde1234f01011990)'],
                'fields' => [
                    'salary' => ['money', 'Salary', 'सैलरी'], 'savingsInterest' => ['money', 'Savings interest', 'सेविंग्स ब्याज'],
                    'fdInterest' => ['money', 'FD / deposit interest', 'FD ब्याज'], 'dividend' => ['money', 'Dividend', 'डिविडेंड'],
                    'equitySale' => ['money', 'Sale of listed equity / MF', 'लिस्टेड शेयर / MF बिक्री'], 'equityCost' => ['money', 'Cost of acquisition', 'खरीद लागत'],
                    'ltcg112A' => ['money', 'LTCG u/s 112A', 'LTCG 112A'], 'stcg111A' => ['money', 'STCG u/s 111A', 'STCG 111A'],
                    'professionalFees194J' => ['money', 'Professional / technical fees (194J)', 'प्रोफेशनल / तकनीकी फीस (194J)'],
                    'contractReceipts194C' => ['money', 'Contract receipts (194C)', 'ठेका प्राप्तियाँ (194C)'],
                    'rentReceived' => ['money', 'Rent received (194I)', 'प्राप्त किराया (194I)'], 'gstTurnover' => ['money', 'Turnover as per GST returns', 'GST रिटर्न अनुसार टर्नओवर'],
                ],
            ],
            'tis' => [
                'multiple' => false,
                'icon' => '📈', 'group' => 'tax',
                'name' => ['en' => 'TIS (Taxpayer Information Summary)', 'hi' => 'TIS (करदाता सूचना सारांश)'],
                'what' => ['en' => 'A category-wise summary of AIS, already "processed" by the department. Great for cross-checking totals quickly.', 'hi' => 'AIS का श्रेणी-वार सारांश, जिसे विभाग पहले ही प्रोसेस कर चुका है। कुल रकम जल्दी मिलाने के लिए उपयोगी।'],
                'where' => ['en' => 'Downloaded along with AIS', 'hi' => 'AIS के साथ ही डाउनलोड होता है'],
                'fields' => ['salary' => ['money', 'Salary (processed)', 'सैलरी (प्रोसेस्ड)'], 'interest' => ['money', 'Interest (processed)', 'ब्याज (प्रोसेस्ड)'], 'dividend' => ['money', 'Dividend (processed)', 'डिविडेंड (प्रोसेस्ड)'], 'saleOfSecurities' => ['money', 'Sale of securities', 'सिक्योरिटीज़ बिक्री']],
            ],
            'rent' => [
                'multiple' => true,
                'icon' => '🏠', 'group' => 'deduction',
                'name' => ['en' => 'Rent receipts / rent agreement', 'hi' => 'किराया रसीद / रेंट एग्रीमेंट'],
                'what' => ['en' => 'Needed to claim HRA exemption (old regime). Landlord PAN is required if annual rent exceeds ₹1 lakh.', 'hi' => 'HRA छूट (पुरानी व्यवस्था) के लिए ज़रूरी। सालाना किराया ₹1 लाख से अधिक हो तो मकान-मालिक का PAN चाहिए।'],
                'where' => ['en' => 'From your landlord', 'hi' => 'मकान-मालिक से'],
                'fields' => ['monthlyRent' => ['money', 'Monthly rent', 'मासिक किराया'], 'annualRent' => ['money', 'Annual rent', 'सालाना किराया'], 'landlordPan' => ['pan', 'Landlord PAN', 'मकान-मालिक PAN'], 'landlordName' => ['text', 'Landlord name', 'मकान-मालिक का नाम'], 'city' => ['text', 'City', 'शहर']],
            ],
            'homeloan' => [
                'multiple' => true,
                'icon' => '🏦', 'group' => 'deduction',
                'name' => ['en' => 'Home loan interest certificate', 'hi' => 'होम लोन ब्याज प्रमाणपत्र'],
                'what' => ['en' => 'Shows interest (Sec 24b) and principal (80C) paid on your home loan during the year.', 'hi' => 'साल भर में होम लोन पर चुकाया गया ब्याज (धारा 24b) और मूलधन (80C) दिखाता है।'],
                'where' => ['en' => 'Bank / lender net-banking', 'hi' => 'बैंक / लेंडर की नेट-बैंकिंग'],
                'fields' => ['lender' => ['text', 'Lender', 'लेंडर'], 'interest' => ['money', 'Interest paid (24b)', 'चुकाया ब्याज (24b)'], 'principal' => ['money', 'Principal repaid (80C)', 'चुकाया मूलधन (80C)']],
            ],
            'inv80c' => [
                'multiple' => true,
                'icon' => '💰', 'group' => 'deduction',
                'name' => ['en' => 'Investment proofs (80C / NPS)', 'hi' => 'निवेश प्रमाण (80C / NPS)'],
                'what' => ['en' => 'PPF, ELSS, LIC, tuition fees, NPS etc. — reduce taxable income up to ₹1.5 lakh (+ ₹50,000 NPS) in the old regime.', 'hi' => 'PPF, ELSS, LIC, ट्यूशन फीस, NPS आदि — पुरानी व्यवस्था में ₹1.5 लाख (+ ₹50,000 NPS) तक टैक्सेबल आय घटाते हैं।'],
                'where' => ['en' => 'Statements from bank / AMC / insurer', 'hi' => 'बैंक / AMC / बीमा कंपनी के स्टेटमेंट'],
                'fields' => ['ppf' => ['money', 'PPF', 'PPF'], 'elss' => ['money', 'ELSS mutual fund', 'ELSS म्यूचुअल फंड'], 'lic' => ['money', 'LIC premium', 'LIC प्रीमियम'], 'tuitionFees' => ['money', 'Children tuition fees', 'बच्चों की ट्यूशन फीस'], 'nps' => ['money', 'NPS self 80CCD(1B)', 'NPS स्वयं 80CCD(1B)']],
            ],
            'health' => [
                'multiple' => true,
                'icon' => '🩺', 'group' => 'deduction',
                'name' => ['en' => 'Health insurance receipts (80D)', 'hi' => 'स्वास्थ्य बीमा रसीद (80D)'],
                'what' => ['en' => 'Premium paid for self, family and parents. Extra limit if parents are senior citizens.', 'hi' => 'स्वयं, परिवार और माता-पिता के लिए प्रीमियम। माता-पिता वरिष्ठ नागरिक हों तो अधिक सीमा।'],
                'where' => ['en' => 'Insurer email / app', 'hi' => 'बीमा कंपनी का ईमेल / ऐप'],
                'fields' => ['self' => ['money', 'Self & family', 'स्वयं व परिवार'], 'parents' => ['money', 'Parents', 'माता-पिता'], 'parentsSenior' => ['bool', 'Parents senior citizen', 'माता-पिता वरिष्ठ नागरिक'], 'paidInCash' => ['bool', 'Premium paid in cash', 'प्रीमियम नकद भरा']],
            ],
            'bank' => [
                'multiple' => true,
                'icon' => '🏧', 'group' => 'income',
                'name' => ['en' => 'Bank interest certificate', 'hi' => 'बैंक ब्याज प्रमाणपत्र'],
                'what' => ['en' => 'Savings and FD interest earned. Interest is taxable even if TDS was not deducted.', 'hi' => 'सेविंग्स और FD पर मिला ब्याज। TDS न कटा हो तब भी ब्याज पर टैक्स लगता है।'],
                'where' => ['en' => 'Net-banking → Interest certificate', 'hi' => 'नेट-बैंकिंग → इंटरेस्ट सर्टिफिकेट'],
                'fields' => ['savings' => ['money', 'Savings interest', 'सेविंग्स ब्याज'], 'fd' => ['money', 'FD interest', 'FD ब्याज'], 'tds' => ['money', 'TDS deducted', 'काटा गया TDS']],
            ],
            'donation' => [
                'multiple' => true,
                'icon' => '🤝', 'group' => 'deduction',
                'name' => ['en' => 'Donation receipts (80G)', 'hi' => 'दान रसीद (80G)'],
                'what' => ['en' => 'Donations to eligible trusts / funds give 50% or 100% deduction (old regime). Cash donations above ₹2,000 are not allowed.', 'hi' => 'योग्य ट्रस्ट / फंड को दान पर 50% या 100% छूट (पुरानी व्यवस्था)। ₹2,000 से अधिक नकद दान मान्य नहीं।'],
                'where' => ['en' => 'Receipt / Form 10BE from the trust', 'hi' => 'ट्रस्ट से रसीद / फॉर्म 10BE'],
                'fields' => ['amount' => ['money', 'Donation amount', 'दान राशि'], 'rate' => ['percent', 'Eligible %', 'योग्य %'], 'trustName' => ['text', 'Trust name', 'ट्रस्ट का नाम'], 'trustPan' => ['pan', 'Trust PAN', 'ट्रस्ट PAN'], 'mode' => ['text', 'Mode (cash / other)', 'माध्यम (नकद / अन्य)']],
            ],
            'cg' => [
                'multiple' => true,
                'icon' => '📉', 'group' => 'income',
                'name' => ['en' => 'Capital gains statement', 'hi' => 'कैपिटल गेन स्टेटमेंट'],
                'what' => ['en' => 'From your broker / CAMS / KFintech — shows buy/sell of shares and mutual funds with gains.', 'hi' => 'ब्रोकर / CAMS / KFintech से — शेयर व म्यूचुअल फंड की खरीद-बिक्री और मुनाफ़ा।'],
                'where' => ['en' => 'Broker console → Tax P&L', 'hi' => 'ब्रोकर कंसोल → Tax P&L'],
                'fields' => ['ltcg112A' => ['money', 'LTCG 112A (equity)', 'LTCG 112A (इक्विटी)'], 'stcg111A' => ['money', 'STCG 111A (equity)', 'STCG 111A (इक्विटी)'], 'ltcgOther' => ['money', 'Other LTCG (112)', 'अन्य LTCG (112)'], 'stcgOther' => ['money', 'Other STCG (slab rate)', 'अन्य STCG (स्लैब रेट)']],
            ],
            'bizbank' => [
                'multiple' => true,
                'icon' => '🏦', 'group' => 'business',
                'name' => ['en' => 'Business bank statement', 'hi' => 'बिज़नेस बैंक स्टेटमेंट'],
                'what' => ['en' => 'Statement of the account where your business / freelance money comes in. The AI splits receipts into digital (bank, UPI) and cash — this decides the presumptive profit rate and the turnover limit.', 'hi' => 'उस खाते का स्टेटमेंट जिसमें बिज़नेस / फ्रीलांस का पैसा आता है। AI प्राप्तियों को डिजिटल (बैंक, UPI) और नकद में बाँटता है — इसी से अनुमानित मुनाफ़े की दर और टर्नओवर सीमा तय होती है।'],
                'where' => ['en' => 'Net-banking → Account statement (full year, PDF)', 'hi' => 'नेट-बैंकिंग → खाता स्टेटमेंट (पूरा साल, PDF)'],
                'fields' => ['account' => ['text', 'Account', 'खाता'], 'professionalDigital' => ['money', 'Professional fees – bank / UPI', 'प्रोफेशनल फीस – बैंक / UPI'], 'professionalCash' => ['money', 'Professional fees – cash deposits', 'प्रोफेशनल फीस – नकद जमा'], 'businessDigital' => ['money', 'Sales – bank / UPI', 'बिक्री – बैंक / UPI'], 'businessCash' => ['money', 'Sales – cash deposits', 'बिक्री – नकद जमा'], 'closingBalance' => ['money', 'Closing balance (31 March)', 'अंतिम शेष (31 मार्च)']],
            ],
            'books' => [
                'multiple' => false,
                'icon' => '📒', 'group' => 'business',
                'name' => ['en' => 'Profit & Loss account + Balance sheet', 'hi' => 'लाभ-हानि खाता + बैलेंस शीट'],
                'what' => ['en' => 'Your books for the year (from Tally, Zoho, Busy or your accountant). The AI reads turnover, expenses, depreciation and the balance-sheet items needed for ITR-3.', 'hi' => 'साल भर के खाते (Tally, Zoho, Busy या अकाउंटेंट से)। AI टर्नओवर, खर्च, मूल्यह्रास और ITR-3 के लिए ज़रूरी बैलेंस-शीट आइटम पढ़ता है।'],
                'where' => ['en' => 'Accounting software → Reports → P&L and Balance sheet', 'hi' => 'अकाउंटिंग सॉफ़्टवेयर → रिपोर्ट → P&L और बैलेंस शीट'],
                'fields' => ['tradeName' => ['text', 'Trade name', 'व्यापार का नाम'], 'turnover' => ['money', 'Turnover / gross receipts', 'टर्नओवर / कुल प्राप्तियाँ'], 'turnoverCash' => ['money', 'of which received in cash', 'इनमें से नकद'], 'otherIncome' => ['money', 'Other business income', 'अन्य बिज़नेस आय'], 'expenses' => ['money', 'Expenses', 'खर्च'], 'depreciation' => ['money', 'Depreciation', 'मूल्यह्रास'], 'netProfit' => ['money', 'Net profit', 'शुद्ध लाभ'], 'debtors' => ['money', 'Sundry debtors', 'देनदार'], 'creditors' => ['money', 'Sundry creditors', 'लेनदार'], 'stock' => ['money', 'Closing stock', 'अंतिम स्टॉक'], 'cashInHand' => ['money', 'Cash in hand', 'नकद शेष'], 'capital' => ['money', 'Proprietor capital', 'मालिक की पूँजी'], 'loans' => ['money', 'Loans', 'ऋण'], 'fixedAssets' => ['money', 'Fixed assets (net)', 'स्थायी संपत्ति (शुद्ध)'], 'bankBalance' => ['money', 'Bank balance', 'बैंक शेष']],
            ],
            'gst' => [
                'multiple' => true,
                'icon' => '🧮', 'group' => 'business',
                'name' => ['en' => 'GST returns summary (if registered)', 'hi' => 'GST रिटर्न सारांश (यदि पंजीकृत)'],
                'what' => ['en' => 'Annual summary of GSTR-1 / GSTR-3B. Your turnover in the ITR should match GST — the department compares both.', 'hi' => 'GSTR-1 / GSTR-3B का सालाना सारांश। ITR में टर्नओवर GST से मेल खाना चाहिए — विभाग दोनों की तुलना करता है।'],
                'where' => ['en' => 'gst.gov.in → Returns → Annual summary', 'hi' => 'gst.gov.in → Returns → वार्षिक सारांश'],
                'fields' => ['gstin' => ['gstin', 'GSTIN', 'GSTIN'], 'turnover' => ['money', 'Taxable turnover (GST)', 'टैक्सेबल टर्नओवर (GST)']],
            ],
        ];
    }

    public static function ids(): array
    {
        return array_keys(self::all());
    }

    public static function get(string $id): ?array
    {
        return self::all()[$id] ?? null;
    }

    /** Is the document shown for these answers? */
    public static function visible(string $id, array $a): bool
    {
        $biz = $a['business'] ?? 'none';

        return match ($id) {
            'form16', 'salaryslip', 'rent' => !empty($a['salary']),
            'homeloan' => !empty($a['houseProperty']) && $a['houseProperty'] !== 'none',
            'cg' => !empty($a['capitalGains']),
            'bizbank' => $biz === 'presumptive',
            'books' => $biz === 'regular',
            'gst' => in_array($biz, ['presumptive', 'regular'], true),
            default => true,
        };
    }

    /** Is the document required (blocking) for these answers? */
    public static function required(string $id, array $a): bool
    {
        $biz = $a['business'] ?? 'none';

        return match ($id) {
            'form26as', 'ais' => true,
            'form16' => !empty($a['salary']),
            'bizbank' => $biz === 'presumptive',
            'books' => $biz === 'regular',
            default => false,
        };
    }


    public static function multiple(string $id): bool
    {
        return (bool) (self::get($id)['multiple'] ?? false);
    }

    /**
     * Combine every usable file of one type into the data the tax engine uses.
     *  - single-file types (26AS, AIS, TIS, books): the latest usable file wins
     *  - multi-file types: money / number fields are added up, text fields keep the
     *    first non-empty value, yes/no fields are true if any file says yes
     * Status: "extracted" while any file still needs review, else "confirmed";
     * "not_applicable" when the user said they do not have it.
     *
     * @param array<int,array{id:int,status:string,data:array}> $docs in upload order
     */
    public static function aggregate(string $id, array $docs): ?array
    {
        $usable = array_values(array_filter($docs, fn ($d) => in_array($d['status'], ['extracted', 'confirmed'], true)));
        if (!$usable) {
            $na = array_filter($docs, fn ($d) => $d['status'] === 'not_applicable');

            return $na ? ['status' => 'not_applicable', 'data' => [], 'count' => 0, 'items' => []] : ($docs ? ['status' => end($docs)['status'], 'data' => [], 'count' => 0, 'items' => []] : null);
        }
        $status = array_filter($usable, fn ($d) => $d['status'] === 'extracted') ? 'extracted' : 'confirmed';
        if (!self::multiple($id)) {
            $last = end($usable);

            return ['status' => $last['status'], 'data' => (array) $last['data'], 'count' => 1, 'items' => [$last]];
        }
        $fields = self::get($id)['fields'] ?? [];
        $data = [];
        foreach ($usable as $d) {
            foreach ((array) $d['data'] as $k => $v) {
                $type = $fields[$k][0] ?? 'text';
                if (in_array($type, ['money', 'number'], true)) {
                    $data[$k] = ($data[$k] ?? 0) + (is_numeric($v) ? (float) $v : 0);
                } elseif ($type === 'bool') {
                    $data[$k] = ($data[$k] ?? false) || (bool) $v;
                } elseif (($data[$k] ?? '') === '' && $v !== null && $v !== '') {
                    $data[$k] = $v;
                }
            }
        }
        if ($id === 'donation' || $id === 'cg' || $id === 'form16') {
            $data['_items'] = array_map(fn ($d) => (array) $d['data'], $usable);   // per-file detail (employers, trusts, brokers)
        }
        if ($id === 'salaryslip') {
            $data['months'] = array_sum(array_map(fn ($d) => max(1, (float) ($d['data']['months'] ?? 1)), $usable));
        }

        return ['status' => $status, 'data' => $data, 'count' => count($usable), 'items' => $usable];
    }

    /** Public, JSON-safe description (no closures). */
    public static function describe(string $id, array $answers = []): array
    {
        $d = self::get($id);
        $fields = [];
        foreach ($d['fields'] as $k => [$type, $en, $hi]) {
            $fields[] = ['key' => $k, 'type' => $type, 'label' => ['en' => $en, 'hi' => $hi]];
        }

        return [
            'type' => $id,
            'icon' => $d['icon'],
            'group' => $d['group'],
            'name' => $d['name'],
            'what' => $d['what'],
            'where' => $d['where'],
            'password_hint' => $d['password_hint'] ?? null,
            'multiple' => (bool) ($d['multiple'] ?? false),
            'fields' => $fields,
            'visible' => self::visible($id, $answers),
            'required' => self::required($id, $answers),
        ];
    }

    /** Cast / clean extracted or user-edited data according to field types. */
    public static function clean(string $id, array $data): array
    {
        $d = self::get($id);
        if (!$d) {
            return [];
        }
        $out = [];
        foreach ($d['fields'] as $k => [$type]) {
            if (!array_key_exists($k, $data)) {
                continue;
            }
            $v = $data[$k];
            $out[$k] = match ($type) {
                'money', 'percent', 'number' => is_numeric(str_replace([',', '₹', ' '], '', (string) $v)) ? (float) str_replace([',', '₹', ' '], '', (string) $v) : 0.0,
                'bool' => filter_var($v, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? (strtolower((string) $v) === 'yes'),
                'pan', 'tan', 'gstin' => strtoupper(trim((string) $v)),
                default => trim((string) $v),
            };
        }

        return $out;
    }
}
