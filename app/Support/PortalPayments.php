<?php

namespace App\Support;

use App\Models\AccountingPeriod;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Menerapkan pembayaran QRIS dari portal pelanggan ke piutang (kasbon) penjualan, tepat satu kali.
 */
class PortalPayments
{
    /**
     * Dipanggil di dalam transaksi webhook setelah charge ditandai lunas. Mengembalikan true bila pembayaran tercatat;
     * false bila perlu ditinjau manual (nominal melebihi sisa piutang atau periode terkunci).
     */
    public static function apply(object $tenant, object $charge): bool
    {
        try {
            return DB::transaction(function () use ($tenant, $charge) {
                $fresh = DB::table('payment_gateway_charges')->where('id', $charge->id)->lockForUpdate()->first();
                if (! $fresh || $fresh->applied_payment_id) {
                    return true;
                }
                $sale = DB::table('sales')->where('tenant_id', $tenant->id)->where('id', $fresh->sale_id)->lockForUpdate()->first();
                $amount = round((float) $fresh->amount, 2);
                if (! $sale || $amount > PortalLinks::balanceDue($sale) + 0.004) {
                    return self::needsReview($tenant, $fresh, 'Nominal melebihi sisa piutang.');
                }
                $now = now($tenant->timezone);
                AccountingPeriod::assertOpen($tenant->id, $now);
                $cashAccount = DB::table('cash_accounts')->where('tenant_id', $tenant->id)->where('outlet_id', $sale->outlet_id)->where('type', 'qris_clearing')->where('is_active', true)->first();
                $receivable = DB::table('chart_of_accounts')->where('tenant_id', $tenant->id)->where('code', '1200')->first();
                if (! $cashAccount || ! $receivable) {
                    return self::needsReview($tenant, $fresh, 'Akun QRIS atau piutang belum disiapkan.');
                }

                $sequence = DB::table('payment_allocations')->where('tenant_id', $tenant->id)->where('sale_id', $sale->id)->count() + 1;
                $paymentNumber = 'PAY-'.$sale->sale_number.'-R'.str_pad((string) $sequence, 2, '0', STR_PAD_LEFT);
                $paymentId = (string) Str::uuid();
                DB::table('payments')->insert([
                    'id' => $paymentId, 'tenant_id' => $tenant->id, 'outlet_id' => $sale->outlet_id, 'cash_shift_id' => null,
                    'customer_id' => $sale->customer_id, 'cash_account_id' => $cashAccount->id, 'confirmed_by_user_id' => null,
                    'payment_number' => $paymentNumber, 'method' => 'qris_external', 'status' => 'confirmed', 'amount' => $amount,
                    'received_at' => $now, 'confirmed_at' => $now, 'provider' => 'xendit', 'provider_reference' => $fresh->reference_id,
                    'idempotency_key' => 'portal:'.$fresh->id, 'created_at' => $now, 'updated_at' => $now,
                ]);
                DB::table('payment_allocations')->insert([
                    'id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'payment_id' => $paymentId,
                    'sale_id' => $sale->id, 'amount' => $amount, 'created_at' => $now, 'updated_at' => $now,
                ]);
                DB::table('sales')->where('id', $sale->id)->update(['paid_total' => round((float) $sale->paid_total + $amount, 2), 'updated_at' => $now]);

                $entryId = (string) Str::uuid();
                DB::table('journal_entries')->insert([
                    'id' => $entryId, 'tenant_id' => $tenant->id, 'outlet_id' => $sale->outlet_id,
                    'entry_number' => 'RCV-'.$paymentNumber, 'entry_date' => $now->toDateString(), 'status' => 'posted',
                    'description' => 'Pembayaran portal '.$sale->sale_number, 'source_type' => 'payment', 'source_id' => $paymentId,
                    'idempotency_key' => 'payment:'.$paymentId.':journal', 'posted_at' => $now, 'created_at' => $now, 'updated_at' => $now,
                ]);
                foreach ([[$cashAccount->chart_account_id, $amount, 0], [$receivable->id, 0, $amount]] as [$accountId, $debit, $credit]) {
                    DB::table('journal_lines')->insert([
                        'id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'journal_entry_id' => $entryId, 'account_id' => $accountId,
                        'description' => 'Pelunasan portal '.$sale->sale_number, 'debit' => $debit, 'credit' => $credit, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                }
                DB::table('payment_gateway_charges')->where('id', $fresh->id)->update(['status' => 'used', 'applied_payment_id' => $paymentId, 'updated_at' => $now]);
                DB::table('audit_logs')->insert([
                    'id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'outlet_id' => $sale->outlet_id, 'actor_user_id' => null,
                    'action' => 'sale.portal_payment_received', 'subject_type' => 'sale', 'subject_id' => $sale->id,
                    'after' => json_encode(['amount' => $amount, 'payment_number' => $paymentNumber, 'reference' => $fresh->reference_id]), 'occurred_at' => $now,
                ]);

                return true;
            });
        } catch (\Throwable $exception) {
            report($exception);

            return self::needsReview($tenant, $charge, 'Pembayaran tidak dapat dicatat otomatis.');
        }
    }

    private static function needsReview(object $tenant, object $charge, string $reason): bool
    {
        DB::table('payment_gateway_charges')->where('id', $charge->id)->update(['status' => 'needs_review', 'updated_at' => now()]);
        DB::table('audit_logs')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'outlet_id' => $charge->outlet_id, 'actor_user_id' => null,
            'action' => 'sale.portal_payment_review', 'subject_type' => 'sale', 'subject_id' => $charge->sale_id,
            'after' => json_encode(['reason' => $reason, 'amount' => (float) $charge->amount, 'reference' => $charge->reference_id]), 'occurred_at' => now(),
        ]);

        return false;
    }
}
