<?php

namespace App\Services\Extraction;

use App\Tax\Documents\DocumentCatalog;

/**
 * Free, offline field extraction with label patterns. Works on the text layer of
 * TRACES Form 16 / 26AS, bank certificates, broker P&L etc. Results are always
 * shown to the user for review ("extracted" → user confirms → "confirmed").
 */
class RuleParser
{
    /** Indian / plain amounts ≥ 100 (avoids section numbers like 17(1), 80C) */
    private const AMOUNT = '/(?<![\w.\/-])(\d{1,3}(?:,\d{2,3})+(?:\.\d{1,2})?|\d{3,}(?:\.\d{1,2})?)(?![\w\/-])/';

    /** field => list of label regexes (first match wins) */
    private const LABELS = [
        'form16' => [
            'grossSalary' => ['/gross\s+salary/i', '/\(d\)\s*total\b/i'],
            'perquisites' => ['/value\s+of\s+perquisites/i'],
            'hraReceived' => ['/house\s+rent\s+allowance/i'],
            'profTax' => ['/tax\s+on\s+employment|professional\s+tax/i'],
            'epf' => ['/section\s*80\s*C\b(?!C)/i'],
            'employerNps' => ['/80\s*CCD\s*\(\s*2\s*\)/i'],
            'tds' => ['/total\s+(amount\s+of\s+)?tax\s+deducted/i', '/tax\s+deducted\s+at\s+source/i', '/net\s+tax\s+payable/i'],
        ],
        'salaryslip' => [
            'grossSalary' => ['/gross\s+(earnings|salary|pay)|total\s+earnings/i'],
            'basic' => ['/\bbasic\b/i'],
            'hraReceived' => ['/\bhra\b|house\s+rent/i'],
            'epf' => ['/provident\s+fund|\bepf\b|\bpf\b/i'],
            'profTax' => ['/professional\s+tax|prof\.?\s*tax|\bp\.?\s*tax\b/i'],
            'tds' => ['/income\s+tax|\btds\b/i'],
            'employerNps' => ['/employer.{0,20}nps|nps.{0,20}employer|80\s*ccd\s*\(\s*2\s*\)/i'],
        ],
        'bank' => [
            'savings' => ['/savings?\s+(bank\s+)?(account\s+)?interest|interest\s+on\s+savings/i'],
            'fd' => ['/(fixed|term)\s+deposit|fd\s+interest|interest\s+on\s+(fd|deposit)/i'],
            'tds' => ['/tds|tax\s+deducted/i'],
        ],
        'homeloan' => [
            'interest' => ['/interest\s+(component|paid|amount)?/i'],
            'principal' => ['/principal\s+(component|repaid|amount)?/i'],
        ],
        'inv80c' => [
            'ppf' => ['/\bppf\b|public\s+provident/i'], 'elss' => ['/\belss\b|tax\s+saver/i'],
            'lic' => ['/\blic\b|life\s+insurance\s+premium/i'], 'tuitionFees' => ['/tuition/i'], 'nps' => ['/\bnps\b|80\s*CCD\s*\(\s*1B\s*\)/i'],
        ],
        'health' => ['self' => ['/self|family|insured/i'], 'parents' => ['/parent/i']],
        'rent' => ['monthlyRent' => ['/monthly\s+rent|rent\s+per\s+month/i'], 'annualRent' => ['/annual\s+rent|total\s+rent|rent\s+for\s+the\s+year/i']],
        'donation' => ['amount' => ['/amount|donation|sum\s+of/i']],
        'cg' => [
            'ltcg112A' => ['/long\s*term.*(equity|112\s*A)|ltcg.*(equity|112\s*A)|\b112A\b/i'],
            'stcg111A' => ['/short\s*term.*(equity|111\s*A)|stcg.*(equity|111\s*A)|\b111A\b/i'],
            'ltcgOther' => ['/long\s*term.*(debt|other|property)/i'],
            'stcgOther' => ['/short\s*term.*(debt|other)/i'],
        ],
        'books' => [
            'turnover' => ['/(revenue\s+from\s+operations|sales|turnover|gross\s+receipts)/i'],
            'otherIncome' => ['/other\s+income/i'], 'expenses' => ['/total\s+expenses|total\s+expenditure/i'],
            'depreciation' => ['/depreciation/i'], 'netProfit' => ['/net\s+profit|profit\s+for\s+the\s+year/i'],
            'debtors' => ['/sundry\s+debtors|trade\s+receivables/i'], 'creditors' => ['/sundry\s+creditors|trade\s+payables/i'],
            'stock' => ['/closing\s+stock|inventor/i'], 'cashInHand' => ['/cash\s+in\s+hand|cash\s+on\s+hand/i'],
            'capital' => ['/capital\s+account|proprietor.?s?\s+capital|owner.?s?\s+capital/i'], 'loans' => ['/loans?\s+(from|payable)|secured\s+loans|unsecured\s+loans/i'],
            'fixedAssets' => ['/fixed\s+assets|property,\s+plant/i'], 'bankBalance' => ['/balance\s+with\s+bank|bank\s+balance|cash\s+at\s+bank/i'],
        ],
        'financials' => [
            'revenue' => ['/revenue\s+from\s+operations|income\s+from\s+operations|sales\s*\(net\)/i'],
            'otherIncome' => ['/^\s*(ii\.?\s*)?other\s+income/im'],
            'interestIncome' => ['/interest\s+income|interest\s+(received\s+)?on\s+(fixed\s+|bank\s+)?deposits?|interest\s+from\s+banks?/i'],
            'dividendIncome' => ['/dividend\s+income|dividends?\s+received/i'],
            'rentIncome' => ['/rent(al)?\s+income|rent\s+received/i'],
            'gainsIncome' => ['/(net\s+)?(profit|gain)\s+on\s+(sale|disposal)\s+of\s+(property|fixed\s+assets|investments|assets)/i'],
            'materials' => ['/cost\s+of\s+materials?\s+consumed/i'],
            'purchases' => ['/purchases?\s+of\s+stock.in.trade|purchases?\s+of\s+traded\s+goods/i'],
            'inventoryChange' => ['/changes?\s+in\s+inventor/i'],
            'employee' => ['/employee\s+benefits?\s+expense|employee\s+cost|salaries\s+and\s+wages/i'],
            'finance' => ['/finance\s+costs?|interest\s+expense/i'],
            'depreciation' => ['/depreciation\s+and\s+amorti[sz]ation|depreciation/i'],
            'otherExpenses' => ['/^\s*(\w{1,3}\.?\s*)?other\s+expenses/im'],
            'pbt' => ['/profit\s*(\/\s*\(loss\)\s*)?before\s+(exceptional.*?and\s+)?tax/i'],
            'taxCurrent' => ['/current\s+tax/i'],
            'taxDeferred' => ['/deferred\s+tax(?!\s+(asset|liabilit))/i'],
            'pat' => ['/profit\s*(\/\s*\(loss\)\s*)?(for\s+the\s+(year|period)|after\s+tax)/i'],
            'shareCapital' => ['/share\s+capital|partners.?\s+capital/i'],
            'reserves' => ['/reserves\s+(and|&)\s+surplus|other\s+equity/i'],
            'ltBorrowings' => ['/long.term\s+borrowings/i'],
            'stBorrowings' => ['/short.term\s+borrowings/i'],
            'tradePayables' => ['/trade\s+payables|sundry\s+creditors/i'],
            'otherLiabilities' => ['/other\s+current\s+liabilities/i'],
            'provisions' => ['/short.term\s+provisions|provisions/i'],
            'ppe' => ['/property,?\s+plant\s+(and|&)\s+equipment|tangible\s+assets/i'],
            'cwip' => ['/capital\s+work.in.progress/i'],
            'intangibles' => ['/intangible\s+assets(?!\s+under)/i'],
            'investments' => ['/non.current\s+investments|investments/i'],
            'inventories' => ['/^\s*(\w{1,3}\.?\s*)?inventories/im'],
            'receivables' => ['/trade\s+receivables|sundry\s+debtors/i'],
            'cash' => ['/cash\s+and\s+(cash\s+equivalents|bank\s+balances)/i'],
            'loansAdvances' => ['/loans\s+and\s+advances/i'],
            'otherAssets' => ['/other\s+current\s+assets/i'],
            'totalAssets' => ['/^\s*total\s*(assets)?\s*[\d,]/im'],
        ],
        'taxaudit' => [
            'turnover' => ['/total\s+turnover|turnover\s*\/\s*gross\s+receipts/i'],
            'tdsDefaultExpense' => ['/40\s*\(\s*a\s*\)\s*\(\s*ia\s*\)|tax\s+(has\s+)?not\s+(been\s+)?deducted/i'],
            'cashPaymentsOverLimit' => ['/40A\s*\(\s*3\s*\)/i'],
            'unpaid43B' => ['/43B/i'],
            'msmeInterest' => ['/micro,?\s+small\s+and\s+medium|MSMED/i'],
            'deemed41' => ['/section\s+41/i'],
            'taxDepreciation' => ['/depreciation\s+allowable|total\s+depreciation/i'],
        ],
        'form10b' => [
            'grossReceipts' => ['/total\s+income\s+of\s+the\s+(trust|institution)|gross\s+receipts|total\s+receipts/i'],
            'applied' => ['/amount\s+applied|application\s+of\s+income/i'],
            'accumulated' => ['/accumulated\s+or\s+set\s+apart|accumulat(ed|ion)\s+u\/s\s+11\(2\)/i'],
            'corpusReceived' => ['/corpus\s+donations?/i'],
            'anonymousDonations' => ['/anonymous\s+donations?/i'],
        ],
        'prevreturn' => [
            'bfBusinessLoss' => ['/business\s+loss.*carried\s+forward|loss\s+to\s+be\s+carried\s+forward/i'],
            'unabsorbedDepreciation' => ['/unabsorbed\s+depreciation/i'],
            'matCredit' => ['/(mat|amt)\s+credit|115JAA|115JD/i'],
            'closingWdv' => ['/written\s+down\s+value\s+on\s+the\s+last\s+day|closing\s+wdv/i'],
        ],
        'gst' => ['turnover' => ['/total\s+taxable\s+(value|turnover)|aggregate\s+turnover|taxable\s+outward/i']],
        'tis' => ['salary' => ['/salary/i'], 'interest' => ['/interest/i'], 'dividend' => ['/dividend/i'], 'saleOfSecurities' => ['/sale\s+of\s+securities|units\s+of\s+mutual/i']],
    ];

