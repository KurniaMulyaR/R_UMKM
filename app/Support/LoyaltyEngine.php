<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Poin, tier, dan voucher. Pengaturan ada di tenants.settings['loyalty'].
 * Poin dicatat di loyalty_ledger (baris earn punya sisa "remaining" yang dipakai FIFO),
 * saldo cepat disimpan di customers.loyalty_points dan selalu diubah dalam transaksi yang sama.
 * Poin dan voucher diperlakukan sebagai diskon (mengurangi penjualan), tidak dijurnal sebagai kewajiban.
 */
class LoyaltyEngine
{
    public const DEFAULT_TIERS = [
        ['name' => 'Reguler', 'min_spend' => 0, 'multiplier' => 1],
        ['name' => 'Silver', 'min_spend' => 2000000, 'multiplier' => 1.25],
        ['name' => 'Gold', 'min_spend' => 10000000, 'multiplier' => 1.5],
    ];

    /**
     * @return array{enabled: bool, earn_per: float, redeem_value: float, min_redeem: int, max_redeem_percent: float, expiry_months: int, tiers: list<array{name: string, min_spend: float, multiplier: float}>}
     */
    public static function settings(object $tenant): array
    {
        $all = json_decode((string) ($tenant->settings ?? ''), true) ?: [];
        $loyalty = is_array($all['loyalty'] ?? null) ? $all['loyalty'] : [];
        $tiers = collect($loyalty['tiers'] ?? self::DEFAULT_TIERS)
            ->filter(fn ($tier) => is_array($tier) && trim((string) ($tier['name'] ?? '')) !== '')
            ->map(fn ($tier) => ['name' => trim((string) $tier['name']), 'min_spend' => max(0.0, (float) ($tier['min_spend'] ?? 0)), 'multiplier' => max(0.0, (float) ($tier['multiplier'] ?? 1))])
            ->sortBy('min_spend')->values()->all();
        if ($tiers === []) {
            $tiers = [['name' => 'Reguler', 'min_spend' => 0.0, 'multiplier' => 1.0]];
        }

        return [
            'enabled' => (bool) ($loyalty['enabled'] ?? false),
            'earn_per' => max(1.0, (float) ($loyalty['earn_per'] ?? 10000)),
            'redeem_value' => max(0.0, (float) ($loyalty['redeem_value'] ?? 100)),
            'min_redeem' => max(1, (int) ($loyalty['min_redeem'] ?? 10)),
            'max_redeem_percent' => min(100.0, max(1.0, (float) ($loyalty['max_redeem_percent'] ?? 50))),
            'expiry_months' => max(0, (int) ($loyalty['expiry_months'] ?? 12)),
            'tiers' => $tiers,
        ];
    }

    /**
     * @param  array{tiers: list<array{name: string, min_spend: float, multiplier: float}>}  $settings
     * @return array{name: string, min_spend: float, multiplier: float}
     */
    public static function tierFor(array $settings, float $lifetimeSpend): array
    {
        $current = $settings['tiers'][0];
        foreach ($settings['tiers'] as $tier) {
            if ($lifetimeSpend >= $tier['min_spend']) {
                $current = $tier;
            }
        }

        return $current;
    }

    public static function availablePoints(string $tenantId, string $customerId, $now): int
    {
        return (int) DB::table('loyalty_ledger')->where('tenant_id', $tenantId)->where('customer_id', $customerId)->where('remaining', '>', 0)
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', $now))->sum('remaining');
    }

