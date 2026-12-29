<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Pesanan dari keranjang halaman toko publik. Harga selalu dihitung ulang di server dari katalog. */
class WebOrders
{
    public const STATUSES = ['new' => 'Baru', 'confirmed' => 'Dikonfirmasi', 'ready' => 'Siap diambil/dikirim', 'done' => 'Selesai', 'cancelled' => 'Dibatalkan'];

    public const NEXT = ['new' => ['confirmed', 'cancelled'], 'confirmed' => ['ready', 'cancelled'], 'ready' => ['done', 'cancelled'], 'done' => [], 'cancelled' => []];

    public const MAX_LINES = 30;

    public const MAX_QTY = 99;

    public const MAX_OPEN_PER_PHONE = 5;

    /**
     * @param  list<array{id: string, qty: int}>  $lines
     * @return array{number: string, total: int}
     */
    public static function place(object $tenant, string $name, string $phone, ?string $note, array $lines, string $submitterHash): array
    {
        $catalog = PublicCatalog::products($tenant)->keyBy('id');
        $merged = [];
        foreach ($lines as $line) {
            $product = $catalog->get($line['id']);
            if ($product === null || ! $product->available) {
                throw new \InvalidArgumentException('Ada produk yang sudah tidak tersedia. Muat ulang halaman lalu coba lagi.');
            }
            $merged[$product->id] = min(self::MAX_QTY, ($merged[$product->id] ?? 0) + max(1, (int) $line['qty']));
        }
        if ($merged === []) {
            throw new \InvalidArgumentException('Keranjang kosong.');
        }
        $open = DB::table('web_orders')->where('tenant_id', $tenant->id)->where('customer_phone', $phone)->whereIn('status', ['new', 'confirmed', 'ready'])->count();
        if ($open >= self::MAX_OPEN_PER_PHONE) {
            throw new \InvalidArgumentException('Masih ada beberapa pesanan Anda yang belum selesai. Hubungi toko lewat WhatsApp.');
        }

        return DB::transaction(function () use ($tenant, $name, $phone, $note, $merged, $catalog, $submitterHash): array {
            $total = 0;
            $items = [];
            foreach ($merged as $productId => $qty) {
                $product = $catalog->get($productId);
                $price = (int) round((float) $product->price);
                $items[] = ['id' => (string) Str::uuid(), 'product_id' => $productId, 'name' => Str::limit($product->name, 190, ''), 'unit_price' => $price, 'quantity' => $qty, 'line_total' => $price * $qty];
                $total += $price * $qty;
            }
            $number = self::nextNumber($tenant->id);
            $orderId = (string) Str::uuid();
            DB::table('web_orders')->insert(['id' => $orderId, 'tenant_id' => $tenant->id, 'number' => $number, 'customer_name' => $name, 'customer_phone' => $phone, 'note' => $note,
                'total' => $total, 'status' => 'new', 'submitter_hash' => $submitterHash, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('web_order_items')->insert(array_map(fn ($i) => $i + ['web_order_id' => $orderId], $items));

            return ['number' => $number, 'total' => $total];
        });
    }

    private static function nextNumber(string $tenantId): string
    {
        $prefix = 'WEB-'.now()->format('ymd').'-';
        $last = (string) DB::table('web_orders')->where('tenant_id', $tenantId)->where('number', 'like', $prefix.'%')->lockForUpdate()->orderByDesc('number')->value('number');
        $seq = $last === '' ? 1 : ((int) substr($last, -3)) + 1;

        return $prefix.str_pad((string) $seq, 3, '0', STR_PAD_LEFT);
    }

    public static function normalizePhone(?string $raw): string
    {
        $digits = preg_replace('/\D/', '', (string) $raw) ?? '';
        if (str_starts_with($digits, '0')) {
            $digits = '62'.substr($digits, 1);
        }

        return $digits;
    }
}
