<?php

namespace App\Tax;

use App\Tax\Num as N;

/**
 * Schedule BP.
 *   presumptive → 44AD (business), 44ADA (profession), 44AE (goods vehicles) → ITR-4
 *   regular     → profit from books of accounts (P&L)                          → ITR-3
 */
class BusinessCalculator
{
    public static function empty(): array
    {
        return [
            'tradeName' => '', 'nature' => '', 'natureCode' => '', 'gstin' => '',
            'adDigital' => 0, 'adCash' => 0, 'adDeclared' => 0,
            'adaReceipts' => 0, 'adaCash' => 0, 'adaDeclared' => 0,
            'aeVehicles' => 0, 'aeLightMonths' => 0, 'aeHeavyTonMonths' => 0, 'aeDeclared' => 0, 'vehicles' => [],
            'bookType' => 'business', 'turnover' => 0, 'turnoverCash' => 0, 'otherIncome' => 0,
            'expenses' => 0, 'depreciation' => 0,
            'debtors' => 0, 'creditors' => 0, 'stock' => 0, 'cashInHand' => 0,
            'capital' => 0, 'loans' => 0, 'fixedAssets' => 0, 'bankBalance' => 0,
        ];
    }

    public static function compute(?array $b, ?string $mode, array $R): array
    {
        $z = [
            'mode' => 'none', 'ad_turnover' => 0, 'ad_min' => 0, 'ad_income' => 0, 'ad_declared_low' => false,
            'ada_receipts' => 0, 'ada_min' => 0, 'ada_income' => 0, 'ada_declared_low' => false,
            'ae_min' => 0, 'ae_income' => 0, 'ae_vehicles' => 0,
            'net' => 0, 'loss' => 0, 'total' => 0,
        ];
        if (!$b || !$mode || $mode === 'none') {
            return $z;
        }
        $P = $R['presumptive'];

        if ($mode === 'presumptive') {
            $adT = N::pos($b['adDigital'] ?? 0) + N::pos($b['adCash'] ?? 0);
            $adMin = N::pos($b['adDigital'] ?? 0) * $P['44AD_digital_rate'] + N::pos($b['adCash'] ?? 0) * $P['44AD_cash_rate'];
            $adDecl = N::pos($b['adDeclared'] ?? 0);
            $adIncome = $adT > 0 ? max($adDecl, $adMin) : 0;

            $adaR = N::pos($b['adaReceipts'] ?? 0);
            $adaMin = $adaR * $P['44ADA_rate'];
            $adaDecl = N::pos($b['adaDeclared'] ?? 0);
            $adaIncome = $adaR > 0 ? max($adaDecl, $adaMin) : 0;

            [$aeMin, $aeCount] = self::aeMinimum($b, $P);
            $aeIncome = $aeMin > 0 ? max(N::pos($b['aeDeclared'] ?? 0), $aeMin) : 0;

            return array_merge($z, [
                'mode' => 'presumptive',
                'ad_turnover' => N::r($adT), 'ad_min' => N::r($adMin), 'ad_income' => N::r($adIncome),
                'ad_declared_low' => $adDecl > 0 && $adDecl < $adMin,
                'ada_receipts' => N::r($adaR), 'ada_min' => N::r($adaMin), 'ada_income' => N::r($adaIncome),
                'ada_declared_low' => $adaDecl > 0 && $adaDecl < $adaMin,
                'ae_min' => N::r($aeMin), 'ae_income' => N::r($aeIncome), 'ae_vehicles' => $aeCount,
                'total' => N::r($adIncome + $adaIncome + $aeIncome),
            ]);
        }

        // regular books
        $net = N::pos($b['turnover'] ?? 0) + N::pos($b['otherIncome'] ?? 0) - N::pos($b['expenses'] ?? 0) - N::pos($b['depreciation'] ?? 0);

        return array_merge($z, [
            'mode' => 'regular',
            'net' => N::r($net),
            'loss' => N::r(min(0, $net)),
            'total' => N::r(max(0, $net)),
        ]);
    }

