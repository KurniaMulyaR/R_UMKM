<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class SerialController extends Controller
{
    public const STATUSES = ['in_stock' => 'Di stok', 'sold' => 'Terjual', 'defective' => 'Rusak'];

    public const CLAIM_STATUSES = ['open' => 'Baru', 'in_repair' => 'Diservis', 'replaced' => 'Diganti', 'rejected' => 'Ditolak', 'done' => 'Selesai'];

    /**
     * @param  array<int, mixed>  $rawSerials
     * @return list<string>
     */
    public static function normalizeSerials(array $rawSerials): array
    {
        $clean = [];
        foreach ($rawSerials as $serial) {
            $value = trim((string) $serial);
            if ($value !== '') {
                $clean[mb_strtolower($value)] = $value;
            }
        }

        return array_values($clean);
    }

    /**
     * Validate and lock the serial numbers a cashier typed for one tracked line.
     *
     * @param  array<int, mixed>  $rawSerials
     * @return list<string> serial row ids
     */
    public static function claimable(string $tenantId, string $outletId, string $variantId, array $rawSerials, float $quantity, string $productName): array
    {
        $serials = self::normalizeSerials($rawSerials);
        if (abs($quantity - round($quantity)) > 0.0001 || count($serials) !== (int) round($quantity)) {
            throw ValidationException::withMessages(['items' => $productName.' memerlukan '.rtrim(rtrim(number_format($quantity, 4, ',', '.'), '0'), ',').' nomor seri, terisi '.count($serials).'.']);
        }
        $rows = DB::table('product_serials')->where('tenant_id', $tenantId)->where('outlet_id', $outletId)->where('product_variant_id', $variantId)
            ->where('status', 'in_stock')->whereIn(DB::raw('lower(serial_number)'), array_map('mb_strtolower', $serials))->lockForUpdate()->get(['id', 'serial_number']);
        if ($rows->count() !== count($serials)) {
            $found = $rows->pluck('serial_number')->map(fn ($s) => mb_strtolower($s))->all();
            $missing = array_values(array_filter($serials, fn ($s) => ! in_array(mb_strtolower($s), $found, true)));
            throw ValidationException::withMessages(['items' => 'Nomor seri '.implode(', ', $missing).' untuk '.$productName.' tidak ada di stok outlet ini atau sudah terjual.']);
        }

        return $rows->pluck('id')->all();
    }

    /**
     * @param  list<string>  $serialIds
     */
    public static function markSold(string $tenantId, array $serialIds, string $saleId, string $saleItemId, ?string $customerId, Carbon $soldAt, int $warrantyMonths): void
    {
        DB::table('product_serials')->where('tenant_id', $tenantId)->whereIn('id', $serialIds)->update([
            'status' => 'sold', 'sale_id' => $saleId, 'sale_item_id' => $saleItemId, 'customer_id' => $customerId, 'sold_at' => $soldAt,
            'warranty_until' => $warrantyMonths > 0 ? $soldAt->copy()->addMonthsNoOverflow($warrantyMonths)->toDateString() : null, 'updated_at' => now(),
        ]);
    }

    public static function releaseForSale(string $tenantId, string $saleId): void
    {
        DB::table('product_serials')->where('tenant_id', $tenantId)->where('sale_id', $saleId)->update([
            'status' => 'in_stock', 'sale_id' => null, 'sale_item_id' => null, 'customer_id' => null, 'sold_at' => null, 'warranty_until' => null, 'updated_at' => now(),
        ]);
    }

    public function index(Request $request): View
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $q = trim((string) $request->query('q', ''));
        $status = (string) $request->query('status', '');
        $cards = DB::table('warranty_cards')->join('product_variants', 'product_variants.id', '=', 'warranty_cards.product_variant_id')
            ->join('products', 'products.id', '=', 'product_variants.product_id')
            ->where('warranty_cards.tenant_id', $tenant->id)->where('warranty_cards.outlet_id', $outlet->id)
            ->when($q !== '', fn ($query) => $query->where(fn ($w) => $w->where('warranty_cards.serial_number', 'like', "%{$q}%")
                ->orWhere('warranty_cards.buyer_name', 'like', "%{$q}%")->orWhere('warranty_cards.buyer_phone', 'like', "%{$q}%")
                ->orWhere('products.name', 'like', "%{$q}%")))
            ->when(in_array($status, ['active', 'terminated'], true), fn ($query) => $query->where('warranty_cards.status', $status))
            ->orderByDesc('warranty_cards.created_at')
            ->select('warranty_cards.*', 'products.name as product_name', 'products.sku as product_sku', 'product_variants.name as variant_name', 'product_variants.sku as variant_sku')
            ->paginate(30)->withQueryString();
        $variants = DB::table('product_variants')->join('products', 'products.id', '=', 'product_variants.product_id')
            ->where('products.tenant_id', $tenant->id)->whereNull('products.deleted_at')->orderBy('products.name')
            ->get(['product_variants.id', 'products.name as product_name', 'products.sku as product_sku', 'product_variants.name as variant_name', 'product_variants.sku as variant_sku']);
        $productOptions = $variants->map(fn ($variant) => [
            'id' => $variant->id,
            'label' => $variant->product_name.($variant->variant_name && $variant->variant_name !== 'Default' ? ' — '.$variant->variant_name : '').' · '.($variant->variant_sku ?: $variant->product_sku),
        ])->values();
        $openClaims = DB::table('warranty_claims')->where('tenant_id', $tenant->id)->whereIn('status', ['open', 'in_repair'])->count();

        return view('serials.index', ['cards' => $cards, 'productOptions' => $productOptions, 'q' => $q, 'status' => $status, 'openClaims' => $openClaims]);
    }

    public function storeCard(Request $request): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $data = $this->validateCard($request, $tenant->id);
        $id = (string) Str::uuid();
        $now = now();
        $warrantyUntil = $data['warranty_months'] > 0
            ? Carbon::parse($data['warranty_starts_on'])->addMonthsNoOverflow((int) $data['warranty_months'])->toDateString()
            : null;
        DB::table('warranty_cards')->insert([
            'id' => $id, 'tenant_id' => $tenant->id, 'outlet_id' => $outlet->id, 'product_variant_id' => $data['variant_id'],
            'serial_number' => trim($data['serial_number']), 'buyer_name' => trim($data['buyer_name']), 'buyer_phone' => trim($data['buyer_phone']),
            'buyer_address' => $data['buyer_address'] ?? null, 'warranty_starts_on' => $data['warranty_starts_on'],
            'warranty_months' => $data['warranty_months'], 'warranty_until' => $warrantyUntil, 'status' => 'active',
            'notes' => $data['notes'] ?? null, 'created_by_user_id' => auth()->id(), 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->audit($request, 'warranty_card.created', 'warranty_card', $id, [], $data);

        return back()->with('success', 'Kartu item dan garansi berhasil dibuat. Stok serta transaksi tidak berubah.');
    }

    public function updateCard(Request $request, string $cardId): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $card = DB::table('warranty_cards')->where('tenant_id', $tenant->id)->where('outlet_id', $outlet->id)->where('id', $cardId)->first();
        abort_unless($card, 404);
        $data = $this->validateCard($request, $tenant->id, $cardId);
        $warrantyUntil = $data['warranty_months'] > 0
            ? Carbon::parse($data['warranty_starts_on'])->addMonthsNoOverflow((int) $data['warranty_months'])->toDateString()
            : null;
        DB::table('warranty_cards')->where('id', $cardId)->update([
            'product_variant_id' => $data['variant_id'], 'serial_number' => trim($data['serial_number']),
            'buyer_name' => trim($data['buyer_name']), 'buyer_phone' => trim($data['buyer_phone']),
            'buyer_address' => $data['buyer_address'] ?? null, 'warranty_starts_on' => $data['warranty_starts_on'],
            'warranty_months' => $data['warranty_months'], 'warranty_until' => $warrantyUntil,
            'notes' => $data['notes'] ?? null, 'updated_at' => now(),
        ]);
        $this->audit($request, 'warranty_card.updated', 'warranty_card', $cardId, (array) $card, $data);

        return back()->with('success', 'Data kartu item diperbarui.');
    }

    public function setCardStatus(Request $request, string $cardId): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $card = DB::table('warranty_cards')->where('tenant_id', $tenant->id)->where('outlet_id', $outlet->id)->where('id', $cardId)->first();
        abort_unless($card, 404);
        $data = $request->validate(['status' => ['required', 'in:active,terminated']]);
        DB::table('warranty_cards')->where('id', $cardId)->update(['status' => $data['status'], 'updated_at' => now()]);
        $this->audit($request, 'warranty_card.status_changed', 'warranty_card', $cardId, ['status' => $card->status], $data);

        return back()->with('success', 'Status kartu garansi diperbarui.');
    }

    /**
     * @return array{variant_id: string, serial_number: string, buyer_name: string, buyer_phone: string, buyer_address?: ?string, warranty_starts_on: string, warranty_months: int, notes?: ?string}
     */
    private function validateCard(Request $request, string $tenantId, ?string $ignoreCardId = null): array
    {
        $data = $request->validate([
            'variant_id' => ['required', 'uuid'], 'serial_number' => ['required', 'string', 'max:120'],
            'buyer_name' => ['required', 'string', 'max:160'], 'buyer_phone' => ['required', 'string', 'max:32'],
            'buyer_address' => ['nullable', 'string', 'max:1000'], 'warranty_starts_on' => ['required', 'date'],
            'warranty_months' => ['required', 'integer', 'min:0', 'max:120'], 'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        $variantExists = DB::table('product_variants')->join('products', 'products.id', '=', 'product_variants.product_id')
            ->where('products.tenant_id', $tenantId)->where('product_variants.id', $data['variant_id'])
            ->whereNull('products.deleted_at')->exists();
        if (! $variantExists) {
            throw ValidationException::withMessages(['variant_id' => 'Produk tidak ditemukan atau sudah tidak aktif.']);
        }
        $duplicate = DB::table('warranty_cards')->where('tenant_id', $tenantId)->where('product_variant_id', $data['variant_id'])
            ->whereRaw('lower(serial_number) = ?', [mb_strtolower(trim($data['serial_number']))])
            ->when($ignoreCardId, fn ($query) => $query->where('id', '!=', $ignoreCardId))->exists();
        if ($duplicate) {
            throw ValidationException::withMessages(['serial_number' => 'Nomor seri untuk produk ini sudah tercatat di kartu lain.']);
        }

        return $data;
    }

    public function updateProduct(Request $request, string $productId): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $product = DB::table('products')->where('tenant_id', $tenant->id)->where('id', $productId)->whereNull('deleted_at')->first();
        abort_unless($product, 404);
        $data = $request->validate(['track_serial' => ['nullable', 'boolean'], 'warranty_months' => ['nullable', 'integer', 'min:0', 'max:120']]);
        $track = (bool) ($data['track_serial'] ?? false);
        $months = (int) ($data['warranty_months'] ?? 0);
        if (! $track && DB::table('product_serials')->where('tenant_id', $tenant->id)->whereIn('product_variant_id', DB::table('product_variants')->where('product_id', $productId)->select('id'))->where('status', 'in_stock')->exists()) {
            throw ValidationException::withMessages(['track_serial' => 'Masih ada nomor seri di stok untuk produk ini. Hapus atau jual dulu sebelum mematikan pelacakan.']);
        }
        DB::table('products')->where('id', $productId)->update(['track_serial' => $track, 'warranty_months' => $months, 'updated_at' => now()]);
        $this->audit($request, 'serial.product_updated', 'product', $productId, ['track_serial' => (bool) $product->track_serial, 'warranty_months' => (int) $product->warranty_months], ['track_serial' => $track, 'warranty_months' => $months]);

        return back()->with('success', 'Pengaturan nomor seri produk disimpan.');
    }

    public function store(Request $request): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $data = $request->validate(['variant_id' => ['required', 'uuid'], 'serials' => ['required', 'string', 'max:50000'], 'notes' => ['nullable', 'string', 'max:500']]);
        $variant = DB::table('product_variants')->join('products', 'products.id', '=', 'product_variants.product_id')
            ->where('products.tenant_id', $tenant->id)->where('product_variants.id', $data['variant_id'])->where('products.track_serial', true)->first(['product_variants.id']);
        abort_unless($variant, 404);
        $serials = self::normalizeSerials(preg_split('/\r\n|\r|\n|,/', $data['serials']) ?: []);
        if (! $serials || count($serials) > 500) {
            throw ValidationException::withMessages(['serials' => 'Isi 1 sampai 500 nomor seri, satu per baris.']);
        }
        if (collect($serials)->contains(fn ($s) => mb_strlen($s) > 120)) {
            throw ValidationException::withMessages(['serials' => 'Satu nomor seri maksimal 120 karakter.']);
        }
        $existing = DB::table('product_serials')->where('tenant_id', $tenant->id)->where('product_variant_id', $variant->id)
            ->whereIn(DB::raw('lower(serial_number)'), array_map('mb_strtolower', $serials))->pluck('serial_number')->all();
        if ($existing) {
            throw ValidationException::withMessages(['serials' => 'Nomor seri sudah terdaftar: '.implode(', ', array_slice($existing, 0, 10)).'.']);
        }
        $now = now();
        DB::transaction(function () use ($serials, $tenant, $outlet, $variant, $data, $now): void {
            foreach (array_chunk($serials, 100) as $chunk) {
                DB::table('product_serials')->insert(array_map(fn ($serial) => [
                    'id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'outlet_id' => $outlet->id, 'product_variant_id' => $variant->id,
                    'serial_number' => $serial, 'status' => 'in_stock', 'notes' => $data['notes'] ?? null, 'created_by_user_id' => auth()->id(), 'created_at' => $now, 'updated_at' => $now,
                ], $chunk));
            }
        });
        $this->audit($request, 'serial.registered', 'product_variant', $variant->id, ['count' => count($serials)], ['count' => count($serials)]);

        return back()->with('success', count($serials).' nomor seri didaftarkan. Catatan: ini tidak menambah stok; stok tetap lewat pembelian atau stok awal.');
    }

    public function show(Request $request, string $serialId): View
    {
        $tenant = $request->attributes->get('tenant');
        $serial = DB::table('product_serials')->join('product_variants', 'product_variants.id', '=', 'product_serials.product_variant_id')
            ->join('products', 'products.id', '=', 'product_variants.product_id')->leftJoin('customers', 'customers.id', '=', 'product_serials.customer_id')
            ->leftJoin('sales', 'sales.id', '=', 'product_serials.sale_id')
            ->where('product_serials.tenant_id', $tenant->id)->where('product_serials.id', $serialId)
            ->select('product_serials.*', 'products.name as product_name', 'product_variants.name as variant_name', 'customers.name as customer_name', 'customers.phone as customer_phone', 'sales.sale_number')->first();
        abort_unless($serial, 404);
        $claims = DB::table('warranty_claims')->where('tenant_id', $tenant->id)->where('product_serial_id', $serialId)->orderByDesc('created_at')->get();
        $warrantyActive = $serial->warranty_until && $serial->warranty_until >= now($tenant->timezone)->toDateString();

        return view('serials.show', ['serial' => $serial, 'claims' => $claims, 'warrantyActive' => $warrantyActive, 'statuses' => self::STATUSES, 'claimStatuses' => self::CLAIM_STATUSES]);
    }

    public function setStatus(Request $request, string $serialId): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $serial = DB::table('product_serials')->where('tenant_id', $tenant->id)->where('id', $serialId)->first();
        abort_unless($serial, 404);
        $data = $request->validate(['status' => ['required', 'in:in_stock,defective'], 'reason' => ['required', 'string', 'max:500']]);
        $update = ['status' => $data['status'], 'updated_at' => now()];
        if ($data['status'] === 'in_stock') {
            $update += ['sale_id' => null, 'sale_item_id' => null, 'customer_id' => null, 'sold_at' => null, 'warranty_until' => null];
        }
        DB::table('product_serials')->where('id', $serialId)->update($update);
        $this->audit($request, 'serial.status_changed', 'product_serial', $serialId, ['status' => $serial->status], ['status' => $data['status']], $data['reason']);

        return back()->with('success', 'Status nomor seri diperbarui.');
    }

    public function storeClaim(Request $request, string $serialId): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $serial = DB::table('product_serials')->where('tenant_id', $tenant->id)->where('id', $serialId)->first();
        abort_unless($serial, 404);
        abort_unless($serial->sold_at || $serial->warranty_until, 422, 'Klaim garansi hanya untuk unit yang pernah terjual.');
        $data = $request->validate(['issue' => ['required', 'string', 'max:2000']]);
        $today = now($tenant->timezone)->toDateString();
        DB::table('warranty_claims')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'product_serial_id' => $serialId, 'claimed_on' => $today,
            'in_warranty' => $serial->warranty_until !== null && $serial->warranty_until >= $today, 'issue' => $data['issue'], 'status' => 'open',
            'created_by_user_id' => auth()->id(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return back()->with('success', 'Klaim garansi dicatat.');
    }

    public function updateClaim(Request $request, string $claimId): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        abort_unless(DB::table('warranty_claims')->where('tenant_id', $tenant->id)->where('id', $claimId)->exists(), 404);
        $data = $request->validate(['status' => ['required', 'in:'.implode(',', array_keys(self::CLAIM_STATUSES))], 'resolution' => ['nullable', 'string', 'max:2000']]);
        DB::table('warranty_claims')->where('id', $claimId)->update(['status' => $data['status'], 'resolution' => $data['resolution'] ?? null, 'updated_at' => now()]);

        return back()->with('success', 'Status klaim diperbarui.');
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private function audit(Request $request, string $action, string $subjectType, string $subjectId, array $before, array $after, ?string $reason = null): void
    {
        DB::table('audit_logs')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $request->attributes->get('tenant')->id, 'outlet_id' => $request->attributes->get('outlet')->id ?? null,
            'actor_user_id' => auth()->id(), 'action' => $action, 'subject_type' => $subjectType, 'subject_id' => $subjectId,
            'before' => json_encode($before), 'after' => json_encode($after), 'reason' => $reason, 'ip_address' => $request->ip(), 'occurred_at' => now(),
        ]);
    }
}
