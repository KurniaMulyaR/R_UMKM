<?php

namespace App\Http\Controllers;

use App\Support\CsvDownload;
use App\Support\CsvTable;
use App\Support\DineIn;
use App\Support\Marketplace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class MarketplaceController extends Controller
{
    private const ORDER_ALIASES = [
        'no_pesanan' => 'order_id', 'nomor_pesanan' => 'order_id', 'order_no' => 'order_id', 'sku_induk' => 'sku', 'nomor_referensi_sku' => 'sku', 'jumlah' => 'qty', 'quantity' => 'qty',
        'harga' => 'price', 'harga_satuan' => 'price', 'pembeli' => 'buyer', 'nama_pembeli' => 'buyer', 'alamat' => 'address', 'alamat_pengiriman' => 'address',
        'resi' => 'tracking', 'no_resi' => 'tracking', 'ongkir' => 'shipping_fee', 'biaya_platform' => 'platform_fee', 'komisi' => 'platform_fee',
    ];

    public function index(Request $request): View
    {
        $tenant = $request->attributes->get('tenant');
        $from = Carbon::parse($request->query('from', Carbon::now($tenant->timezone)->startOfMonth()->toDateString()), $tenant->timezone)->startOfDay();
        $to = Carbon::parse($request->query('to', Carbon::now($tenant->timezone)->toDateString()), $tenant->timezone)->endOfDay();
        $channels = DB::table('sales_channels')->where('tenant_id', $tenant->id)->orderBy('name')->get();

        $report = [];
        $keys = array_merge(['pos'], $channels->pluck('key')->all());
        foreach ($keys as $key) {
            $sales = DB::table('sales')->where('tenant_id', $tenant->id)->where('channel', $key)->whereIn('status', ['completed', 'partially_returned'])->whereBetween('sold_at', [$from, $to]);
            $net = (float) (clone $sales)->selectRaw('COALESCE(SUM(grand_total - returned_total),0) as net')->value('net');
            $cogs = (float) DB::table('sale_items')->join('sales', 'sales.id', '=', 'sale_items.sale_id')->where('sales.tenant_id', $tenant->id)->where('sales.channel', $key)
                ->whereIn('sales.status', ['completed', 'partially_returned'])->whereBetween('sales.sold_at', [$from, $to])->sum(DB::raw('sale_items.quantity * sale_items.unit_cost_snapshot'));
            $fees = (float) DB::table('channel_orders')->join('sales', 'sales.id', '=', 'channel_orders.sale_id')->join('sales_channels', 'sales_channels.id', '=', 'channel_orders.channel_id')
                ->where('channel_orders.tenant_id', $tenant->id)->where('sales_channels.key', $key)->whereIn('sales.status', ['completed', 'partially_returned'])->whereBetween('sales.sold_at', [$from, $to])->sum('channel_orders.platform_fee');
            $count = (clone $sales)->count();
            if ($key !== 'pos' || $count > 0) {
                $report[] = ['key' => $key, 'name' => $key === 'pos' ? 'Kasir toko' : $channels->firstWhere('key', $key)->name, 'orders' => $count, 'net' => $net, 'cogs' => $cogs, 'fees' => $fees, 'margin' => round($net - $cogs - $fees, 2)];
            }
        }

        return view('marketplace.index', ['channels' => $channels, 'report' => $report, 'from' => $from->toDateString(), 'to' => $to->toDateString(), 'labels' => Marketplace::CHANNEL_KEYS]);
    }

    public function store(Request $request): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $data = $request->validate([
            'key' => ['required', 'in:'.implode(',', array_keys(Marketplace::CHANNEL_KEYS))], 'name' => ['nullable', 'string', 'max:80'],
            'stock_buffer' => ['nullable', 'numeric', 'min:0', 'max:999999'], 'price_markup_percent' => ['nullable', 'numeric', 'min:0', 'max:500'],
            'commission_percent' => ['nullable', 'numeric', 'min:0', 'max:100'], 'service_fee_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ]);
        if (DB::table('sales_channels')->where('tenant_id', $tenant->id)->where('key', $data['key'])->exists()) {
            throw ValidationException::withMessages(['key' => 'Kanal ini sudah ditambahkan.']);
        }
        abort_if(($outlet->location_type ?? 'outlet') === 'warehouse', 422, 'Pilih outlet jualan, bukan gudang, sebagai sumber stok kanal.');
        $id = (string) Str::uuid();
        DB::table('sales_channels')->insert([
            'id' => $id, 'tenant_id' => $tenant->id, 'outlet_id' => $outlet->id, 'key' => $data['key'], 'name' => ($data['name'] ?? null) ?: Marketplace::CHANNEL_KEYS[$data['key']],
            'stock_buffer' => $data['stock_buffer'] ?? 0, 'price_markup_percent' => $data['price_markup_percent'] ?? 0, 'commission_percent' => $data['commission_percent'] ?? 0,
            'service_fee_percent' => $data['service_fee_percent'] ?? 0, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return redirect()->route('marketplace.show', $id)->with('success', 'Kanal ditambahkan. Petakan produk lalu ekspor stok dan harga.');
    }

    public function show(Request $request, string $id): View
    {
        $tenant = $request->attributes->get('tenant');
        $channel = $this->channel($request, $id);
        $now = now($tenant->timezone);
        $listings = DB::table('channel_listings')->join('product_variants', 'product_variants.id', '=', 'channel_listings.product_variant_id')->join('products', 'products.id', '=', 'product_variants.product_id')
            ->where('channel_listings.channel_id', $channel->id)->orderBy('products.name')
            ->get(['channel_listings.*', 'products.name as product_name', 'product_variants.name as variant_name', 'product_variants.sku as variant_sku', 'products.sku as product_sku', 'products.base_unit_id'])
            ->map(function ($listing) use ($channel, $tenant, $now) {
                $retail = DineIn::retailPrice($tenant->id, $channel->outlet_id, $listing->product_variant_id, $listing->base_unit_id, $now);
                $listing->available = Marketplace::availableQuantity($channel, $listing);
                $listing->price = Marketplace::channelPrice($channel, $listing, $retail);
                $listing->dirty = $listing->last_pushed_qty === null || abs((float) $listing->last_pushed_qty - $listing->available) > 0.0001
                    || ($listing->price !== null && ($listing->last_pushed_price === null || abs((float) $listing->last_pushed_price - $listing->price) > 0.004));

                return $listing;
            });
        $orders = DB::table('channel_orders')->leftJoin('sales', 'sales.id', '=', 'channel_orders.sale_id')->where('channel_orders.channel_id', $channel->id)
            ->orderByDesc('channel_orders.created_at')->limit(50)->get(['channel_orders.*', 'sales.status as sale_status', 'sales.sale_number', 'sales.grand_total', 'sales.paid_total', 'sales.returned_total']);
        $logs = DB::table('channel_sync_logs')->where('channel_id', $channel->id)->orderByDesc('created_at')->limit(10)->get();

        return view('marketplace.show', ['channel' => $channel, 'listings' => $listings, 'orders' => $orders, 'logs' => $logs, 'unmapped' => $this->unmappedCount($channel)]);
    }

    public function update(Request $request, string $id): RedirectResponse
    {
        $channel = $this->channel($request, $id);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'], 'is_active' => ['nullable', 'boolean'], 'stock_buffer' => ['required', 'numeric', 'min:0', 'max:999999'],
            'price_markup_percent' => ['required', 'numeric', 'min:0', 'max:500'], 'commission_percent' => ['required', 'numeric', 'min:0', 'max:100'], 'service_fee_percent' => ['required', 'numeric', 'min:0', 'max:100'],
        ]);
        DB::table('sales_channels')->where('id', $channel->id)->update($data + ['is_active' => $request->boolean('is_active'), 'updated_at' => now()]);

        return back()->with('success', 'Pengaturan kanal disimpan.');
    }

    public function autoMap(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $channel = $this->channel($request, $id);
        $variants = DB::table('product_variants')->join('products', 'products.id', '=', 'product_variants.product_id')->where('product_variants.tenant_id', $tenant->id)
            ->where('product_variants.is_active', true)->where('products.is_active', true)->whereNull('products.deleted_at')
            ->whereNotIn('product_variants.id', DB::table('channel_listings')->where('channel_id', $channel->id)->select('product_variant_id'))
            ->get(['product_variants.id', DB::raw('COALESCE(product_variants.sku, products.sku) as sku')]);
        $added = 0;
        foreach ($variants as $variant) {
            if (! $variant->sku || DB::table('channel_listings')->where('channel_id', $channel->id)->where('external_sku', $variant->sku)->exists()) {
                continue;
            }
            DB::table('channel_listings')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'channel_id' => $channel->id, 'product_variant_id' => $variant->id,
                'external_sku' => $variant->sku, 'created_at' => now(), 'updated_at' => now()]);
            $added++;
        }
        Marketplace::log($channel, 'mapping', 'ok', "Pemetaan otomatis lewat SKU: {$added} produk ditambahkan.");

        return back()->with('success', "{$added} produk dipetakan lewat SKU.");
    }

    public function storeListing(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $channel = $this->channel($request, $id);
        $data = $request->validate([
            'internal_sku' => ['required', 'string', 'max:80'], 'external_sku' => ['required', 'string', 'max:120'], 'external_item_id' => ['nullable', 'string', 'max:120'],
            'channel_price' => ['nullable', 'numeric', 'min:0'], 'buffer_override' => ['nullable', 'numeric', 'min:0'],
        ]);
        $variantId = DB::table('product_variants')->join('products', 'products.id', '=', 'product_variants.product_id')->where('product_variants.tenant_id', $tenant->id)
            ->where(fn ($q) => $q->where('product_variants.sku', $data['internal_sku'])->orWhere('products.sku', $data['internal_sku']))->value('product_variants.id');
        if (! $variantId) {
            throw ValidationException::withMessages(['internal_sku' => 'SKU produk tidak ditemukan.']);
        }
        if (DB::table('channel_listings')->where('channel_id', $channel->id)->where(fn ($q) => $q->where('product_variant_id', $variantId)->orWhere('external_sku', $data['external_sku']))->exists()) {
            throw ValidationException::withMessages(['external_sku' => 'Produk atau SKU kanal ini sudah dipetakan.']);
        }
        DB::table('channel_listings')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'channel_id' => $channel->id, 'product_variant_id' => $variantId,
            'external_sku' => $data['external_sku'], 'external_item_id' => $data['external_item_id'] ?? null, 'channel_price' => $data['channel_price'] ?? null, 'buffer_override' => $data['buffer_override'] ?? null,
            'created_at' => now(), 'updated_at' => now()]);

        return back()->with('success', 'Pemetaan ditambahkan.');
    }

    public function destroyListing(Request $request, string $id, string $listingId): RedirectResponse
    {
        $channel = $this->channel($request, $id);
        DB::table('channel_listings')->where('channel_id', $channel->id)->where('id', $listingId)->delete();

        return back()->with('success', 'Pemetaan dihapus.');
    }

    /** Ekspor stok dan harga untuk diunggah ke marketplace; setelah diunduh, angka itu dianggap sudah terkirim. */
    public function export(Request $request, string $id): StreamedResponse
    {
        $tenant = $request->attributes->get('tenant');
        $channel = $this->channel($request, $id);
        $now = now($tenant->timezone);
        $rows = [];
        $listings = DB::table('channel_listings')->join('product_variants', 'product_variants.id', '=', 'channel_listings.product_variant_id')->join('products', 'products.id', '=', 'product_variants.product_id')
            ->where('channel_listings.channel_id', $channel->id)->orderBy('channel_listings.external_sku')->get(['channel_listings.*', 'products.base_unit_id', 'products.name']);
        foreach ($listings as $listing) {
            $retail = DineIn::retailPrice($tenant->id, $channel->outlet_id, $listing->product_variant_id, $listing->base_unit_id, $now);
            $qty = Marketplace::availableQuantity($channel, $listing);
            $price = Marketplace::channelPrice($channel, $listing, $retail);
            $rows[] = [$listing->external_sku, $listing->external_item_id, $listing->name, $qty, $price];
            DB::table('channel_listings')->where('id', $listing->id)->update(['last_pushed_qty' => $qty, 'last_pushed_price' => $price, 'last_synced_at' => $now, 'updated_at' => $now]);
        }
        Marketplace::log($channel, 'stock_export', 'ok', 'Ekspor stok dan harga: '.count($rows).' produk.');

        return CsvDownload::stream('stok-harga-'.$channel->key.'-'.$now->format('Ymd-His').'.csv', ['sku', 'item_id', 'nama', 'stok', 'harga'], $rows);
    }

    public function importOrders(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $channel = $this->channel($request, $id);
        $request->validate(['file' => ['required', 'file', 'mimes:csv,txt', 'max:4096']]);
        $table = CsvTable::read($request->file('file')->getRealPath(), self::ORDER_ALIASES);
        foreach (['order_id', 'sku', 'qty', 'price'] as $column) {
            if (! in_array($column, $table['header'], true)) {
                throw ValidationException::withMessages(['file' => 'Kolom wajib tidak ditemukan: '.$column.'.']);
            }
        }
        $result = Marketplace::importOrders($tenant, $channel, array_column($table['rows'], 'cells'));
        $message = "{$result['imported']} pesanan masuk, {$result['duplicates']} duplikat dilewati.";
        if ($result['failed']) {
            return back()->with('success', $message)->withErrors(['file' => implode(' | ', array_slice($result['failed'], 0, 5))]);
        }

        return back()->with('success', $message);
    }

    public function settle(Request $request, string $id, string $orderId): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $channel = $this->channel($request, $id);
        $data = $request->validate(['received' => ['required', 'numeric', 'min:0', 'max:99999999999999']]);
        Marketplace::settle($tenant, $channel, $orderId, (float) $data['received']);

        return back()->with('success', 'Pencairan dana dicatat.');
    }

    private function channel(Request $request, string $id): object
    {
        $channel = DB::table('sales_channels')->where('tenant_id', $request->attributes->get('tenant')->id)->where('id', $id)->first();
        abort_unless($channel, 404);

        return $channel;
    }

    private function unmappedCount(object $channel): int
    {
        return DB::table('product_variants')->join('products', 'products.id', '=', 'product_variants.product_id')->where('product_variants.tenant_id', $channel->tenant_id)
            ->where('product_variants.is_active', true)->where('products.is_active', true)->whereNull('products.deleted_at')
            ->whereNotIn('product_variants.id', DB::table('channel_listings')->where('channel_id', $channel->id)->select('product_variant_id'))->count();
    }
}
