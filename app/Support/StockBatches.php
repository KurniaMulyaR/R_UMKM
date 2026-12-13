<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Batch dan tanggal kedaluwarsa (FEFO). Batch hanya menentukan barang mana yang keluar; nilai persediaan dan HPP
 * tetap rata-rata bergerak per varian di stock_balances. Jumlah semua batch sebuah varian di satu outlet harus
 * sama dengan stock_balances.quantity_on_hand. Hanya produk dengan products.track_batch = true yang dilacak.
 */
class StockBatches
{
    public const UNBATCHED = 'TANPA-BATCH';

    public const OPENING = 'AWAL';

    public static function categoryRequiresExpiry(?string $categoryName): bool
    {
        $category = mb_strtolower(trim((string) $categoryName));

        foreach (['makanan', 'minuman', 'food', 'beverage', 'drink'] as $keyword) {
            if (str_contains($category, $keyword)) {
                return true;
            }
        }

        return false;
    }

    public static function tracked(string $tenantId, string $variantId): bool
    {
        return DB::table('product_variants')->join('products', 'products.id', '=', 'product_variants.product_id')
            ->where('product_variants.id', $variantId)->where('products.tenant_id', $tenantId)->where('products.track_batch', true)->exists();
    }

    public static function allowExpiredSale(object $tenant): bool
    {
        $settings = json_decode((string) ($tenant->settings ?? '{}'), true) ?: [];

        return (bool) ($settings['batches']['allow_expired_sale'] ?? false);
    }