    /** AIS / TIS / 26AS lines are classified by keywords. */
    private const AIS_KEYWORDS = [
        'salary' => ['/salary|tds-192\b|\b192\b(?!A)/i'],
        'savingsInterest' => ['/interest\s+from\s+savings|savings\s+bank|sft-016.*saving/i'],
        'fdInterest' => ['/interest\s+from\s+deposit|interest\s+other\s+than|term\s+deposit|194A/i'],
        'dividend' => ['/dividend/i'],
        'equitySale' => ['/sale\s+of\s+(listed\s+)?securities|units\s+of\s+mutual\s+fund|sale\s+of\s+units/i'],
        'professionalFees194J' => ['/194J|professional|technical\s+services/i'],
        'contractReceipts194C' => ['/194C|contract/i'],
        'rentReceived' => ['/194I|rent\s+(received|on)/i'],
        'gstTurnover' => ['/gst\s+turnover|gstr/i'],
    ];

    public function parse(string $type, string $text, ?array $json = null): array
    {
        $text = str_replace("\r", '', $text);
        $data = match ($type) {
            'form26as' => $this->form26as($text),
            'ais' => $json ? $this->aisJson($json) : $this->keywordLines($text, self::AIS_KEYWORDS),
            'bizbank' => $this->bankStatement($text),
            default => $this->labels($text, self::LABELS[$type] ?? []),
        };

        // identifiers
        if ($type === 'form16') {
            if (preg_match('/\b([A-Z]{4}[0-9]{5}[A-Z])\b/', $text, $m)) {
                $data['tan'] = $m[1];
            }
            if (preg_match('/name\s+and\s+address\s+of\s+the\s+employer[^\n]*\n\s*([^\n]{3,80})/i', $text, $m)) {
                $data['employer'] = trim(preg_replace('/\s{2,}.*/', '', $m[1]));
            }
        }
        if (in_array($type, ['rent', 'donation'], true) && preg_match_all('/\b([A-Z]{5}[0-9]{4}[A-Z])\b/', $text, $m)) {
            $data[$type === 'rent' ? 'landlordPan' : 'trustPan'] = end($m[1]);
        }
        if ($type === 'salaryslip') {
            if (preg_match('/\b(jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec)[a-z]*[\s\-\/,]+(20\d{2})\b/i', $text, $m)) {
                $data['month'] = ucfirst(strtolower($m[1])) . ' ' . $m[2];
            }
            $data['months'] = 1;
        }
        if (in_array($type, ['taxaudit', 'form10b'], true) && preg_match('/\bUDIN\W*([0-9]{8}[A-Z0-9]{10})\b/i', $text, $m)) {
            $data['udin'] = strtoupper($m[1]);
        }
        if ($type === 'financials' && !empty($data['otherIncome'])) {
            // "Other income" in the P&L is a total; keep only the part not already split out
            $split = 0;
            foreach (['interestIncome', 'dividendIncome', 'rentIncome', 'gainsIncome'] as $k) {
                $split += (float) ($data[$k] ?? 0);
            }
            if ($split > 0 && $split <= (float) $data['otherIncome']) {
                $data['otherIncomeTotal'] = (float) $data['otherIncome'];
                $data['otherIncome'] = (float) $data['otherIncome'] - $split;
            }
        }
        if ($type === 'financials' && empty($data['pbt']) && !empty($data['revenue'])) {
            $exp = 0;
            foreach (['materials', 'purchases', 'inventoryChange', 'employee', 'finance', 'depreciation', 'otherExpenses'] as $k) {
                $exp += (float) ($data[$k] ?? 0);
            }
            $other = $data['otherIncomeTotal'] ?? (($data['otherIncome'] ?? 0) + ($data['interestIncome'] ?? 0) + ($data['dividendIncome'] ?? 0) + ($data['rentIncome'] ?? 0) + ($data['gainsIncome'] ?? 0));
            $data['pbt'] = $data['revenue'] + $other - $exp;
        }
        if ($type === 'gst' && preg_match('/\b([0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][1-9A-Z]Z[0-9A-Z])\b/', $text, $m)) {
            $data['gstin'] = $m[1];
        }
        if ($type === 'rent') {
            if (empty($data['annualRent']) && !empty($data['monthlyRent'])) {
                $data['annualRent'] = $data['monthlyRent'] * 12;
            }
            foreach (['Mumbai', 'Delhi', 'Kolkata', 'Chennai', 'Bengaluru', 'Bangalore', 'Hyderabad', 'Pune', 'Ahmedabad', 'Noida', 'Gurugram', 'Gurgaon', 'Jaipur', 'Lucknow'] as $c) {
                if (stripos($text, $c) !== false) {
                    $data['city'] = $c;
                    break;
                }
            }
        }
        if ($type === 'donation' && preg_match('/\b(100|50)\s*%/', $text, $m)) {
            $data['rate'] = (int) $m[1];
        }
        if ($type === 'books' && empty($data['netProfit']) && isset($data['turnover'], $data['expenses'])) {
            $data['netProfit'] = $data['turnover'] + ($data['otherIncome'] ?? 0) - $data['expenses'] - ($data['depreciation'] ?? 0);
        }

        $fields = array_keys(DocumentCatalog::get($type)['fields'] ?? []);
        $found = count(array_intersect($fields, array_keys(array_filter($data, fn ($v) => $v !== null && $v !== '' && $v !== 0))));

        return ['data' => DocumentCatalog::clean($type, $data), 'confidence' => $fields ? round($found / count($fields), 2) : 0];
    }