    /** 44AE: Rs 7,500 per vehicle-month (≤ 12 MT), Rs 1,000 per ton per month above 12 MT. */
    private static function aeMinimum(array $b, array $P): array
    {
        $vehicles = array_values(array_filter((array) ($b['vehicles'] ?? []), 'is_array'));
        if ($vehicles) {
            $min = 0;
            foreach ($vehicles as $v) {
                $months = min(12, N::pos($v['months'] ?? 12));
                $ton = N::pos($v['tonnage'] ?? 0);
                $min += $ton > $P['44AE_heavy_tonnage'] ? $ton * $P['44AE_per_ton_month'] * $months : $P['44AE_per_vehicle_month'] * $months;
            }

            return [$min, count($vehicles)];
        }
        $min = N::pos($b['aeLightMonths'] ?? 0) * $P['44AE_per_vehicle_month'] + N::pos($b['aeHeavyTonMonths'] ?? 0) * $P['44AE_per_ton_month'];

        return [$min, (int) N::pos($b['aeVehicles'] ?? 0)];
    }

    /** Presumptive eligibility and 44AB tax-audit requirement. */
    public static function checks(?array $b, ?string $mode, array $R, ?float $totalIncome = null, ?float $basicExemption = null): array
    {
        $P = $R['presumptive'];
        $A = $R['audit_44ab'];
        $out = ['ad' => null, 'ada' => null, 'ae' => null, 'audit' => null];
        if (!$b || !$mode || $mode === 'none') {
            return $out;
        }
        $share = fn (float $cash, float $total) => $total > 0 ? $cash / $total : 0;

        if ($mode === 'presumptive') {
            $digital = N::pos($b['adDigital'] ?? 0);
            $cash = N::pos($b['adCash'] ?? 0);
            $adT = $digital + $cash;
            if ($adT > 0) {
                $limit = $share($cash, $adT) <= $P['cash_share_for_higher_limit'] ? $P['44AD_limit_digital'] : $P['44AD_limit'];
                $min = $digital * $P['44AD_digital_rate'] + $cash * $P['44AD_cash_rate'];
                $decl = N::pos($b['adDeclared'] ?? 0);
                $out['ad'] = ['turnover' => N::r($adT), 'limit' => $limit, 'ok' => $adT <= $limit, 'cash_share' => round($share($cash, $adT), 4), 'declared_low' => $decl > 0 && $decl < $min, 'minimum' => N::r($min)];
            }
            $adaR = N::pos($b['adaReceipts'] ?? 0);
            if ($adaR > 0) {
                $adaCash = N::pos($b['adaCash'] ?? 0);
                $limit = $share($adaCash, $adaR) <= $P['cash_share_for_higher_limit'] ? $P['44ADA_limit_digital'] : $P['44ADA_limit'];
                $decl = N::pos($b['adaDeclared'] ?? 0);
                $out['ada'] = ['turnover' => N::r($adaR), 'limit' => $limit, 'ok' => $adaR <= $limit, 'cash_share' => round($share($adaCash, $adaR), 4), 'declared_low' => $decl > 0 && $decl < $adaR * $P['44ADA_rate'], 'minimum' => N::r($adaR * $P['44ADA_rate'])];
            }
            [$aeMin, $count] = self::aeMinimum($b, $P);
            if ($count > 0 || $aeMin > 0) {
                $out['ae'] = ['vehicles' => $count, 'limit' => $P['44AE_max_vehicles'], 'ok' => $count <= $P['44AE_max_vehicles'], 'minimum' => N::r($aeMin)];
            }

            // 44AD(5)/44ADA(4): lower profit than presumptive AND income above basic exemption → books + audit
            $low = ($out['ad']['declared_low'] ?? false) || ($out['ada']['declared_low'] ?? false);
            if ($low && $totalIncome !== null && $basicExemption !== null && $totalIncome > $basicExemption) {
                $out['audit'] = ['turnover' => N::r($adT + $adaR), 'limit' => 0, 'required' => true, 'reason' => 'low_profit'];
            }
        }

        if ($mode === 'regular') {
            $t = N::pos($b['turnover'] ?? 0);
            $cashShare = $share(N::pos($b['turnoverCash'] ?? 0), $t);
            $limit = ($b['bookType'] ?? 'business') === 'profession'
                ? $A['profession']
                : ($cashShare <= $P['cash_share_for_higher_limit'] ? $A['business_digital'] : $A['business']);
            $out['audit'] = ['turnover' => N::r($t), 'limit' => $limit, 'required' => $t > $limit, 'reason' => 'turnover', 'cash_share' => round($cashShare, 4)];
        }

        return $out;
    }
}