    /**
     * Mulai (atau lanjut) melacak batch tanpa menghapus riwayat. Jumlah batch disamakan dengan stok:
     * kelebihan stok dicatat sebagai batch "AWAL" tanpa tanggal kedaluwarsa, kelebihan batch dikurangi menurut FEFO.
     */
    public static function enable(string $tenantId, string $productId, $now): void
    {
        DB::table('products')->where('tenant_id', $tenantId)->where('id', $productId)->update(['track_batch' => true, 'updated_at' => $now]);
        $variantIds = DB::table('product_variants')->where('tenant_id', $tenantId)->where('product_id', $productId)->pluck('id');
        $balances = DB::table('stock_balances')->where('tenant_id', $tenantId)->whereIn('product_variant_id', $variantIds)->get();
        $outletsByVariant = DB::table('stock_batches')->where('tenant_id', $tenantId)->whereIn('product_variant_id', $variantIds)->select('product_variant_id', 'outlet_id')->distinct()->get();

        $pairs = [];
        foreach ($balances as $balance) {
            $pairs[$balance->outlet_id.'|'.$balance->product_variant_id] = [$balance->outlet_id, $balance->product_variant_id, (float) $balance->quantity_on_hand, (float) $balance->average_cost];
        }
        foreach ($outletsByVariant as $row) {
            $pairs[$row->outlet_id.'|'.$row->product_variant_id] ??= [$row->outlet_id, $row->product_variant_id, 0.0, 0.0];
        }

        foreach ($pairs as [$outletId, $variantId, $onHand, $averageCost]) {
            $batchTotal = (float) DB::table('stock_batches')->where('tenant_id', $tenantId)->where('outlet_id', $outletId)->where('product_variant_id', $variantId)->sum('quantity');
            $difference = round($onHand - $batchTotal, 4);
            if ($difference > 0.00001) {
                $opening = DB::table('stock_batches')->where('tenant_id', $tenantId)->where('outlet_id', $outletId)->where('product_variant_id', $variantId)->where('batch_number', self::OPENING)->first();
                if ($opening) {
                    DB::table('stock_batches')->where('id', $opening->id)->update(['quantity' => round((float) $opening->quantity + $difference, 4), 'updated_at' => $now]);
                } else {
                    DB::table('stock_batches')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'outlet_id' => $outletId, 'product_variant_id' => $variantId, 'batch_number' => self::OPENING,
                        'expires_on' => null, 'quantity' => $difference, 'received_quantity' => $difference, 'unit_cost' => $averageCost, 'source_type' => 'opening', 'source_id' => null, 'created_at' => $now, 'updated_at' => $now]);
                }
            } elseif ($difference < -0.00001) {
                $excess = round(-$difference, 4);
                $rows = DB::table('stock_batches')->where('tenant_id', $tenantId)->where('outlet_id', $outletId)->where('product_variant_id', $variantId)->where('quantity', '>', 0)
                    ->orderByRaw('expires_on is null')->orderBy('expires_on')->orderBy('created_at')->get();
                foreach ($rows as $batch) {
                    if ($excess <= 0.00001) {
                        break;
                    }
                    $take = round(min($excess, (float) $batch->quantity), 4);
                    DB::table('stock_batches')->where('id', $batch->id)->update(['quantity' => round((float) $batch->quantity - $take, 4), 'updated_at' => $now]);
                    $excess = round($excess - $take, 4);
                }
            }
        }
    }

    public static function disable(string $tenantId, string $productId, $now): void
    {
        DB::table('products')->where('tenant_id', $tenantId)->where('id', $productId)->update(['track_batch' => false, 'updated_at' => $now]);
    }

    /**
     * Cari movement stok yang baru saja dicatat. Dipakai supaya titik pencatatan stok lama tidak perlu diubah.
     */
    public static function movementId(string $tenantId, string $outletId, string $variantId, string $movementType, string $sourceId): ?string
    {
        return DB::table('stock_movements')->where('tenant_id', $tenantId)->where('outlet_id', $outletId)->where('product_variant_id', $variantId)
            ->where('movement_type', $movementType)->where('source_id', $sourceId)->orderByDesc('created_at')->orderByDesc('id')->value('id');
    }

    /**
     * Batch masuk (penerimaan barang, selisih opname lebih, dan sebagainya).
     */
    public static function receive(string $tenantId, string $outletId, string $variantId, float $quantity, float $unitCost, ?string $batchNumber, ?string $expiresOn, string $sourceType, ?string $sourceId, string $movementId, $now, ?string $originMovementId = null): string
    {
        $number = trim((string) $batchNumber) !== '' ? mb_substr(trim((string) $batchNumber), 0, 64) : self::UNBATCHED;
        $batch = DB::table('stock_batches')->where('tenant_id', $tenantId)->where('outlet_id', $outletId)->where('product_variant_id', $variantId)->where('batch_number', $number)->lockForUpdate()->first();
        if ($batch) {
            $existingExpiry = $batch->expires_on ? substr((string) $batch->expires_on, 0, 10) : null;
            if ($expiresOn && $existingExpiry && $existingExpiry !== $expiresOn) {
                throw ValidationException::withMessages(['batches' => 'Batch '.$number.' sudah ada dengan tanggal kedaluwarsa '.$existingExpiry.'. Pakai nomor batch lain.']);
            }
            DB::table('stock_batches')->where('id', $batch->id)->update(['quantity' => round((float) $batch->quantity + $quantity, 4), 'received_quantity' => round((float) $batch->received_quantity + $quantity, 4),
                'expires_on' => $existingExpiry ?? $expiresOn, 'updated_at' => $now]);
            $batchId = $batch->id;
        } else {
            $batchId = (string) Str::uuid();
            DB::table('stock_batches')->insert(['id' => $batchId, 'tenant_id' => $tenantId, 'outlet_id' => $outletId, 'product_variant_id' => $variantId, 'batch_number' => $number, 'expires_on' => $expiresOn,
                'quantity' => $quantity, 'received_quantity' => $quantity, 'unit_cost' => $unitCost, 'source_type' => $sourceType, 'source_id' => $sourceId, 'created_at' => $now, 'updated_at' => $now]);
        }
        self::log($tenantId, $batchId, $movementId, $quantity, $now, $originMovementId);

        return $batchId;
    }

    /**
     * Batch keluar menurut FEFO: kedaluwarsa paling dekat lebih dulu, tanpa tanggal paling akhir.
     * Batch yang sudah lewat tanggal dilewati bila $allowExpired false.
     *
     * @return list<array{batch_id: string, quantity: float}>
     */
    public static function consume(string $tenantId, string $outletId, string $variantId, float $quantity, string $movementId, bool $allowExpired, $now, string $label = 'barang'): array
    {
        $today = $now->toDateString();
        $query = DB::table('stock_batches')->where('tenant_id', $tenantId)->where('outlet_id', $outletId)->where('product_variant_id', $variantId)->where('quantity', '>', 0)
            ->orderByRaw('expires_on is null')->orderBy('expires_on')->orderBy('created_at')->orderBy('id')->lockForUpdate();
        if (! $allowExpired) {
            $query->where(fn ($q) => $q->whereNull('expires_on')->orWhere('expires_on', '>=', $today));
        }
        $remaining = round($quantity, 4);
        $allocations = [];
        foreach ($query->get() as $batch) {
            if ($remaining <= 0.00001) {
                break;
            }
            $take = round(min($remaining, (float) $batch->quantity), 4);
            DB::table('stock_batches')->where('id', $batch->id)->update(['quantity' => round((float) $batch->quantity - $take, 4), 'updated_at' => $now]);
            self::log($tenantId, $batch->id, $movementId, -$take, $now);
            $allocations[] = ['batch_id' => $batch->id, 'quantity' => $take];
            $remaining = round($remaining - $take, 4);
        }
        if ($remaining > 0.00001) {
            throw ValidationException::withMessages(['items' => $allowExpired
                ? 'Stok batch '.$label.' tidak cukup. Cek halaman Batch & kedaluwarsa.'
                : 'Stok '.$label.' yang belum kedaluwarsa tidak cukup. Sisanya sudah lewat tanggal kedaluwarsa dan tidak boleh dijual.']);
        }

        return $allocations;
    }

    public static function consumeIfTracked(string $tenantId, string $outletId, string $variantId, float $quantity, string $movementId, bool $allowExpired, $now, string $label = 'barang'): void
    {
        if (self::tracked($tenantId, $variantId)) {
            self::consume($tenantId, $outletId, $variantId, abs($quantity), $movementId, $allowExpired, $now, $label);
        }
    }

    /**
     * Cari movement yang baru dicatat lalu ambil batch-nya (untuk titik pencatatan stok lama).
     */
    public static function consumeForMovement(string $tenantId, string $outletId, string $variantId, string $movementType, string $sourceId, bool $allowExpired, $now, string $label = 'barang'): void
    {
        if (! self::tracked($tenantId, $variantId)) {
            return;
        }
        $movement = DB::table('stock_movements')->where('id', self::movementId($tenantId, $outletId, $variantId, $movementType, $sourceId))->first();
        if ($movement) {
            self::consume($tenantId, $outletId, $variantId, abs((float) $movement->quantity_delta), $movement->id, $allowExpired, $now, $label);
        }
    }

    /**
     * Kembalikan barang ke batch asalnya (void, retur, pembatalan transfer). Bagian yang tidak punya batch asal
     * (misalnya penjualan sebelum batch dilacak) masuk ke batch TANPA-BATCH agar jumlah batch tetap sama dengan stok.
     */
    public static function restore(string $tenantId, string $outletId, string $variantId, ?string $originMovementId, string $newMovementId, ?float $quantity, $now): void
    {
        if (! self::tracked($tenantId, $variantId)) {
            return;
        }
        // Restore in the same FEFO order as consume(). Timestamps are often identical
        // during a checkout, so sorting by random UUIDs can return stock to the wrong batch.
        $consumed = $originMovementId ? DB::table('stock_batch_movements')
            ->join('stock_batches', 'stock_batches.id', '=', 'stock_batch_movements.stock_batch_id')
            ->where('stock_batch_movements.tenant_id', $tenantId)
            ->where('stock_batch_movements.stock_movement_id', $originMovementId)
            ->where('stock_batch_movements.quantity_delta', '<', 0)
            ->orderByRaw('stock_batches.expires_on is null')
            ->orderBy('stock_batches.expires_on')
            ->orderBy('stock_batches.created_at')
            ->orderBy('stock_batches.id')
            ->select('stock_batch_movements.*')
            ->get() : collect();
        $restored = $originMovementId ? DB::table('stock_batch_movements')->where('tenant_id', $tenantId)->where('origin_movement_id', $originMovementId)->selectRaw('stock_batch_id, SUM(quantity_delta) as qty')->groupBy('stock_batch_id')->pluck('qty', 'stock_batch_id') : collect();
        $original = $originMovementId ? DB::table('stock_movements')->where('id', $originMovementId)->first() : null;
        $target = $quantity ?? ($original ? abs((float) $original->quantity_delta) : (float) (DB::table('stock_movements')->where('id', $newMovementId)->value('quantity_delta')));
        $remaining = round($target, 4);
        foreach ($consumed as $row) {
            if ($remaining <= 0.00001) {
                break;
            }
            $open = round(abs((float) $row->quantity_delta) - (float) ($restored[$row->stock_batch_id] ?? 0), 4);
            if ($open <= 0) {
                continue;
            }
            $give = round(min($open, $remaining), 4);
            $batch = DB::table('stock_batches')->where('id', $row->stock_batch_id)->lockForUpdate()->first();
            DB::table('stock_batches')->where('id', $row->stock_batch_id)->update(['quantity' => round((float) $batch->quantity + $give, 4), 'updated_at' => $now]);
            self::log($tenantId, $row->stock_batch_id, $newMovementId, $give, $now, $originMovementId);
            $restored[$row->stock_batch_id] = (float) ($restored[$row->stock_batch_id] ?? 0) + $give;
            $remaining = round($remaining - $give, 4);
        }
        if ($remaining > 0.00001) {
            self::receive($tenantId, $outletId, $variantId, $remaining, (float) ($original->unit_cost ?? 0), self::UNBATCHED, null, 'restore', null, $newMovementId, $now, $originMovementId);
        }
    }

    public static function restoreForMovement(string $tenantId, string $outletId, string $variantId, string $newMovementType, string $newSourceId, ?string $originMovementType, ?string $originSourceId, ?float $quantity, $now): void
    {
        if (! self::tracked($tenantId, $variantId)) {
            return;
        }
        $newId = self::movementId($tenantId, $outletId, $variantId, $newMovementType, $newSourceId);
        if (! $newId) {
            return;
        }
        $originId = $originMovementType && $originSourceId ? self::movementId($tenantId, $outletId, $variantId, $originMovementType, $originSourceId) : null;
        self::restore($tenantId, $outletId, $variantId, $originId, $newId, $quantity, $now);
    }

    /**
     * Transfer masuk: batch di outlet tujuan meniru batch yang keluar dari pengirim, sebanding dengan jumlah diterima.
     */
    public static function transferIn(string $tenantId, string $toOutletId, string $variantId, string $sendMovementId, string $receiveMovementId, float $received, float $sent, $now): void
    {
        if (! self::tracked($tenantId, $variantId) || $received <= 0) {
            return;
        }
        $remaining = round($received, 4);
        $rows = DB::table('stock_batch_movements')->join('stock_batches', 'stock_batches.id', '=', 'stock_batch_movements.stock_batch_id')->where('stock_batch_movements.tenant_id', $tenantId)
            ->where('stock_batch_movements.stock_movement_id', $sendMovementId)->where('stock_batch_movements.quantity_delta', '<', 0)->orderBy('stock_batch_movements.created_at')->orderBy('stock_batch_movements.id')
            ->get(['stock_batches.batch_number', 'stock_batches.expires_on', 'stock_batches.unit_cost', 'stock_batch_movements.quantity_delta']);
        foreach ($rows as $row) {
            if ($remaining <= 0.00001) {
                break;
            }
            $give = round(min(abs((float) $row->quantity_delta), $remaining), 4);
            self::receive($tenantId, $toOutletId, $variantId, $give, (float) $row->unit_cost, $row->batch_number, $row->expires_on ? substr((string) $row->expires_on, 0, 10) : null, 'transfer', null, $receiveMovementId, $now);
            $remaining = round($remaining - $give, 4);
        }
        if ($remaining > 0.00001) {
            self::receive($tenantId, $toOutletId, $variantId, $remaining, 0, self::UNBATCHED, null, 'transfer', null, $receiveMovementId, $now);
        }
    }

    private static function log(string $tenantId, string $batchId, string $movementId, float $delta, $now, ?string $originMovementId = null): void
    {
        DB::table('stock_batch_movements')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'stock_batch_id' => $batchId, 'stock_movement_id' => $movementId,
            'origin_movement_id' => $originMovementId, 'quantity_delta' => $delta, 'created_at' => $now, 'updated_at' => $now]);
    }
}
