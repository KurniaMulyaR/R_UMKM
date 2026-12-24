<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/**
 * Hitungan penyusutan aset. Komersial (untuk laporan usaha, dijurnal) dan fiskal (untuk pajak, hanya laporan) dipisah.
 * Tarif fiskal berasal dari tabel asset_fiscal_groups (PMK 72 Tahun 2023) sehingga bisa diperbarui tanpa mengubah kode.
 */
class AssetDepreciation
{
    /**
     * Penyusutan komersial satu bulan.
     *
     * @param  float  $accumulated  penyusutan yang sudah diposting
     * @param  float|null  $declineRate  tarif tahunan saldo menurun (0 sampai 1); null memakai 2 kali tarif garis lurus dari umur pakai
     */
    public static function monthly(string $method, float $cost, float $salvage, int $lifeMonths, float $accumulated, ?float $declineRate = null): float
    {
        $depreciable = max(0.0, $cost - $salvage);
        $remaining = round($depreciable - $accumulated, 2);
        if ($remaining <= 0) {
            return 0.0;
        }
        if ($method === 'declining_balance') {
            $rate = $declineRate ?? min(1.0, 2 / max(1.0, $lifeMonths / 12));
            $amount = round(($cost - $accumulated) * $rate / 12, 2);
        } else {
            $amount = round($depreciable / max(1, $lifeMonths), 2);
        }

        return round(min($amount, $remaining), 2);
    }

    /**
     * Penyusutan fiskal untuk satu tahun pajak. Mulai di bulan perolehan, tahun pertama dihitung proporsional bulan,
     * dan sisa nilai buku habis di tahun terakhir masa manfaat kelompok. Nilai sisa tidak dipakai di fiskal.
     *
     * @param  array{life_years: int, straight_line_rate: float, declining_balance_rate: ?float}  $group
     */
    public static function fiscalForYear(float $cost, string $purchaseDate, array $group, string $method, int $year): float
    {
        $purchase = Carbon::parse($purchaseDate);
        $firstYear = (int) $purchase->format('Y');
        $lastYear = $firstYear + (int) $group['life_years'];
        if ($year < $firstYear || $year > $lastYear || $cost <= 0) {
            return 0.0;
        }
        $firstFraction = (13 - (int) $purchase->format('n')) / 12;
        $useDeclining = $method === 'declining_balance' && $group['declining_balance_rate'] !== null;
        $rate = ($useDeclining ? (float) $group['declining_balance_rate'] : (float) $group['straight_line_rate']) / 100;
        $book = $cost;
        for ($current = $firstYear; $current <= $year; $current++) {
            $fraction = $current === $firstYear ? $firstFraction : 1.0;
            $amount = $useDeclining ? $book * $rate * $fraction : $cost * $rate * $fraction;
            if ($current === $lastYear) {
                $amount = $book;
            }
            $amount = round(min($amount, $book), 2);
            if ($current === $year) {
                return $amount;
            }
            $book = round($book - $amount, 2);
        }

        return 0.0;
    }
}
