<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/**
 * Hitungan murabahah: margin dihitung sekali di awal dari pokok pembiayaan (flat, per tahun), lalu dikunci di akad.
 */
class InstallmentMath
{
    public static function margin(float $financed, float $ratePerYear, int $months): float
    {
        return round($financed * $ratePerYear / 100 * $months / 12, 2);
    }

    /**
     * Cicilan tetap tiap bulan; selisih pembulatan ditanggung cicilan terakhir.
     *
     * @return list<array{sequence: int, due_date: string, principal: float, margin: float, amount: float}>
     */
    public static function schedule(float $financed, float $margin, int $months, Carbon $firstDue, int $startSequence = 1): array
    {
        $total = round($financed + $margin, 2);
        $baseAmount = round($total / $months, 2);
        $baseMargin = round($margin / $months, 2);
        $rows = [];
        $amountLeft = $total;
        $marginLeft = $margin;
        for ($i = 0; $i < $months; $i++) {
            $last = $i === $months - 1;
            $amount = $last ? round($amountLeft, 2) : $baseAmount;
            $marginPart = $last ? round($marginLeft, 2) : $baseMargin;
            $rows[] = ['sequence' => $startSequence + $i, 'due_date' => (clone $firstDue)->addMonthsNoOverflow($i)->toDateString(), 'principal' => round($amount - $marginPart, 2), 'margin' => $marginPart, 'amount' => $amount];
            $amountLeft -= $amount;
            $marginLeft -= $marginPart;
        }

        return $rows;
    }

    /**
     * @return array{schemes: array<int, float>, min_dp_percent: float, fine_enabled: bool, fine_amount: float, early_discount_percent: float, show_in_catalog: bool}
     */
    public static function settings(object $tenant): array
    {
        $stored = (json_decode((string) $tenant->settings, true) ?: [])['installment'] ?? [];
        $schemes = [];
        foreach ($stored['schemes'] ?? [] as $months => $margin) {
            $schemes[(int) $months] = (float) $margin;
        }
        ksort($schemes);

        return ['schemes' => $schemes, 'min_dp_percent' => (float) ($stored['min_dp_percent'] ?? 0), 'fine_enabled' => (bool) ($stored['fine_enabled'] ?? false),
            'fine_amount' => (float) ($stored['fine_amount'] ?? 0), 'early_discount_percent' => (float) ($stored['early_discount_percent'] ?? 0), 'show_in_catalog' => (bool) ($stored['show_in_catalog'] ?? false)];
    }
}
