<?php

namespace App\Support;

use App\Services\XenditClient;
use Illuminate\Support\Facades\Crypt;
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

    public const QRIS_MIN = 1;

    public const QRIS_MAX = 10000000;

    public const QRIS_EXPIRY_MINUTES = 30;

    /**
     * @param  list<array{id: string, qty: int}>  $lines
     * @return array{number: string, total: int, token: string}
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
            $token = Str::lower(Str::random(40));
            DB::table('web_orders')->insert(['id' => $orderId, 'tenant_id' => $tenant->id, 'number' => $number, 'public_token' => $token, 'customer_name' => $name, 'customer_phone' => $phone, 'note' => $note,
                'total' => $total, 'status' => 'new', 'submitter_hash' => $submitterHash, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('web_order_items')->insert(array_map(fn ($i) => $i + ['web_order_id' => $orderId], $items));

            return ['number' => $number, 'total' => $total, 'token' => $token];
        });
    }

    public static function qrisSetting(string $tenantId): ?object
    {
        $setting = DB::table('payment_gateway_settings')->where('tenant_id', $tenantId)->where('provider', 'xendit')->where('is_active', true)->first();

        return $setting && $setting->secret_key ? $setting : null;
    }

    /** QRIS bisa dibuat bila toko mengaktifkan Xendit, pesanan belum lunas atau batal, dan nominal dalam batas. */
    public static function canPayQris(object $order): bool
    {
        return $order->paid_at === null && $order->status !== 'cancelled' && $order->total >= self::QRIS_MIN && $order->total <= self::QRIS_MAX && self::qrisSetting($order->tenant_id) !== null;
    }

    /** @return array{id: string, qr_string: string, expires_at: string} */
    public static function createQris(object $order): array
    {
        $setting = self::qrisSetting($order->tenant_id);
        $outletId = DB::table('outlets')->where('tenant_id', $order->tenant_id)->orderByDesc('is_default')->orderBy('created_at')->value('id');
        $referenceId = 'rk-'.Str::uuid();
        $expiresAt = now()->addMinutes(self::QRIS_EXPIRY_MINUTES);
        $qr = (new XenditClient(Crypt::decryptString($setting->secret_key)))->createDynamicQr($referenceId, (float) $order->total, $expiresAt->clone()->utc()->format('Y-m-d\TH:i:s\Z'));
        $id = (string) Str::uuid();
        DB::table('payment_gateway_charges')->insert(['id' => $id, 'tenant_id' => $order->tenant_id, 'outlet_id' => $outletId, 'cashier_user_id' => null, 'provider' => 'xendit', 'reference_id' => $referenceId,
            'provider_qr_id' => $qr['qr_id'], 'amount' => $order->total, 'status' => 'pending', 'qr_string' => $qr['qr_string'], 'expires_at' => $expiresAt, 'web_order_id' => $order->id,
            'payload' => json_encode(['web_order' => $order->number]), 'created_at' => now(), 'updated_at' => now()]);

        return ['id' => $id, 'qr_string' => $qr['qr_string'], 'expires_at' => $expiresAt->toIso8601String()];
    }

    /** Dipanggil webhook setelah pembayaran QRIS pesanan web diterima. */
    public static function markPaid(object $charge): void
    {
        DB::table('web_orders')->where('tenant_id', $charge->tenant_id)->where('id', $charge->web_order_id)->whereNull('paid_at')
            ->update(['paid_at' => now(), 'paid_amount' => (int) round((float) $charge->amount), 'updated_at' => now()]);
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

    public const REFUND_WINDOW_DAYS = 7;

    /** Pesanan yang bisa dikembalikan dananya dari R Kasir: sudah lunas QRIS, belum jadi penjualan, belum pernah direfund, dalam batas waktu. */
    public static function refundableCharge(object $order): ?object
    {
        if ($order->paid_at === null || $order->sale_id !== null || $order->status === 'cancelled' || $order->status === 'done') {
            return null;
        }
        $charge = DB::table('payment_gateway_charges')->where('tenant_id', $order->tenant_id)->where('web_order_id', $order->id)->where('status', 'paid')->whereNull('refund_status')->whereNotNull('provider_payment_id')->first();

        return $charge && \Illuminate\Support\Carbon::parse($charge->paid_at)->greaterThan(now()->subDays(self::REFUND_WINDOW_DAYS)) ? $charge : null;
    }

    /** @return array{ok: bool, message: string} */
    public static function refund(object $order, string $userId, bool $manual): array
    {
        $charge = self::refundableCharge($order);
        if (! $charge) {
            return ['ok' => false, 'message' => 'Pesanan ini tidak bisa direfund dari sini (belum lunas QRIS, sudah jadi penjualan, sudah direfund, atau lewat '.self::REFUND_WINDOW_DAYS.' hari).'];
        }
        $refundStatus = 'manual';
        $refundId = null;
        if (! $manual) {
            $setting = self::qrisSetting($order->tenant_id);
            if (! $setting) {
                return ['ok' => false, 'message' => 'QRIS toko belum aktif, jadi refund otomatis tidak tersedia. Pakai "sudah dikembalikan manual".'];
            }
            try {
                $result = (new XenditClient(Crypt::decryptString($setting->secret_key)))->refundQrPayment($charge->provider_payment_id, (float) $charge->amount);
            } catch (\Throwable $exception) {
                DB::table('payment_gateway_charges')->where('id', $charge->id)->update(['refund_error' => Str::limit($exception->getMessage(), 190, ''), 'updated_at' => now()]);

                return ['ok' => false, 'message' => $exception->getMessage().'. Bila issuer pembayar tidak mendukung refund, kembalikan lewat dashboard Xendit lalu pilih "sudah dikembalikan manual".'];
            }
            $refundStatus = $result['status'] === 'SUCCEEDED' ? 'succeeded' : 'pending';
            $refundId = $result['id'];
        }
        DB::transaction(function () use ($order, $charge, $userId, $refundStatus, $refundId, $manual): void {
            DB::table('payment_gateway_charges')->where('id', $charge->id)->update(['refund_status' => $refundStatus, 'provider_refund_id' => $refundId, 'refund_reason' => 'Pesanan web dibatalkan', 'refund_error' => null,
                'refunded_at' => $refundStatus === 'pending' ? null : now(), 'refunded_by_user_id' => $userId, 'updated_at' => now()]);
            DB::table('web_orders')->where('id', $order->id)->update(['status' => 'cancelled', 'completed_at' => now(), 'updated_at' => now(), 'owner_note' => \Illuminate\Support\Str::limit(trim(($order->owner_note ? $order->owner_note.' | ' : '').'Refund QRIS '.($manual ? 'manual' : 'diminta').' '.now()->format('d/m H:i')), 300, '')]);
            DB::table('audit_logs')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $order->tenant_id, 'actor_user_id' => $userId, 'action' => 'web_order.refunded', 'subject_type' => 'web_order', 'subject_id' => $order->id,
                'before' => json_encode(['status' => $order->status]), 'after' => json_encode(['refund_status' => $refundStatus, 'amount' => (float) $charge->amount]), 'ip_address' => request()->ip(), 'occurred_at' => now()]);
        });

        return ['ok' => true, 'message' => $manual ? 'Pesanan dibatalkan dan ditandai sudah dikembalikan manual.' : 'Permintaan refund dikirim ke Xendit ('.$refundStatus.'). Pesanan dibatalkan; status akhir menyusul lewat callback.'];
    }
}
