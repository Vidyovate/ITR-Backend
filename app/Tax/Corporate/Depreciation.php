<?php

namespace App\Tax\Corporate;

use App\Tax\Num as N;

/**
 * Schedule DPM / DOA — depreciation on blocks of assets (written-down value method).
 * Mirrors the ITR-6 utility: full rate on (opening WDV + additions used ≥180 days − sale),
 * half rate on additions used <180 days (after absorbing any negative balance), additional
 * depreciation u/s 32(1)(iia) on new plant & machinery, and short-term capital gain u/s 50
 * when the sale value exceeds the whole block.
 */
class Depreciation
{
    /**
     * @param array $blocks list of ['key','opening','add180','addLess180','sale','newPm180','newPmLess180','additionalBf']
     * @param array $R      corporate rules for the year
     * @param bool  $newRegime 115BA / 115BAA / 115BAB (rates capped at 40%, no additional depreciation)
     * @param bool  $manufacturing additional depreciation is only for manufacturing / power businesses
     */
    public static function compute(array $blocks, array $R, bool $newRegime = false, bool $manufacturing = false): array
    {
        $defs = $R['depreciation_blocks'];
        $rows = [];
        $total = 0;
        $stcg = 0;
        foreach ($blocks as $b) {
            $key = (string) ($b['key'] ?? '');
            if (!isset($defs[$key])) {
                continue;
            }
            $def = $defs[$key];
            $rate = (float) $def['rate'];
            if ($newRegime) {
                $rate = min($rate, (float) $R['max_depreciation_rate_new_regime']);
            }
            $open = N::pos($b['opening'] ?? 0);
            $a180 = N::pos($b['add180'] ?? 0);
            $aLess = N::pos($b['addLess180'] ?? 0);
            $sale = N::pos($b['sale'] ?? 0);
            if ($open + $a180 + $aLess + $sale <= 0) {
                continue;
            }

            $fullBase = max(0, $open + $a180 - $sale);
            $halfBase = max(0, $aLess + min(0, $open + $a180 - $sale));
            $full = N::r($fullBase * $rate / 100);
            $half = N::r($halfBase * $rate / 200);

            $addl = 0;
            if ($def['additional'] && !$newRegime && $manufacturing) {
                $ar = (float) $R['additional_depreciation_rate'];
                $addl = N::r(min(N::pos($b['newPm180'] ?? 0), $a180) * $ar / 100)
                    + N::r(min(N::pos($b['newPmLess180'] ?? 0), $aLess) * $ar / 200)
                    + N::r(N::pos($b['additionalBf'] ?? 0));
            }
            // depreciation can never exceed what is left in the block
            $dep = min($full + $half + $addl, $fullBase + $halfBase);
            $gain = max(0, $sale - ($open + $a180 + $aLess));          // block wiped out → STCG u/s 50
            $closing = max(0, $open + $a180 + $aLess - $sale - $dep);

            $rows[] = [
                'key' => $key, 'label' => $def['label'], 'group' => $def['group'], 'rate' => $rate,
                'opening' => N::r($open), 'add180' => N::r($a180), 'addLess180' => N::r($aLess), 'sale' => N::r($sale),
                'full_base' => N::r($fullBase), 'half_base' => N::r($halfBase),
                'full' => $full, 'half' => $half, 'additional' => $addl, 'depreciation' => N::r($dep),
                'closing_wdv' => N::r($closing), 'stcg_50' => N::r($gain),
                // half of the additional depreciation on assets used < 180 days is claimed next year
                'additional_cf' => (!$newRegime && $manufacturing && $def['additional']) ? N::r(min(N::pos($b['newPmLess180'] ?? 0), $aLess) * (float) $R['additional_depreciation_rate'] / 200) : 0,
            ];
            $total += $dep;
            $stcg += $gain;
        }

        return ['blocks' => $rows, 'total' => N::r($total), 'stcg_50' => N::r($stcg)];
    }
}
