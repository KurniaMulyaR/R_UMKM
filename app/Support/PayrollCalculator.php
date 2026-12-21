<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Hitung iuran BPJS dan PPh 21 untuk tiap baris payroll, lalu gaji bersihnya.
 * PPh 21 pegawai tetap: tarif efektif bulanan (TER) pada Januari sampai November, tarif Pasal 17 pada Desember.
 * Keduanya mati bawaan per toko, jadi payroll lama tidak berubah sampai pemilik mengaktifkannya.
 */
class PayrollCalculator
{
    /**
     * @return array{bpjs_enabled: bool, pph21_enabled: bool, jkk_rate: float, employer_premium_taxable: bool, umk: float}
     */
    public static function settings(object $tenant): array
    {
        $stored = (json_decode((string) $tenant->settings, true) ?: [])['payroll'] ?? [];

        return ['bpjs_enabled' => (bool) ($stored['bpjs_enabled'] ?? false), 'pph21_enabled' => (bool) ($stored['pph21_enabled'] ?? false),
            'jkk_rate' => (float) ($stored['jkk_rate'] ?? 0.24), 'employer_premium_taxable' => (bool) ($stored['employer_premium_taxable'] ?? true), 'umk' => (float) ($stored['umk'] ?? 0)];
    }

    /**
     * Tarif TER (persen) untuk status PTKP dan penghasilan bruto bulanan.
     *
     * @param  array<string, mixed>  $rates
     */
    public static function terRate(array $rates, string $ptkp, float $gross): float
    {
        $category = $rates['ter_category'][$ptkp] ?? 'A';
        foreach ($rates['ter'][$category] ?? [] as $row) {
            if ($row[0] === null || $gross <= (float) $row[0]) {
                return (float) $row[1];
            }
        }

        return 0.0;
    }

    /**
     * PPh setahun menurut tarif Pasal 17 atas PKP, dibulatkan ke bawah ke rupiah penuh.
     *
     * @param  array<int, array{0: int|float|null, 1: int|float}>  $brackets
     */
    public static function pasal17(array $brackets, float $pkp): float
    {
        $tax = 0.0;
        $lower = 0.0;
        foreach ($brackets as $row) {
            $upper = $row[0] === null ? INF : (float) $row[0];
            if ($pkp > $lower) {
                $tax += (min($pkp, $upper) - $lower) * (float) $row[1] / 100;
            }
            if ($pkp <= $upper) {
                break;
            }
            $lower = $upper;
        }

        return floor($tax);
    }

    /**
     * @param  array<string, mixed>  $rates
     * @param  array{bpjs_enabled: bool, jkk_rate: float}  $settings
     * @return array<string, float>
     */
    public static function bpjs(?object $employee, float $wage, array $settings, array $rates): array
    {
        $out = ['bpjs_kes_employee' => 0.0, 'bpjs_jht_employee' => 0.0, 'bpjs_jp_employee' => 0.0, 'bpjs_kes_company' => 0.0, 'bpjs_jht_company' => 0.0, 'bpjs_jp_company' => 0.0, 'bpjs_jkk_company' => 0.0, 'bpjs_jkm_company' => 0.0];
        if (! $settings['bpjs_enabled'] || $employee === null) {
            return $out;
        }
        $part = static function (array $program, float $wage, string $side): float {
            $basis = ($program['wage_cap'] ?? null) === null ? $wage : min($wage, (float) $program['wage_cap']);

            return round($basis * (float) $program[$side] / 100, 0);
        };
        $bpjs = $rates['bpjs'];
        if ($employee->bpjs_kesehatan_enrolled) {
            $out['bpjs_kes_employee'] = $part($bpjs['kesehatan'], $wage, 'employee');
            $out['bpjs_kes_company'] = $part($bpjs['kesehatan'], $wage, 'company');
        }
        if ($employee->bpjs_tk_enrolled) {
            $out['bpjs_jht_employee'] = $part($bpjs['jht'], $wage, 'employee');
            $out['bpjs_jht_company'] = $part($bpjs['jht'], $wage, 'company');
            $out['bpjs_jp_employee'] = $part($bpjs['jp'], $wage, 'employee');
            $out['bpjs_jp_company'] = $part($bpjs['jp'], $wage, 'company');
            $out['bpjs_jkm_company'] = $part($bpjs['jkm'], $wage, 'company');
            $out['bpjs_jkk_company'] = round($wage * $settings['jkk_rate'] / 100, 0);
        }

        return $out;
    }

