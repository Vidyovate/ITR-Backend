<?php

namespace App\Tax;

use App\Tax\Num as N;

/**
 * Picks ITR-1 / 2 / 3 / 4 from the questionnaire and (when available) the actual data.
 * Eligibility as per the AY 2026-27 forms:
 *  ITR-1: resident (ROR), total income ≤ 50 L, salary / one house / other sources,
 *         LTCG 112A ≤ 1.25 L only, agri ≤ 5,000, no business, no losses carried forward.
 *  ITR-4: same as ITR-1 + presumptive business 44AD / 44ADA / 44AE within limits.
 *  ITR-2: no business income, anything else (capital gains, >1 house, foreign assets,
 *         director / unlisted shares, NRI / RNOR, > 50 L, winnings, VDA…).
 *  ITR-3: business with books, or presumptive income with something ITR-4 does not allow.
 */
class ItrFormSelector
{
    public const NAMES = [
        'ITR-1' => ['en' => 'ITR-1 (Sahaj)', 'hi' => 'ITR-1 (सहज)'],
        'ITR-2' => ['en' => 'ITR-2', 'hi' => 'ITR-2'],
        'ITR-3' => ['en' => 'ITR-3', 'hi' => 'ITR-3'],
        'ITR-4' => ['en' => 'ITR-4 (Sugam)', 'hi' => 'ITR-4 (सुगम)'],
    ];

    public const QUESTIONS = [
        ['key' => 'salary', 'en' => 'Did you receive salary or pension this year?', 'hi' => 'क्या इस साल आपको सैलरी या पेंशन मिली?',
            'help' => ['en' => 'Includes pension from a former employer.', 'hi' => 'पुराने नियोक्ता से मिलने वाली पेंशन भी शामिल।'],
            'options' => [['value' => true, 'en' => 'Yes', 'hi' => 'हाँ'], ['value' => false, 'en' => 'No', 'hi' => 'नहीं']]],
        ['key' => 'houseProperty', 'en' => 'Do you own a house property?', 'hi' => 'क्या आपके नाम कोई मकान / प्रॉपर्टी है?',
            'help' => ['en' => 'Self-occupied or rented out. Count each house.', 'hi' => 'खुद रहते हों या किराए पर दिया हो। हर मकान गिनें।'],
            'options' => [['value' => 'none', 'en' => 'None', 'hi' => 'कोई नहीं'], ['value' => 'one', 'en' => 'One', 'hi' => 'एक'], ['value' => 'multiple', 'en' => 'More than one', 'hi' => 'एक से ज़्यादा']]],
        ['key' => 'capitalGains', 'en' => 'Did you sell shares, mutual funds, property or crypto?', 'hi' => 'क्या आपने शेयर, म्यूचुअल फंड, प्रॉपर्टी या क्रिप्टो बेचा?',
            'help' => ['en' => 'Even SIP redemptions count.', 'hi' => 'SIP रिडेम्पशन भी गिना जाता है।'],
            'options' => [['value' => true, 'en' => 'Yes', 'hi' => 'हाँ'], ['value' => false, 'en' => 'No', 'hi' => 'नहीं']]],
        ['key' => 'business', 'en' => 'Do you have business or freelance / professional income?', 'hi' => 'क्या आपकी बिज़नेस या फ्रीलांस / प्रोफेशनल आय है?',
            'help' => ['en' => 'Presumptive = you declare a fixed % as profit (44AD/44ADA/44AE).', 'hi' => 'प्रिज़म्प्टिव = मुनाफ़ा एक तय % मानकर (44AD/44ADA/44AE)।'],
            'options' => [['value' => 'none', 'en' => 'No', 'hi' => 'नहीं'], ['value' => 'presumptive', 'en' => 'Yes – small / presumptive', 'hi' => 'हाँ – छोटा / प्रिज़म्प्टिव'], ['value' => 'regular', 'en' => 'Yes – maintain books', 'hi' => 'हाँ – खाते रखता हूँ']]],
        ['key' => 'foreignAssets', 'en' => 'Any foreign income, bank account or assets?', 'hi' => 'क्या कोई विदेशी आय, बैंक खाता या संपत्ति है?',
            'help' => ['en' => 'Includes US stocks / ESOPs of a foreign company.', 'hi' => 'विदेशी कंपनी के US शेयर / ESOP भी शामिल।'],
            'options' => [['value' => true, 'en' => 'Yes', 'hi' => 'हाँ'], ['value' => false, 'en' => 'No', 'hi' => 'नहीं']]],
        ['key' => 'director', 'en' => 'Were you a company director or did you hold unlisted shares?', 'hi' => 'क्या आप किसी कंपनी में डायरेक्टर थे या अनलिस्टेड शेयर रखे?',
            'help' => ['en' => 'Startup ESOPs are usually unlisted shares.', 'hi' => 'स्टार्टअप ESOP अक्सर अनलिस्टेड शेयर होते हैं।'],
            'options' => [['value' => true, 'en' => 'Yes', 'hi' => 'हाँ'], ['value' => false, 'en' => 'No', 'hi' => 'नहीं']]],
        ['key' => 'agri', 'en' => 'Agricultural income above ₹5,000?', 'hi' => 'क्या कृषि आय ₹5,000 से अधिक है?',
            'help' => ['en' => 'Agricultural income itself is exempt but must be reported.', 'hi' => 'कृषि आय टैक्स-फ्री है, पर बतानी ज़रूरी है।'],
            'options' => [['value' => true, 'en' => 'Yes', 'hi' => 'हाँ'], ['value' => false, 'en' => 'No', 'hi' => 'नहीं']]],
        ['key' => 'highIncome', 'en' => 'Is your total income likely above ₹50 lakh?', 'hi' => 'क्या आपकी कुल आय ₹50 लाख से अधिक हो सकती है?',
            'help' => ['en' => 'Approximate is fine — we will verify from documents.', 'hi' => 'अनुमान ठीक है — हम दस्तावेज़ों से जाँच लेंगे।'],
            'options' => [['value' => true, 'en' => 'Yes', 'hi' => 'हाँ'], ['value' => false, 'en' => 'No', 'hi' => 'नहीं']]],
    ];

