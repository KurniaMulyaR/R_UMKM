<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/**
 * Hitungan tarif sewa dan denda keterlambatan. Murni hitungan, tanpa akses database.
 */
class RentalPricing
{
    public const BASES = ['hour' => 'Per jam', 'day' => 'Per hari', 'week' => 'Per minggu'];

    private const MINUTES = ['hour' => 60, 'day' => 1440, 'week' => 10080];

    public static function periods(string $basis, Carbon $from, Carbon $to): int
    {
        $minutes = max(0, $from->diffInMinutes($to, false));

        return max(1, (int) ceil($minutes / self::MINUTES[$basis]));
    }

    /**
     * Tarif per periode untuk satu alat, atau null bila alat itu tidak punya tarif di dasar tersebut.
     */
    public static function rate(object $item, string $basis): ?float
    {
        $value = $item->{'rate_'.$basis} ?? null;

        return $value !== null && (float) $value > 0 ? (float) $value : null;
    }

    /**
     * Pilih dasar tarif termurah yang dimiliki semua alat. Dasar yang diminta pelanggan dipakai apa adanya.
     *
     * @param  iterable<object>  $items
     * @return array{basis: string, periods: int, total: float}
     */
    public static function quote(iterable $items, string $requested, Carbon $from, Carbon $to): array
    {
        $items = collect($items);
        $bases = $requested === 'auto' ? array_keys(self::BASES) : [$requested];
        $best = null;
        foreach ($bases as $basis) {
            if ($items->contains(fn ($item) => self::rate($item, $basis) === null)) {
                continue;
            }
            $periods = self::periods($basis, $from, $to);
            $total = round($items->sum(fn ($item) => self::rate($item, $basis) * $periods), 2);
            if ($best === null || $total < $best['total']) {
                $best = ['basis' => $basis, 'periods' => $periods, 'total' => $total];
            }
        }

        return $best ?? ['basis' => '', 'periods' => 0, 'total' => 0.0];
    }

    /**
     * Denda terlambat satu baris. Masa tenggang dipotong dulu, sisanya dibulatkan ke atas per periode tarif.
     */
    public static function lateCharge(object $line, string $basis, Carbon $due, Carbon $returned): float
    {
        if ($line->late_fee_type === 'none' || (float) $line->late_fee_value <= 0) {
            return 0.0;
        }
        $lateMinutes = $due->diffInMinutes($returned, false) - (int) $line->late_grace_minutes;
        if ($lateMinutes <= 0) {
            return 0.0;
        }
        $periods = (int) ceil($lateMinutes / self::MINUTES[$basis]);
        $perPeriod = $line->late_fee_type === 'percent' ? (float) $line->rate * (float) $line->late_fee_value / 100 : (float) $line->late_fee_value;
        $charge = round($perPeriod * $periods, 2);
        if ($line->late_fee_max !== null && (float) $line->late_fee_max > 0) {
            $charge = min($charge, (float) $line->late_fee_max);
        }

        return $charge;
    }
}
