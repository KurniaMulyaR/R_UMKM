<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Parameter pajak dan BPJS. Nilai bawaan ada di config/payroll.php; pengelola platform dapat menimpa
 * tiap kunci lewat tabel payroll_parameters tanpa mengubah kode.
 */
class PayrollRates
{
    public const KEYS = ['ptkp', 'ter_category', 'ter', 'pasal17', 'biaya_jabatan', 'bpjs', 'due_day'];

    /**
     * @return array<string, mixed>
     */
    public static function all(): array
    {
        $rates = (array) config('payroll');
        foreach (DB::table('payroll_parameters')->get() as $row) {
            $value = json_decode((string) $row->value, true);
            if (in_array($row->key, self::KEYS, true) && is_array($value) && self::validate($row->key, $value) === null) {
                $rates[$row->key] = $value;
            }
        }

        return $rates;
    }

    /**
     * @return array<string, mixed>
     */
    public static function defaults(): array
    {
        return array_intersect_key((array) config('payroll'), array_flip(self::KEYS));
    }

    /**
     * Pemeriksaan bentuk nilai penimpa; mengembalikan pesan galat atau null bila valid.
     */
    public static function validate(string $key, mixed $value): ?string
    {
        if (! in_array($key, self::KEYS, true) || ! is_array($value) || $value === []) {
            return 'Nilai harus berupa JSON objek atau daftar yang tidak kosong.';
        }
        if ($key === 'ter') {
            foreach (['A', 'B', 'C'] as $category) {
                $rows = $value[$category] ?? null;
                if (! is_array($rows) || $rows === []) {
                    return 'Tabel TER kategori '.$category.' wajib ada.';
                }
                $error = self::validateBrackets($rows, 'TER '.$category);
                if ($error !== null) {
                    return $error;
                }
            }

            return null;
        }
        if ($key === 'pasal17') {
            return self::validateBrackets($value, 'Pasal 17');
        }
        if ($key === 'ptkp') {
            foreach ($value as $status => $amount) {
                if (! is_string($status) || ! is_numeric($amount) || $amount < 0) {
                    return 'PTKP harus berupa pasangan status dan angka.';
                }
            }

            return null;
        }
        if ($key === 'ter_category') {
            foreach ($value as $status => $category) {
                if (! is_string($status) || ! in_array($category, ['A', 'B', 'C'], true)) {
                    return 'Kategori TER hanya boleh A, B, atau C.';
                }
            }

            return null;
        }
        if ($key === 'biaya_jabatan') {
            return is_numeric($value['percent'] ?? null) && is_numeric($value['max_per_month'] ?? null) ? null : 'Isi percent dan max_per_month.';
        }
        if ($key === 'due_day') {
            foreach (['bpjs_kesehatan', 'bpjs_ketenagakerjaan', 'pph21'] as $kind) {
                $day = $value[$kind] ?? null;
                if (! is_int($day) || $day < 1 || $day > 28) {
                    return 'Tanggal jatuh tempo '.$kind.' harus 1 sampai 28.';
                }
            }

            return null;
        }
        foreach (['kesehatan', 'jht', 'jp', 'jkm'] as $program) {
            $row = $value[$program] ?? null;
            if (! is_array($row) || ! is_numeric($row['employee'] ?? null) || ! is_numeric($row['company'] ?? null) || (($row['wage_cap'] ?? null) !== null && ! is_numeric($row['wage_cap']))) {
                return 'Program '.$program.' perlu employee, company, dan wage_cap.';
            }
        }

        return is_array($value['jkk_options'] ?? null) && $value['jkk_options'] !== [] ? null : 'jkk_options wajib berupa daftar tarif.';
    }

    /**
     * @param  array<int, mixed>  $rows
     */
    private static function validateBrackets(array $rows, string $label): ?string
    {
        $rows = array_values($rows);
        $previous = -1.0;
        $last = count($rows) - 1;
        foreach ($rows as $index => $row) {
            if (! is_array($row) || count($row) !== 2 || ! is_numeric($row[1])) {
                return 'Baris '.$label.' harus berbentuk [batas, tarif].';
            }
            if ($row[0] === null) {
                if ($index !== $last) {
                    return 'Batas kosong hanya boleh di baris terakhir '.$label.'.';
                }

                continue;
            }
            if (! is_numeric($row[0]) || (float) $row[0] <= $previous) {
                return 'Batas '.$label.' harus naik berurutan.';
            }
            $previous = (float) $row[0];
        }

        return $rows[$last][0] === null ? null : 'Baris terakhir '.$label.' harus tanpa batas (null).';
    }
}