    public static function amounts(string $line): array
    {
        preg_match_all(self::AMOUNT, $line, $m);

        return array_map(fn ($s) => (float) str_replace(',', '', $s), $m[1] ?? []);
    }

    private function labels(string $text, array $labels): array
    {
        $lines = explode("\n", $text);
        $out = [];
        foreach ($labels as $field => $patterns) {
            foreach ($patterns as $re) {
                foreach ($lines as $i => $line) {
                    if (!preg_match($re, $line, $m, PREG_OFFSET_CAPTURE)) {
                        continue;
                    }
                    $after = substr($line, $m[0][1] + strlen($m[0][0]));
                    $nums = self::amounts($after);
                    if (!$nums && isset($lines[$i + 1])) {
                        $nums = self::amounts($lines[$i + 1]);
                    }
                    if ($nums) {
                        $out[$field] = end($nums);
                        continue 3;
                    }
                }
            }
        }

        return $out;
    }

    private function keywordLines(string $text, array $map): array
    {
        $out = [];
        foreach (explode("\n", $text) as $line) {
            $nums = self::amounts($line);
            if (!$nums) {
                continue;
            }
            foreach ($map as $field => $patterns) {
                foreach ($patterns as $re) {
                    if (preg_match($re, $line)) {
                        $out[$field] = ($out[$field] ?? 0) + max($nums);
                        continue 3;
                    }
                }
            }
        }

        return $out;
    }

