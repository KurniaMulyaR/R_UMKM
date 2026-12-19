<?php

namespace App\Support;

use App\Http\Controllers\PosController;
use App\Models\AccountingPeriod;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Inti integrasi marketplace: kanal, stok tersedia per kanal, harga kanal, impor pesanan idempoten, dan pencairan dana.
 * Piutang kanal dicatat sebagai piutang pelanggan (akun 1200) atas nama pelanggan khusus kanal; biaya platform ke akun 6190.
 */
class Marketplace
{
    public const FEE_ACCOUNT = '6190';

    public const CHANNEL_KEYS = ['shopee' => 'Shopee', 'tokopedia' => 'Tokopedia', 'tiktok_shop' => 'TikTok Shop', 'lainnya' => 'Marketplace lain'];

    public static function customerFor(object $channel): string
    {
        if ($channel->customer_id) {
            return $channel->customer_id;
        }
        $id = (string) Str::uuid();
        DB::table('customers')->insert(['id' => $id, 'tenant_id' => $channel->tenant_id, 'name' => '[Marketplace] '.$channel->name, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('sales_channels')->where('id', $channel->id)->update(['customer_id' => $id, 'updated_at' => now()]);

        return $id;
    }

    /** Stok yang ditampilkan di marketplace: stok pusat dikurangi buffer, tidak pernah negatif. */
    public static function availableQuantity(object $channel, object $listing): float
    {
        $onHand = (float) DB::table('stock_balances')->where('tenant_id', $channel->tenant_id)->where('outlet_id', $channel->outlet_id)
            ->where('product_variant_id', $listing->product_variant_id)->value('quantity_on_hand');
        $buffer = $listing->buffer_override !== null ? (float) $listing->buffer_override : (float) $channel->stock_buffer;

        return max(0.0, floor(round($onHand - $buffer, 4)));
    }

    public static function channelPrice(object $channel, object $listing, ?float $retail): ?float
    {
        if ($listing->channel_price !== null) {
            return (float) $listing->channel_price;
        }

        return $retail === null ? null : round($retail * (1 + (float) $channel->price_markup_percent / 100), 0);
    }

    public static function expectedFee(object $channel, float $gross): float
    {
        return round($gross * ((float) $channel->commission_percent + (float) $channel->service_fee_percent) / 100, 2);
    }

    public static function log(object $channel, string $kind, string $status, string $message, array $context = []): void
    {
        DB::table('channel_sync_logs')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $channel->tenant_id, 'channel_id' => $channel->id, 'kind' => $kind, 'status' => $status,
            'message' => $message, 'context' => $context ? json_encode($context) : null, 'created_at' => now(),
        ]);
    }