    /**
     * Hitung voucher dan penukaran poin untuk nilai belanja setelah promo dan diskon manual.
     *
     * @return array{voucher: ?object, voucher_amount: float, points: int, points_amount: float, balance: int, tier: string, multiplier: float, earn_points: int, errors: array<string, string>}
     */
    public static function quote(object $tenant, ?string $customerId, float $base, int $redeemPoints, ?string $voucherCode, bool $lock = false): array
    {
        $settings = self::settings($tenant);
        $now = now($tenant->timezone);
        $base = max(0.0, round($base, 2));
        $result = ['voucher' => null, 'voucher_amount' => 0.0, 'points' => 0, 'points_amount' => 0.0, 'balance' => 0, 'tier' => $settings['tiers'][0]['name'], 'multiplier' => 1.0, 'earn_points' => 0, 'errors' => []];
        $voucherCode = $voucherCode !== null ? strtoupper(trim($voucherCode)) : null;
        $wantsRedemption = $redeemPoints > 0 || ($voucherCode !== null && $voucherCode !== '');

        if (! $settings['enabled']) {
            if ($wantsRedemption) {
                $result['errors']['redeem_points'] = 'Program loyalitas belum aktif.';
            }

            return $result;
        }

        $customer = null;
        if ($customerId) {
            $query = DB::table('customers')->where('tenant_id', $tenant->id)->where('id', $customerId)->where('is_active', true);
            $customer = ($lock ? $query->lockForUpdate() : $query)->first();
            if ($customer) {
                $tier = self::tierFor($settings, (float) $customer->loyalty_spend);
                $result['tier'] = $tier['name'];
                $result['multiplier'] = $tier['multiplier'];
                $result['balance'] = self::availablePoints($tenant->id, $customer->id, $now);
            }
        }

        if ($voucherCode !== null && $voucherCode !== '') {
            $voucherQuery = DB::table('loyalty_vouchers')->where('tenant_id', $tenant->id)->where('code', $voucherCode);
            $voucher = ($lock ? $voucherQuery->lockForUpdate() : $voucherQuery)->first();
            $today = $now->toDateString();
            if (! $voucher || ! $voucher->is_active) {
                $result['errors']['voucher_code'] = 'Kode voucher tidak ditemukan atau nonaktif.';
            } elseif (($voucher->starts_on && $voucher->starts_on > $today) || ($voucher->ends_on && $voucher->ends_on < $today)) {
                $result['errors']['voucher_code'] = 'Voucher ini di luar masa berlaku.';
            } elseif ($voucher->usage_limit !== null && (int) $voucher->used_count >= (int) $voucher->usage_limit) {
                $result['errors']['voucher_code'] = 'Kuota voucher ini sudah habis.';
            } elseif ($voucher->once_per_customer && ! $customer) {
                $result['errors']['voucher_code'] = 'Pilih pelanggan untuk memakai voucher ini.';
            } elseif ($voucher->once_per_customer && DB::table('loyalty_voucher_redemptions')->where('voucher_id', $voucher->id)->where('customer_id', $customer->id)->whereNull('reversed_at')->exists()) {
                $result['errors']['voucher_code'] = 'Pelanggan ini sudah memakai voucher tersebut.';
            } elseif ($base < (float) $voucher->min_purchase) {
                $result['errors']['voucher_code'] = 'Minimal belanja voucher ini Rp '.number_format((float) $voucher->min_purchase, 0, ',', '.').'.';
            } else {
                $amount = $voucher->discount_kind === 'percent' ? $base * (float) $voucher->discount_value / 100 : (float) $voucher->discount_value;
                if ($voucher->discount_kind === 'percent' && $voucher->max_discount !== null) {
                    $amount = min($amount, (float) $voucher->max_discount);
                }
                $result['voucher'] = $voucher;
                $result['voucher_amount'] = round(min($amount, $base), 2);
            }
        }

        $afterVoucher = round($base - $result['voucher_amount'], 2);
        if ($redeemPoints > 0) {
            $maxAmount = floor($afterVoucher * $settings['max_redeem_percent'] / 100);
            if (! $customer) {
                $result['errors']['redeem_points'] = 'Pilih pelanggan untuk menukar poin.';
            } elseif ($redeemPoints < $settings['min_redeem']) {
                $result['errors']['redeem_points'] = 'Minimal penukaran '.$settings['min_redeem'].' poin.';
            } elseif ($redeemPoints > $result['balance']) {
                $result['errors']['redeem_points'] = 'Poin pelanggan tidak cukup. Saldo '.$result['balance'].' poin.';
            } elseif ($settings['redeem_value'] <= 0) {
                $result['errors']['redeem_points'] = 'Nilai tukar poin belum diatur.';
            } elseif (round($redeemPoints * $settings['redeem_value'], 2) > $maxAmount) {
                $result['errors']['redeem_points'] = 'Penukaran maksimal '.rtrim(rtrim(number_format($settings['max_redeem_percent'], 2, '.', ''), '0'), '.').'% belanja (Rp '.number_format($maxAmount, 0, ',', '.').').';
            } else {
                $result['points'] = $redeemPoints;
                $result['points_amount'] = round($redeemPoints * $settings['redeem_value'], 2);
            }
        }

        if ($customer) {
            $net = max(0.0, round($afterVoucher - $result['points_amount'], 2));
            $result['earn_points'] = (int) floor($net / $settings['earn_per'] * $result['multiplier']);
        }

        return $result;
    }