    /** Form 26AS: TDS rows "… 192 31-Mar-2026 F … 1,20,000.00 10,000.00 10,000.00" and tax-paid challans. */
    private function form26as(string $text): array
    {
        $out = ['tdsSalary' => 0, 'tdsBank' => 0, 'tdsBusiness' => 0, 'tdsOther' => 0, 'tcs' => 0, 'advanceTax' => 0, 'selfAssessment' => 0];
        $date = '(\d{2}[-\/](\w{3}|\d{2})[-\/]\d{4})';
        foreach (explode("\n", $text) as $line) {
            $nums = self::amounts($line);
            if (count($nums) < 2) {
                continue;
            }
            if (preg_match('/\b(206C\w*)\b/', $line) && preg_match("/$date/", $line)) {
                $out['tcs'] += end($nums);
            } elseif (preg_match('/\b(192A?|193|194[A-Z]{0,2}|195)\b/', $line, $m) && preg_match("/$date/", $line)) {
                $sec = $m[1];
                $bucket = match (true) {
                    $sec === '192' || $sec === '192A' => 'tdsSalary',
                    in_array($sec, ['193', '194A'], true) => 'tdsBank',
                    in_array($sec, ['194C', '194J', '194H', '194D', '194O', '194R'], true) => 'tdsBusiness',
                    default => 'tdsOther',
                };
                $out[$bucket] += end($nums);
            } elseif (preg_match('/\b0021\b/', $line) && preg_match('/\b(100|300)\b/', $line, $m)) {
                $out[$m[1] === '100' ? 'advanceTax' : 'selfAssessment'] += end($nums);
            }
        }

        return array_map(fn ($v) => round($v), $out);
    }