    public function __construct(private TaxCalculator $calc)
    {
    }

    public static function emptyAnswers(): array
    {
        return array_fill_keys(array_column(self::QUESTIONS, 'key'), null);
    }

    public static function unanswered(array $answers): array
    {
        return array_values(array_filter(array_column(self::QUESTIONS, 'key'), fn ($k) => !array_key_exists($k, $answers) || $answers[$k] === null));
    }

    /**
     * @param bool $useData false = questionnaire only (step 1), true = questionnaire + numbers
     */
    public function select(array $f, bool $useData = true): array
    {
        $a = (array) ($f['answers'] ?? []);
        $p = (array) ($f['personal'] ?? []);
        $inc = $useData ? ($f['income'] ?? null) : null;
        $res = TaxCalculator::residency($p);
        $R = $this->calc->years()->rules((int) ($f['tax_year'] ?? $this->calc->years()->defaultYear()));
        $L = $R['itr_limits'];
        $reasons = [];
        $complex = [];
        $flag = function (string $code, string $en, string $hi) use (&$complex) {
            $complex[$code] = ['code' => $code, 'en' => $en, 'hi' => $hi];
        };

        // ----- questionnaire -----
        if ($a['capitalGains'] ?? false) {
            $flag('capital_gains', 'Capital gains from sale of shares / MF / property / crypto', 'शेयर / म्यूचुअल फंड / प्रॉपर्टी / क्रिप्टो बेचने से कैपिटल गेन');
        }
        if (($a['houseProperty'] ?? null) === 'multiple') {
            $flag('multiple_hp', 'More than one house property', 'एक से अधिक हाउस प्रॉपर्टी');
        }
        if ($a['foreignAssets'] ?? false) {
            $flag('foreign', 'Foreign assets / foreign income', 'विदेशी संपत्ति / विदेशी आय');
        }
        if ($a['director'] ?? false) {
            $flag('director', 'Director in a company or unlisted shares held', 'कंपनी में डायरेक्टर या अनलिस्टेड शेयर');
        }
        if ($a['agri'] ?? false) {
            $flag('agri', 'Agricultural income above ₹5,000', '₹5,000 से अधिक कृषि आय');
        }
        if ($a['highIncome'] ?? false) {
            $flag('high_income', 'Total income above ₹50 lakh', 'कुल आय ₹50 लाख से अधिक');
        }
        if ($res !== 'resident') {
            $flag('non_resident', 'You are not a resident (NRI / RNOR)', 'आप निवासी (ROR) नहीं हैं (NRI / RNOR)');
        }
        foreach (['esopDeferred' => ['Tax on ESOPs deferred (eligible start-up)', 'स्टार्टअप ESOP पर टैक्स स्थगित'],
                  'broughtForwardLoss' => ['Losses brought forward from earlier years', 'पिछले वर्षों का घाटा आगे लाया गया'],
                  'tds194N' => ['TDS on cash withdrawal (194N)', 'नकद निकासी पर TDS (194N)']] as $k => [$en, $hi]) {
            if (!empty($a[$k])) {
                $flag($k, $en, $hi);
            }
        }

        // ----- data driven -----
        $comp = null;
        if (is_array($inc)) {
            // Capital gains: only LTCG 112A ≤ 1.25 L keeps ITR-1/4
            $cg = (array) ($inc['capitalGains'] ?? []);
            $otherCg = N::n($cg['stcg111A'] ?? 0) + N::n($cg['ltcgOther'] ?? 0) + N::n($cg['stcgOther'] ?? 0) + N::n($cg['other'] ?? 0) + N::n($cg['vda'] ?? 0);
            $ltcgA = N::n($cg['ltcg112A'] ?? 0);
            unset($complex['capital_gains']);
            if ($otherCg != 0 || $ltcgA > $L['ltcg_112a_in_itr1_itr4'] || $ltcgA < 0) {
                $flag('capital_gains', 'Capital gains other than LTCG u/s 112A up to ₹1.25 lakh', '112A में ₹1.25 लाख तक LTCG के अलावा अन्य कैपिटल गेन');
            }
            if (N::pos($cg['vda'] ?? 0) > 0) {
                $flag('vda', 'Income from crypto / virtual digital assets', 'क्रिप्टो / वर्चुअल डिजिटल एसेट से आय');
            }
            $hpCount = count(TaxCalculator::properties($inc));
            if ($hpCount > 1) {
                $flag('multiple_hp', 'More than one house property', 'एक से अधिक हाउस प्रॉपर्टी');
            } elseif ($hpCount <= 1) {
                unset($complex['multiple_hp']);
            }
            $os = (array) ($inc['otherSources'] ?? []);
            if (N::pos($os['winnings'] ?? 0) > 0) {
                $flag('winnings', 'Lottery / online-game winnings', 'लॉटरी / ऑनलाइन गेम से जीत');
            }
            if (N::pos($os['agricultural'] ?? 0) > $L['agri_max']) {
                $flag('agri', 'Agricultural income above ₹5,000', '₹5,000 से अधिक कृषि आय');
            }

            $cmp = $this->calc->compare($f + ['itr_form' => 'ITR-2']);
            $comp = $cmp[$f['regime_choice'] ?? $cmp['best']];
            unset($complex['high_income']);
            if ($comp['total_income'] > $L['itr1_max_income']) {
                $flag('high_income', 'Total income above ₹50 lakh (from your figures)', 'कुल आय ₹50 लाख से अधिक (आपके आंकड़ों के अनुसार)');
            }
            if ($comp['house_property']['loss_carried_forward'] > 0) {
                $flag('hp_loss_cf', 'House-property loss to be carried forward', 'हाउस प्रॉपर्टी का घाटा आगे ले जाना है');
            }
            if ($comp['capital_gains']['loss_carried_forward'] > 0) {
                $flag('cg_loss_cf', 'Capital loss to be carried forward', 'कैपिटल लॉस आगे ले जाना है');
            }
        }

        $mode = $a['business'] ?? 'none';
        if ($mode === 'presumptive' && is_array($inc)) {
            $ch = BusinessCalculator::checks($inc['business'] ?? null, 'presumptive', $R);
            if ($ch['ad'] && !$ch['ad']['ok']) {
                $flag('44ad_limit', 'Business turnover above the 44AD limit (' . N::inr($ch['ad']['limit']) . ')', 'बिज़नेस टर्नओवर 44AD सीमा (' . N::inr($ch['ad']['limit']) . ') से अधिक');
            }
            if ($ch['ada'] && !$ch['ada']['ok']) {
                $flag('44ada_limit', 'Professional receipts above the 44ADA limit (' . N::inr($ch['ada']['limit']) . ')', 'प्रोफेशनल प्राप्तियाँ 44ADA सीमा (' . N::inr($ch['ada']['limit']) . ') से अधिक');
            }
            if ($ch['ae'] && !$ch['ae']['ok']) {
                $flag('44ae_limit', 'More than 10 goods vehicles (44AE)', '10 से अधिक मालवाहक वाहन (44AE)');
            }
            if ($comp && ($comp['business']['checks']['audit']['reason'] ?? null) === 'low_profit') {
                $flag('low_profit', 'Profit declared below the presumptive rate with income above the basic exemption', 'मूल छूट से अधिक आय के साथ अनुमानित दर से कम मुनाफ़ा घोषित');
            }
        }

        $complex = array_values($complex);
        if ($mode === 'regular') {
            $reasons[] = ['code' => 'books', 'en' => 'You have business / professional income with regular books of accounts', 'hi' => 'आपकी बिज़नेस / प्रोफेशनल आय है जिसके नियमित खाते रखे जाते हैं'];

            return $this->out('ITR-3', array_merge($reasons, $complex));
        }
        if ($mode === 'presumptive') {
            if ($complex) {
                $reasons[] = ['code' => 'presumptive_plus', 'en' => 'Presumptive business income along with:', 'hi' => 'अनुमानित (प्रिज़म्प्टिव) बिज़नेस आय के साथ:'];

                return $this->out('ITR-3', array_merge($reasons, $complex));
            }
            $reasons[] = ['code' => 'presumptive', 'en' => 'Presumptive business / profession income (Sec 44AD / 44ADA / 44AE)', 'hi' => 'अनुमानित बिज़नेस / प्रोफेशन आय (धारा 44AD / 44ADA / 44AE)'];
            $reasons[] = ['code' => 'resident_50l', 'en' => 'Resident with total income up to ₹50 lakh', 'hi' => 'निवासी, कुल आय ₹50 लाख तक'];

            return $this->out('ITR-4', $reasons);
        }
        if ($complex) {
            return $this->out('ITR-2', $complex);
        }
        if (($f['kind'] ?? 'individual') === 'huf') {
            // ITR-1 is only for individuals; an HUF without business income files ITR-2
            return $this->out('ITR-2', [['code' => 'huf', 'en' => 'An HUF cannot use ITR-1 — without business income it files ITR-2', 'hi' => 'HUF ITR-1 नहीं भर सकता — बिज़नेस आय न हो तो ITR-2 भरता है']]);
        }
        $reasons[] = ['code' => 'resident_50l', 'en' => 'Resident individual with income up to ₹50 lakh', 'hi' => 'निवासी व्यक्ति, आय ₹50 लाख तक'];
        if ($a['salary'] ?? false) {
            $reasons[] = ['code' => 'salary', 'en' => 'Income from salary / pension', 'hi' => 'सैलरी / पेंशन से आय'];
        }
        if (($a['houseProperty'] ?? null) === 'one') {
            $reasons[] = ['code' => 'one_hp', 'en' => 'One house property', 'hi' => 'एक हाउस प्रॉपर्टी'];
        }
        $reasons[] = ['code' => 'os', 'en' => 'Interest / dividend income (other sources)', 'hi' => 'ब्याज / डिविडेंड आय (अन्य स्रोत)'];
        if (is_array($inc) && N::pos($inc['capitalGains']['ltcg112A'] ?? 0) > 0) {
            $reasons[] = ['code' => 'ltcg_small', 'en' => 'LTCG u/s 112A up to ₹1.25 lakh is allowed in ITR-1', 'hi' => 'धारा 112A में ₹1.25 लाख तक LTCG की अनुमति ITR-1 में है'];
        }

        return $this->out('ITR-1', $reasons);
    }

    private function out(string $type, array $reasons): array
    {
        return ['type' => $type, 'name' => self::NAMES[$type], 'reasons' => $reasons];
    }
}