    /**
     * Penghasilan bruto, iuran pensiun, dan PPh 21 karyawan di bulan-bulan sebelumnya pada tahun yang sama (hanya payroll yang sudah diposting).
     *
     * @return array{gross: float, pension: float, tax: float, count: int}
     */
    public static function yearToDate(string $tenantId, string $employeeId, string $periodKey): array
    {
        $rows = DB::table('payroll_items')->join('payroll_runs', 'payroll_runs.id', '=', 'payroll_items.payroll_run_id')->where('payroll_items.tenant_id', $tenantId)
            ->where('payroll_items.employee_id', $employeeId)->where('payroll_runs.period_key', '>=', substr($periodKey, 0, 4).'-01')->where('payroll_runs.period_key', '<', $periodKey)
            ->whereIn('payroll_runs.status', ['posted', 'paid'])->get(['payroll_items.taxable_gross', 'payroll_items.bpjs_jht_employee', 'payroll_items.bpjs_jp_employee', 'payroll_items.pph21']);

        return ['gross' => round((float) $rows->sum('taxable_gross'), 2), 'pension' => round((float) $rows->sum('bpjs_jht_employee') + (float) $rows->sum('bpjs_jp_employee'), 2),
            'tax' => round((float) $rows->sum('pph21'), 2), 'count' => $rows->count()];
    }

    /**
     * @param  array<string, mixed>  $rates
     * @param  array<string, mixed>  $settings
     * @param  array{gross: float, pension: float, tax: float, count: int}|null  $history
     * @return array<string, mixed>
     */
    public static function compute(?object $employee, object $item, string $periodKey, array $settings, array $rates, ?array $history): array
    {
        $wage = (float) $item->base_salary + (float) $item->allowance;
        $gross = $wage + (float) $item->bonus;
        $bpjs = self::bpjs($employee, $wage, $settings, $rates);
        $taxable = $gross + ($settings['employer_premium_taxable'] ? $bpjs['bpjs_kes_company'] + $bpjs['bpjs_jkk_company'] + $bpjs['bpjs_jkm_company'] : 0.0);
        $tax = ['pph21' => 0.0, 'pph21_method' => null, 'pph21_rate' => null, 'ptkp_status' => null, 'tax_warning' => null];

        if ($settings['pph21_enabled'] && $employee !== null) {
            $ptkp = isset($rates['ptkp'][$employee->ptkp_status ?? '']) ? $employee->ptkp_status : 'TK/0';
            $tax['ptkp_status'] = $ptkp;
            if (($employee->employment_type ?? 'tetap') === 'harian') {
                $tax['pph21_method'] = 'manual';
                $tax['tax_warning'] = 'Pekerja harian: PPh 21 dihitung manual, isi kolom PPh 21 bila perlu.';
            } elseif (substr($periodKey, 5, 2) !== '12') {
                $rate = self::terRate($rates, $ptkp, $taxable);
                $tax['pph21'] = floor($taxable * $rate / 100);
                $tax['pph21_method'] = 'ter';
                $tax['pph21_rate'] = $rate;
            } else {
                $history ??= ['gross' => 0.0, 'pension' => 0.0, 'tax' => 0.0, 'count' => 0];
                $year = (int) substr($periodKey, 0, 4);
                $joined = $employee->joined_on ? strtotime((string) $employee->joined_on) : false;
                $months = ($joined !== false && (int) date('Y', $joined) === $year) ? max(1, 13 - (int) date('n', $joined)) : 12;
                $annualGross = $history['gross'] + $taxable;
                $jabatan = min($annualGross * (float) $rates['biaya_jabatan']['percent'] / 100, (float) $rates['biaya_jabatan']['max_per_month'] * $months);
                $neto = $annualGross - $jabatan - ($history['pension'] + $bpjs['bpjs_jht_employee'] + $bpjs['bpjs_jp_employee']);
                $pkp = max(0.0, floor(($neto - (float) $rates['ptkp'][$ptkp] * $months / 12) / 1000) * 1000);
                $tax['pph21'] = max(0.0, self::pasal17($rates['pasal17'], $pkp) - $history['tax']);
                $tax['pph21_method'] = 'pasal17';
                if ($history['count'] < $months - 1) {
                    $tax['tax_warning'] = 'Riwayat Jan-Nov tidak lengkap ('.$history['count'].' dari '.($months - 1).' bulan di sistem); periksa PPh 21 Desember.';
                }
            }
            if ($tax['pph21_method'] !== 'manual' && trim((string) ($employee->npwp ?? '')) === '') {
                $tax['pph21'] = floor(round($tax['pph21'] * (float) config('payroll.no_npwp_multiplier'), 4));
            }
        }
        if ($item->pph21_override !== null) {
            $tax['pph21'] = round((float) $item->pph21_override, 0);
            $tax['pph21_method'] = 'manual';
        }

        return ['taxable_gross' => round($taxable, 2)] + $bpjs + $tax;
    }