    /** AIS JSON (downloaded from the AIS utility): aggregate every amount by its description / code. */
    private function aisJson(array $json): array
    {
        $out = [];
        $walk = function ($node) use (&$walk, &$out) {
            if (!is_array($node)) {
                return;
            }
            $desc = '';
            foreach (['informationCode', 'infoCode', 'InformationCode', 'informationDescription', 'infoDesc', 'description', 'Information Description', 'section', 'Section'] as $k) {
                if (isset($node[$k]) && is_scalar($node[$k])) {
                    $desc .= ' ' . $node[$k];
                }
            }
            $amount = null;
            foreach (['reportedValue', 'amount', 'Amount', 'totalAmount', 'amountPaid', 'value', 'Reported Value', 'derivedValue'] as $k) {
                if (isset($node[$k]) && is_numeric(str_replace(',', '', (string) $node[$k]))) {
                    $amount = (float) str_replace(',', '', (string) $node[$k]);
                    break;
                }
            }
            if (trim($desc) !== '' && $amount !== null) {
                foreach (self::AIS_KEYWORDS as $field => $patterns) {
                    foreach ($patterns as $re) {
                        if (preg_match($re, $desc)) {
                            $out[$field] = ($out[$field] ?? 0) + $amount;

                            return;
                        }
                    }
                }
            }
            foreach ($node as $child) {
                $walk($child);
            }
        };
        $walk($json);

        return $out;
    }

    /** Bank statement: credits split into digital vs cash deposits. */
    private function bankStatement(string $text): array
    {
        $digital = 0;
        $cash = 0;
        $closing = null;
        foreach (explode("\n", $text) as $line) {
            $nums = self::amounts($line);
            if (!$nums) {
                continue;
            }
            if (preg_match('/closing\s+balance/i', $line)) {
                $closing = end($nums);
                continue;
            }
            if (!preg_match('/\b(cr|credit)\b|neft|imps|upi|rtgs|cash\s+dep|by\s+cash|cdm/i', $line)) {
                continue;
            }
            $amt = count($nums) >= 2 ? $nums[count($nums) - 2] : $nums[0];   // last number is usually the running balance
            if (preg_match('/cash\s+dep|by\s+cash|\bcdm\b|cash\s+deposit/i', $line)) {
                $cash += $amt;
            } else {
                $digital += $amt;
            }
        }

        return ['professionalDigital' => $digital, 'professionalCash' => $cash, 'closingBalance' => $closing];
    }
}