    /**
     * Mengimpor pesanan dari baris CSV. Satu order_id hanya menjadi satu penjualan walau diimpor berulang.
     *
     * @param  list<array<string, string>>  $rows  baris dengan kunci order_id, sku, qty, price, buyer, address, tracking, shipping_fee, platform_fee
     * @return array{imported: int, duplicates: int, failed: list<string>}
     */
    public static function importOrders(object $tenant, object $channel, array $rows): array
    {
        $outlet = DB::table('outlets')->where('tenant_id', $tenant->id)->where('id', $channel->outlet_id)->first();
        $result = ['imported' => 0, 'duplicates' => 0, 'failed' => []];
        $orders = [];
        foreach ($rows as $row) {
            $orderId = trim($row['order_id'] ?? '');
            if ($orderId !== '') {
                $orders[$orderId][] = $row;
            }
        }
        $customerId = self::customerFor($channel);
        foreach ($orders as $orderId => $lines) {
            if (DB::table('channel_orders')->where('channel_id', $channel->id)->where('external_order_id', $orderId)->exists()) {
                $result['duplicates']++;

                continue;
            }
            try {
                $items = [];
                $gross = 0.0;
                foreach ($lines as $line) {
                    $sku = trim($line['sku'] ?? '');
                    $variantId = DB::table('channel_listings')->where('channel_id', $channel->id)->where('external_sku', $sku)->value('product_variant_id')
                        ?? DB::table('product_variants')->where('tenant_id', $tenant->id)->where('sku', $sku)->where('is_active', true)->value('id');
                    if (! $variantId) {
                        throw new \RuntimeException('SKU "'.$sku.'" belum dipetakan ke produk.');
                    }
                    $quantity = (float) CsvTable::number($line['qty'] ?? '0');
                    $price = (float) CsvTable::number($line['price'] ?? '0');
                    if ($quantity <= 0 || $price < 0) {
                        throw new \RuntimeException('Jumlah atau harga tidak valid untuk SKU "'.$sku.'".');
                    }
                    if (isset($items[$variantId])) {
                        if (abs($items[$variantId]['unit_price'] - $price) > 0.004) {
                            throw new \RuntimeException('SKU "'.$sku.'" muncul dengan harga berbeda dalam satu pesanan.');
                        }
                        $items[$variantId]['quantity'] += $quantity;
                    } else {
                        $items[$variantId] = ['variant_id' => $variantId, 'unit_id' => null, 'quantity' => $quantity, 'unit_price' => $price, 'serials' => []];
                    }
                    $gross += $quantity * $price;
                }
                $first = $lines[0];
                $checkout = [
                    'client_transaction_id' => ApiTokens::transactionId($tenant->id, 'channel:'.$channel->id.':'.$orderId),
                    'customer_id' => $customerId, 'items' => array_values($items), 'payments_follow_total' => true,
                    'payments' => [['method' => 'credit', 'amount' => 1]], 'channel_oversell' => true, 'sale_channel' => $channel->key,
                    'notes' => $channel->name.' #'.$orderId,
                ];
                $saleId = app(PosController::class)->processCheckout($tenant, $outlet, $checkout, 0.0, null, true);
                $fee = CsvTable::number($first['platform_fee'] ?? '') ?? self::expectedFee($channel, $gross);
                DB::table('channel_orders')->insert([
                    'id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'channel_id' => $channel->id, 'sale_id' => $saleId, 'external_order_id' => $orderId,
                    'buyer_name' => $first['buyer'] ?? null, 'shipping_address' => $first['address'] ?? null, 'tracking_number' => $first['tracking'] ?? null,
                    'gross_amount' => round($gross, 2), 'platform_fee' => $fee, 'shipping_fee' => (float) CsvTable::number($first['shipping_fee'] ?? '0'),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                $result['imported']++;
            } catch (ValidationException $exception) {
                $result['failed'][] = '#'.$orderId.': '.collect($exception->errors())->flatten()->first();
            } catch (\RuntimeException $exception) {
                $result['failed'][] = '#'.$orderId.': '.$exception->getMessage();
            }
        }
        self::log($channel, 'order_import', $result['failed'] ? 'warning' : 'ok', "Impor pesanan: {$result['imported']} baru, {$result['duplicates']} duplikat, ".count($result['failed']).' gagal.', $result['failed'] ? ['failed' => $result['failed']] : []);

        return $result;
    }

    /**
     * Mencatat pencairan dana: piutang kanal lunas sebesar tagihan, bank bertambah sebesar dana diterima, selisihnya biaya platform (akun 6190).
     */
    public static function settle(object $tenant, object $channel, string $channelOrderId, float $received): void
    {
        DB::transaction(function () use ($tenant, $channel, $channelOrderId, $received) {
            $order = DB::table('channel_orders')->where('tenant_id', $tenant->id)->where('channel_id', $channel->id)->where('id', $channelOrderId)->lockForUpdate()->first();
            abort_unless($order && $order->sale_id, 404);
            if ($order->settled_at) {
                throw ValidationException::withMessages(['received' => 'Pesanan ini sudah dicairkan.']);
            }
            $sale = DB::table('sales')->where('tenant_id', $tenant->id)->where('id', $order->sale_id)->lockForUpdate()->first();
            if (! in_array($sale->status, ['completed', 'partially_returned'], true)) {
                throw ValidationException::withMessages(['received' => 'Pesanan dibatalkan; tidak bisa dicairkan.']);
            }
            $balance = PortalLinks::balanceDue($sale);
            $received = round($received, 2);
            if ($balance < 0.01 || $received < 0 || $received > $balance) {
                throw ValidationException::withMessages(['received' => 'Dana diterima harus antara 0 dan tagihan Rp '.number_format($balance, 0, ',', '.').'.']);
            }
            $fee = round($balance - $received, 2);
            $now = now($tenant->timezone);
            AccountingPeriod::assertOpen($tenant->id, $now);
            $bank = DB::table('cash_accounts')->where('tenant_id', $tenant->id)->where('outlet_id', $sale->outlet_id)->where('type', 'bank')->where('is_active', true)->first();
            $receivable = DB::table('chart_of_accounts')->where('tenant_id', $tenant->id)->where('code', '1200')->first();
            if (! $bank || ! $receivable) {
                throw ValidationException::withMessages(['received' => 'Akun bank outlet belum disiapkan.']);
            }
            $feeAccount = self::feeAccount($tenant->id, $now);

            $sequence = DB::table('payment_allocations')->where('tenant_id', $tenant->id)->where('sale_id', $sale->id)->count() + 1;
            $paymentNumber = 'PAY-'.$sale->sale_number.'-R'.str_pad((string) $sequence, 2, '0', STR_PAD_LEFT);
            $paymentId = (string) Str::uuid();
            DB::table('payments')->insert([
                'id' => $paymentId, 'tenant_id' => $tenant->id, 'outlet_id' => $sale->outlet_id, 'customer_id' => $sale->customer_id, 'cash_account_id' => $bank->id,
                'confirmed_by_user_id' => auth()->id(), 'payment_number' => $paymentNumber, 'method' => 'bank_transfer', 'status' => 'confirmed', 'amount' => $balance,
                'received_at' => $now, 'confirmed_at' => $now, 'provider' => $channel->key, 'provider_reference' => $order->external_order_id,
                'idempotency_key' => 'channel-settle:'.$order->id, 'created_at' => $now, 'updated_at' => $now,
            ]);
            DB::table('payment_allocations')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'payment_id' => $paymentId, 'sale_id' => $sale->id, 'amount' => $balance, 'created_at' => $now, 'updated_at' => $now]);
            DB::table('sales')->where('id', $sale->id)->update(['paid_total' => round((float) $sale->paid_total + $balance, 2), 'updated_at' => $now]);

            $entryId = (string) Str::uuid();
            DB::table('journal_entries')->insert([
                'id' => $entryId, 'tenant_id' => $tenant->id, 'outlet_id' => $sale->outlet_id, 'entry_number' => 'RCV-'.$paymentNumber, 'entry_date' => $now->toDateString(),
                'status' => 'posted', 'description' => 'Pencairan '.$channel->name.' #'.$order->external_order_id, 'source_type' => 'payment', 'source_id' => $paymentId,
                'idempotency_key' => 'payment:'.$paymentId.':journal', 'posted_at' => $now, 'posted_by_user_id' => auth()->id(), 'created_by_user_id' => auth()->id(), 'created_at' => $now, 'updated_at' => $now,
            ]);
            $lines = [[$bank->chart_account_id, $received, 0, 'Dana cair '.$channel->name], [$receivable->id, 0, $balance, 'Pelunasan '.$sale->sale_number]];
            if ($fee > 0) {
                $lines[] = [$feeAccount->id, $fee, 0, 'Biaya platform '.$channel->name];
            }
            foreach ($lines as [$accountId, $debit, $credit, $description]) {
                if ($debit == 0 && $credit == 0) {
                    continue;
                }
                DB::table('journal_lines')->insert([
                    'id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'journal_entry_id' => $entryId, 'account_id' => $accountId,
                    'description' => $description, 'debit' => $debit, 'credit' => $credit, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
            DB::table('channel_orders')->where('id', $order->id)->update(['settled_at' => $now, 'settled_amount' => $received, 'platform_fee' => $fee, 'updated_at' => $now]);
            DB::table('audit_logs')->insert([
                'id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'outlet_id' => $sale->outlet_id, 'actor_user_id' => auth()->id(), 'action' => 'channel_order.settled',
                'subject_type' => 'sale', 'subject_id' => $sale->id, 'after' => json_encode(['channel' => $channel->key, 'order' => $order->external_order_id, 'received' => $received, 'fee' => $fee]), 'occurred_at' => $now,
            ]);
        }, attempts: 3);
    }

    private static function feeAccount(string $tenantId, $now): object
    {
        $account = DB::table('chart_of_accounts')->where('tenant_id', $tenantId)->where('code', self::FEE_ACCOUNT)->first();
        if ($account) {
            return $account;
        }
        DB::table('chart_of_accounts')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'code' => self::FEE_ACCOUNT, 'name' => 'Biaya Platform Marketplace', 'account_type' => 'expense',
            'normal_balance' => 'debit', 'is_system' => true, 'allow_manual_posting' => false, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);

        return DB::table('chart_of_accounts')->where('tenant_id', $tenantId)->where('code', self::FEE_ACCOUNT)->first();
    }
}