    /**
     * Hitung ulang semua baris payroll draft dan total gaji bersihnya.
     */
    public static function recalculate(object $tenant, string $runId): void
    {
        $run = DB::table('payroll_runs')->where('tenant_id', $tenant->id)->where('id', $runId)->first();
        abort_unless($run !== null, 404);
        $items = DB::table('payroll_items')->where('payroll_run_id', $runId)->get();
        $employees = DB::table('employees')->where('tenant_id', $tenant->id)->whereIn('id', $items->pluck('employee_id'))->get()->keyBy('id');
        $settings = self::settings($tenant);
        $rates = PayrollRates::all();
        $december = substr($run->period_key, 5, 2) === '12' && $settings['pph21_enabled'];
        $total = 0.0;
        foreach ($items as $item) {
            $history = $december ? self::yearToDate($tenant->id, $item->employee_id, $run->period_key) : null;
            $values = self::compute($employees[$item->employee_id] ?? null, $item, $run->period_key, $settings, $rates, $history);
            $gross = (float) $item->base_salary + (float) $item->allowance + (float) $item->bonus;
            $employeeBpjs = $values['bpjs_kes_employee'] + $values['bpjs_jht_employee'] + $values['bpjs_jp_employee'];
            $net = round($gross - (float) $item->deduction - (float) $item->advance_deduction - $employeeBpjs - $values['pph21'], 2);
            if ($net < 0) {
                throw ValidationException::withMessages(['items' => 'Potongan, iuran BPJS, dan PPh 21 '.$item->employee_name.' melebihi penghasilan.']);
            }
            DB::table('payroll_items')->where('id', $item->id)->update($values + ['net_pay' => $net, 'updated_at' => now()]);
            $total += $net;
        }
        DB::table('payroll_runs')->where('id', $runId)->update(['total_net' => round($total, 2), 'updated_at' => now()]);
    }

    /**
     * Total kewajiban setor satu payroll: BPJS Kesehatan, BPJS Ketenagakerjaan, dan PPh 21.
     *
     * @return array{bpjs_kesehatan: float, bpjs_ketenagakerjaan: float, pph21: float, bpjs_company: float, bpjs_employee: float}
     */
    public static function liabilities(string $runId): array
    {
        $items = DB::table('payroll_items')->where('payroll_run_id', $runId)->get();
        $kes = (float) $items->sum('bpjs_kes_employee') + (float) $items->sum('bpjs_kes_company');
        $employeeTk = (float) $items->sum('bpjs_jht_employee') + (float) $items->sum('bpjs_jp_employee');
        $companyTk = (float) $items->sum('bpjs_jht_company') + (float) $items->sum('bpjs_jp_company') + (float) $items->sum('bpjs_jkk_company') + (float) $items->sum('bpjs_jkm_company');

        return ['bpjs_kesehatan' => round($kes, 2), 'bpjs_ketenagakerjaan' => round($employeeTk + $companyTk, 2), 'pph21' => round((float) $items->sum('pph21'), 2),
            'bpjs_company' => round((float) $items->sum('bpjs_kes_company') + $companyTk, 2), 'bpjs_employee' => round((float) $items->sum('bpjs_kes_employee') + $employeeTk, 2)];
    }
}
