<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Saldo dan alokasi kasbon karyawan. Pelunasan lewat potong gaji dialokasikan ke kasbon tertua lebih dulu.
 */
class AdvanceLedger
{
    public const RECEIVABLE_CODE = '1250';

    public static function outstanding(string $tenantId, string $employeeId): float
    {
        return round((float) DB::table('employee_advances')->where('tenant_id', $tenantId)->where('employee_id', $employeeId)->where('status', 'active')
            ->sum(DB::raw('amount - repaid_total')), 2);
    }

    /**
     * Cicilan bulan ini yang disarankan: jumlah cicilan tiap kasbon aktif, dibatasi sisa saldo dan $limit.
     */
    public static function suggestedDeduction(string $tenantId, string $employeeId, float $limit): float
    {
        $total = 0.0;
        foreach (DB::table('employee_advances')->where('tenant_id', $tenantId)->where('employee_id', $employeeId)->where('status', 'active')->orderBy('advanced_on')->orderBy('created_at')->get() as $advance) {
            $total += min((float) $advance->monthly_installment, (float) $advance->amount - (float) $advance->repaid_total);
        }

        return round(max(0.0, min($total, $limit)), 2);
    }

    /**
     * Mencatat pelunasan dari payroll yang diposting. Mengembalikan jumlah yang benar-benar teralokasi.
     */
    public static function allocateFromPayroll(string $tenantId, string $employeeId, float $amount, string $payrollItemId, string $paidOn, string $journalEntryId): float
    {
        return self::allocate($tenantId, $employeeId, $amount, 'payroll', $paidOn, $journalEntryId, $payrollItemId);
    }

    public static function allocate(string $tenantId, string $employeeId, float $amount, string $source, string $paidOn, ?string $journalEntryId, ?string $payrollItemId = null, ?string $onlyAdvanceId = null): float
    {
        $remaining = round($amount, 2);
        $now = now();
        $query = DB::table('employee_advances')->where('tenant_id', $tenantId)->where('employee_id', $employeeId)->where('status', 'active')->orderBy('advanced_on')->orderBy('created_at')->lockForUpdate();
        if ($onlyAdvanceId !== null) {
            $query->where('id', $onlyAdvanceId);
        }
        foreach ($query->get() as $advance) {
            if ($remaining <= 0) {
                break;
            }
            $part = round(min($remaining, (float) $advance->amount - (float) $advance->repaid_total), 2);
            if ($part <= 0) {
                continue;
            }
            $repaid = round((float) $advance->repaid_total + $part, 2);
            DB::table('employee_advance_repayments')->insert([
                'id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'employee_advance_id' => $advance->id, 'payroll_item_id' => $payrollItemId, 'amount' => $part,
                'paid_on' => $paidOn, 'source' => $source, 'journal_entry_id' => $journalEntryId, 'created_by_user_id' => auth()->id(), 'created_at' => $now, 'updated_at' => $now,
            ]);
            DB::table('employee_advances')->where('id', $advance->id)->update(['repaid_total' => $repaid, 'status' => $repaid >= (float) $advance->amount ? 'settled' : 'active', 'updated_at' => $now]);
            $remaining = round($remaining - $part, 2);
        }

        return round($amount - $remaining, 2);
    }
}