    public static function earn(object $tenant, string $customerId, string $saleId, float $netBase, float $paidRatio, $now): int
    {
        $settings = self::settings($tenant);
        if (! $settings['enabled'] || $netBase <= 0) {
            return 0;
        }
        $customer = DB::table('customers')->where('tenant_id', $tenant->id)->where('id', $customerId)->lockForUpdate()->first();
        if (! $customer) {
            return 0;
        }
        $tier = self::tierFor($settings, (float) $customer->loyalty_spend);
        $points = (int) floor($netBase * max(0.0, min(1.0, $paidRatio)) / $settings['earn_per'] * $tier['multiplier']);
        DB::table('customers')->where('id', $customerId)->update(['loyalty_spend' => round((float) $customer->loyalty_spend + $netBase, 2), 'updated_at' => $now]);
        if ($points > 0) {
            self::insertEarnRow($tenant, $settings, $customerId, $saleId, 'earn', $points, 'Belanja', $now);
            DB::table('customers')->where('id', $customerId)->increment('loyalty_points', $points);
        }

        return $points;
    }

    public static function redeem(object $tenant, string $customerId, string $saleId, int $points, $now): void
    {
        if ($points <= 0) {
            return;
        }
        DB::table('customers')->where('tenant_id', $tenant->id)->where('id', $customerId)->lockForUpdate()->first();
        $rows = DB::table('loyalty_ledger')->where('tenant_id', $tenant->id)->where('customer_id', $customerId)->where('remaining', '>', 0)
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', $now))
            ->orderByRaw('expires_at is null')->orderBy('expires_at')->orderBy('created_at')->lockForUpdate()->get();
        $left = $points;
        foreach ($rows as $row) {
            if ($left <= 0) {
                break;
            }
            $take = min($left, (int) $row->remaining);
            DB::table('loyalty_ledger')->where('id', $row->id)->update(['remaining' => (int) $row->remaining - $take]);
            $left -= $take;
        }
        if ($left > 0) {
            throw ValidationException::withMessages(['redeem_points' => 'Poin pelanggan tidak cukup.']);
        }
        DB::table('loyalty_ledger')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'customer_id' => $customerId, 'sale_id' => $saleId, 'type' => 'redeem', 'points' => -$points,
            'remaining' => 0, 'note' => 'Tukar poin', 'created_by_user_id' => auth()->id(), 'created_at' => $now]);
        DB::table('customers')->where('id', $customerId)->decrement('loyalty_points', $points);
    }

    public static function recordVoucher(object $tenant, object $voucher, string $saleId, ?string $customerId, float $amount, $now): void
    {
        DB::table('loyalty_voucher_redemptions')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'voucher_id' => $voucher->id, 'sale_id' => $saleId,
            'customer_id' => $customerId, 'amount' => $amount, 'created_at' => $now]);
        DB::table('loyalty_vouchers')->where('id', $voucher->id)->increment('used_count');
    }

    /**
     * Batalkan efek loyalitas penuh dari satu transaksi yang di-void.
     */
    public static function reverseSale(object $tenant, object $sale, $now): void
    {
        $customerId = $sale->customer_id;
        if ($customerId) {
            $earnRows = DB::table('loyalty_ledger')->where('tenant_id', $tenant->id)->where('sale_id', $sale->id)->where('type', 'earn')->lockForUpdate()->get();
            $taken = 0;
            foreach ($earnRows as $row) {
                $take = (int) $row->remaining;
                if ($take > 0) {
                    DB::table('loyalty_ledger')->where('id', $row->id)->update(['remaining' => 0]);
                    $taken += $take;
                }
            }
            if ($taken > 0) {
                DB::table('loyalty_ledger')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'customer_id' => $customerId, 'sale_id' => $sale->id, 'type' => 'reverse_earn',
                    'points' => -$taken, 'remaining' => 0, 'note' => 'Transaksi dibatalkan '.$sale->sale_number, 'created_by_user_id' => auth()->id(), 'created_at' => $now]);
                DB::table('customers')->where('id', $customerId)->decrement('loyalty_points', $taken);
            }
            $redeemed = (int) $sale->loyalty_points_redeemed;
            if ($redeemed > 0) {
                self::insertEarnRow($tenant, self::settings($tenant), $customerId, $sale->id, 'restore', $redeemed, 'Poin dikembalikan '.$sale->sale_number, $now);
                DB::table('customers')->where('id', $customerId)->increment('loyalty_points', $redeemed);
            }
            $spend = max(0.0, round((float) $sale->subtotal - (float) $sale->discount_total, 2));
            $kept = (float) $sale->grand_total > 0 ? max(0.0, 1 - (float) $sale->returned_total / (float) $sale->grand_total) : 1.0;
            DB::table('customers')->where('id', $customerId)->update(['loyalty_spend' => DB::raw('case when loyalty_spend - '.round($spend * $kept, 2).' < 0 then 0 else loyalty_spend - '.round($spend * $kept, 2).' end')]);
        }
        $redemptions = DB::table('loyalty_voucher_redemptions')->where('tenant_id', $tenant->id)->where('sale_id', $sale->id)->whereNull('reversed_at')->get();
        foreach ($redemptions as $redemption) {
            DB::table('loyalty_voucher_redemptions')->where('id', $redemption->id)->update(['reversed_at' => $now]);
            DB::table('loyalty_vouchers')->where('id', $redemption->voucher_id)->where('used_count', '>', 0)->decrement('used_count');
        }
    }

    /**
     * Tarik poin yang didapat secara proporsional ketika sebagian transaksi diretur.
     */
    public static function reverseReturn(object $tenant, object $sale, float $refundTotal, $now): void
    {
        if (! $sale->customer_id || (float) $sale->grand_total <= 0 || $refundTotal <= 0) {
            return;
        }
        $ratio = min(1.0, $refundTotal / (float) $sale->grand_total);
        $spendCut = max(0.0, round(((float) $sale->subtotal - (float) $sale->discount_total) * $ratio, 2));
        DB::table('customers')->where('id', $sale->customer_id)->update(['loyalty_spend' => DB::raw('case when loyalty_spend - '.$spendCut.' < 0 then 0 else loyalty_spend - '.$spendCut.' end')]);
        $earned = (int) $sale->loyalty_points_earned;
        if ($earned <= 0) {
            return;
        }
        $target = (int) ceil($earned * min(1.0, ((float) $sale->returned_total + $refundTotal) / (float) $sale->grand_total));
        $want = max(0, $target - (int) $sale->loyalty_points_reversed);
        $rows = DB::table('loyalty_ledger')->where('tenant_id', $tenant->id)->where('sale_id', $sale->id)->where('type', 'earn')->where('remaining', '>', 0)->lockForUpdate()->get();
        $taken = 0;
        foreach ($rows as $row) {
            $take = min($want - $taken, (int) $row->remaining);
            if ($take > 0) {
                DB::table('loyalty_ledger')->where('id', $row->id)->update(['remaining' => (int) $row->remaining - $take]);
                $taken += $take;
            }
        }
        if ($taken > 0) {
            DB::table('loyalty_ledger')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'customer_id' => $sale->customer_id, 'sale_id' => $sale->id, 'type' => 'reverse_earn',
                'points' => -$taken, 'remaining' => 0, 'note' => 'Retur '.$sale->sale_number, 'created_by_user_id' => auth()->id(), 'created_at' => $now]);
            DB::table('customers')->where('id', $sale->customer_id)->decrement('loyalty_points', $taken);
        }
        DB::table('sales')->where('id', $sale->id)->update(['loyalty_points_reversed' => (int) $sale->loyalty_points_reversed + $taken]);
    }

    public static function adjust(object $tenant, string $customerId, int $points, string $reason, $now): void
    {
        DB::table('customers')->where('tenant_id', $tenant->id)->where('id', $customerId)->lockForUpdate()->first();
        if ($points > 0) {
            self::insertEarnRow($tenant, self::settings($tenant), $customerId, null, 'adjust', $points, $reason, $now);
            DB::table('customers')->where('id', $customerId)->increment('loyalty_points', $points);

            return;
        }
        $left = abs($points);
        $rows = DB::table('loyalty_ledger')->where('tenant_id', $tenant->id)->where('customer_id', $customerId)->where('remaining', '>', 0)
            ->orderByRaw('expires_at is null')->orderBy('expires_at')->orderBy('created_at')->lockForUpdate()->get();
        foreach ($rows as $row) {
            if ($left <= 0) {
                break;
            }
            $take = min($left, (int) $row->remaining);
            DB::table('loyalty_ledger')->where('id', $row->id)->update(['remaining' => (int) $row->remaining - $take]);
            $left -= $take;
        }
        if ($left > 0) {
            throw ValidationException::withMessages(['points' => 'Poin yang dikurangi melebihi saldo pelanggan.']);
        }
        DB::table('loyalty_ledger')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'customer_id' => $customerId, 'type' => 'adjust', 'points' => $points,
            'remaining' => 0, 'note' => $reason, 'created_by_user_id' => auth()->id(), 'created_at' => $now]);
        DB::table('customers')->where('id', $customerId)->decrement('loyalty_points', abs($points));
    }

    /**
     * Hanguskan poin yang lewat masa berlaku. Mengembalikan jumlah poin yang hangus.
     */
    public static function expireDue(?string $tenantId = null): int
    {
        $total = 0;
        $query = DB::table('loyalty_ledger')->where('remaining', '>', 0)->whereNotNull('expires_at')->where('expires_at', '<=', now())->whereIn('type', ['earn', 'restore', 'adjust']);
        if ($tenantId) {
            $query->where('tenant_id', $tenantId);
        }
        foreach ($query->orderBy('created_at')->get() as $row) {
            DB::transaction(function () use ($row, &$total) {
                $fresh = DB::table('loyalty_ledger')->where('id', $row->id)->lockForUpdate()->first();
                if (! $fresh || (int) $fresh->remaining <= 0) {
                    return;
                }
                $points = (int) $fresh->remaining;
                DB::table('loyalty_ledger')->where('id', $row->id)->update(['remaining' => 0]);
                DB::table('loyalty_ledger')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $fresh->tenant_id, 'customer_id' => $fresh->customer_id, 'sale_id' => $fresh->sale_id,
                    'type' => 'expire', 'points' => -$points, 'remaining' => 0, 'note' => 'Poin hangus', 'created_at' => now()]);
                DB::table('customers')->where('id', $fresh->customer_id)->update(['loyalty_points' => DB::raw('case when loyalty_points - '.$points.' < 0 then 0 else loyalty_points - '.$points.' end')]);
                $total += $points;
            });
        }

        return $total;
    }

    /**
     * @param  array{expiry_months: int}  $settings
     */
    private static function insertEarnRow(object $tenant, array $settings, string $customerId, ?string $saleId, string $type, int $points, string $note, $now): void
    {
        $expires = $settings['expiry_months'] > 0 ? Carbon::parse($now)->copy()->addMonthsNoOverflow($settings['expiry_months']) : null;
        DB::table('loyalty_ledger')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'customer_id' => $customerId, 'sale_id' => $saleId, 'type' => $type,
            'points' => $points, 'remaining' => $points, 'expires_at' => $expires, 'note' => $note, 'created_by_user_id' => auth()->id(), 'created_at' => $now]);
    }
}
