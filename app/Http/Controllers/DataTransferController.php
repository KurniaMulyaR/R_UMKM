<?php

namespace App\Http\Controllers;

use App\Support\AssetImport;
use App\Support\CsvDownload;
use App\Support\CsvTable;
use App\Support\CustomerImport;
use App\Support\ProductImport;
use App\Support\XlsxReader;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DataTransferController extends Controller
{
    private const TYPES = ['products' => 'Produk', 'customers' => 'Pelanggan', 'assets' => 'Aset usaha'];

    public function index(Request $request): View
    {
        $tenant = $request->attributes->get('tenant');
        $batches = DB::table('import_batches')->where('tenant_id', $tenant->id)->orderByDesc('created_at')->limit(15)
            ->get(['id', 'type', 'status', 'filename', 'total_rows', 'valid_rows', 'error_rows', 'created_at', 'completed_at']);
        $today = Carbon::now($tenant->timezone)->toDateString();

        return view('data-transfer.index', ['batches' => $batches, 'types' => self::TYPES, 'monthStart' => Carbon::now($tenant->timezone)->startOfMonth()->toDateString(), 'today' => $today]);
    }

    public function template(string $type): Response
    {
        abort_unless(isset(self::TYPES[$type]), 404);
        $content = "\xEF\xBB\xBF".$this->importer($type)::template();

        return response($content, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="template-import-'.$type.'.csv"',
        ]);
    }

    public function upload(Request $request, string $type): RedirectResponse
    {
        abort_unless(isset(self::TYPES[$type]), 404);
        $tenant = $request->attributes->get('tenant');
        $request->validate(['file' => ['required', 'file', 'mimes:csv,txt,xlsx', 'max:2048']], ['file.required' => 'Pilih file CSV atau Excel (.xlsx) dulu.', 'file.mimes' => 'File harus berformat CSV atau Excel (.xlsx).', 'file.max' => 'Ukuran file maksimal 2 MB.']);
        $aliases = $this->importer($type)::ALIASES;
        $source = $request->file('file')->getRealPath();
        $temporary = strtolower($request->file('file')->getClientOriginalExtension()) === 'xlsx' ? XlsxReader::toCsvFile($source) : null;
        try {
            $table = CsvTable::read($temporary ?? $source, $aliases);
        } finally {
            if ($temporary !== null) {
                @unlink($temporary);
            }
        }
        if ($table['rows'] === []) {
            throw ValidationException::withMessages(['file' => 'File tidak berisi baris data.']);
        }
        $parsed = $this->importer($type)::parse($tenant, $table['header'], $table['rows']);
        $errorRows = count(array_filter($parsed, fn ($row) => $row['errors'] !== []));
        $id = (string) Str::uuid();
        DB::table('import_batches')->insert(['id' => $id, 'tenant_id' => $tenant->id, 'type' => $type, 'status' => 'preview', 'filename' => Str::limit($request->file('file')->getClientOriginalName(), 180, ''),
            'total_rows' => count($parsed), 'valid_rows' => count($parsed) - $errorRows, 'error_rows' => $errorRows, 'rows' => json_encode($parsed), 'created_by_user_id' => auth()->id(),
            'created_at' => now(), 'updated_at' => now()]);

        return redirect()->route('data-transfer.preview', $id);
    }

    public function preview(Request $request, string $id): View
    {
        $batch = $this->batch($request, $id);
        $rows = json_decode($batch->rows, true) ?: [];
        $columns = $this->importer($batch->type)::PREVIEW_COLUMNS;

        return view('data-transfer.preview', ['batch' => $batch, 'rows' => array_slice($rows, 0, 300), 'hidden' => max(0, count($rows) - 300), 'columns' => $columns, 'typeLabel' => self::TYPES[$batch->type] ?? $batch->type,
            'result' => $batch->result ? json_decode($batch->result, true) : null]);
    }

    public function approve(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $batch = $this->batch($request, $id);
        abort_unless($batch->status === 'preview', 404);
        $valid = array_values(array_filter(json_decode($batch->rows, true) ?: [], fn ($row) => $row['errors'] === []));
        if ($valid === []) {
            throw ValidationException::withMessages(['import' => 'Tidak ada baris yang valid untuk disimpan. Perbaiki file lalu unggah ulang.']);
        }

        $result = DB::transaction(function () use ($tenant, $outlet, $batch, $valid) {
            $now = now();
            $claimed = DB::table('import_batches')->where('id', $batch->id)->where('status', 'preview')->update(['status' => 'completed', 'completed_at' => $now, 'updated_at' => $now]);
            abort_unless($claimed === 1, 409, 'Import ini sudah diproses.');
            $result = $this->importer($batch->type)::commit($tenant, $outlet, $valid);
            $result['skipped'] = (int) $batch->error_rows;
            DB::table('import_batches')->where('id', $batch->id)->update(['result' => json_encode($result)]);
            DB::table('audit_logs')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'outlet_id' => $outlet->id, 'actor_user_id' => auth()->id(), 'action' => 'import.completed',
                'subject_type' => 'import_batch', 'subject_id' => $batch->id, 'after' => json_encode(['type' => $batch->type, 'filename' => $batch->filename] + $result), 'ip_address' => request()->ip(), 'occurred_at' => $now]);

            return $result;
        });

        return redirect()->route('data-transfer.preview', $id)->with('success', $result['created'].' data berhasil diimpor.'.($result['skipped'] > 0 ? ' '.$result['skipped'].' baris bermasalah dilewati.' : ''));
    }

    public function cancel(Request $request, string $id): RedirectResponse
    {
        $batch = $this->batch($request, $id);
        abort_unless($batch->status === 'preview', 404);
        DB::table('import_batches')->where('id', $id)->update(['status' => 'cancelled', 'rows' => '[]', 'updated_at' => now()]);

        return redirect()->route('data-transfer.index')->with('success', 'Import dibatalkan. Tidak ada data yang disimpan.');
    }

    public function errors(Request $request, string $id): StreamedResponse
    {
        $batch = $this->batch($request, $id);
        $rows = array_values(array_filter(json_decode($batch->rows, true) ?: [], fn ($row) => $row['errors'] !== []));
        abort_if($rows === [], 404);
        $columns = $this->importer($batch->type)::PREVIEW_COLUMNS;

        return CsvDownload::stream("baris-gagal-{$batch->type}.csv", array_merge(['Baris di file', 'Masalah'], array_values($columns)),
            array_map(fn ($row) => array_merge([$row['line'], implode(' ', $row['errors'])], array_map(fn ($key) => (string) ($row['data'][$key] ?? ''), array_keys($columns))), $rows));
    }

    public function exportProducts(Request $request): StreamedResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $rows = DB::table('products')->join('product_variants', 'product_variants.product_id', '=', 'products.id')->leftJoin('product_categories', 'product_categories.id', '=', 'products.category_id')
            ->leftJoin('units', 'units.id', '=', 'products.base_unit_id')
            ->leftJoin('product_prices', function ($join) use ($outlet) {
                $join->on('product_prices.product_variant_id', '=', 'product_variants.id')->where('product_prices.price_type', 'retail')->where('product_prices.is_active', true)
                    ->whereColumn('product_prices.unit_id', 'products.base_unit_id')->where(fn ($query) => $query->where('product_prices.outlet_id', $outlet->id)->orWhereNull('product_prices.outlet_id'));
            })
            ->leftJoin('stock_balances', function ($join) use ($outlet) {
                $join->on('stock_balances.product_variant_id', '=', 'product_variants.id')->where('stock_balances.outlet_id', $outlet->id);
            })
            ->where('products.tenant_id', $tenant->id)->whereNull('products.deleted_at')->where('product_variants.is_active', true)->orderBy('products.name')->orderBy('product_variants.created_at')
            ->select('products.name', 'products.sku', 'product_categories.name as category', 'units.symbol', 'units.name as unit_name', 'product_prices.price', 'product_variants.cost_price',
                'stock_balances.quantity_on_hand', 'products.min_stock', 'products.track_stock', 'products.is_active', 'product_variants.name as variant_name', 'products.id as product_id', 'product_variants.id as variant_id')
            ->get();
        $barcodes = DB::table('product_barcodes')->where('tenant_id', $tenant->id)->orderByDesc('is_primary')->pluck('barcode', 'product_variant_id');

        return CsvDownload::stream('produk-'.Carbon::now($tenant->timezone)->toDateString().'.csv',
            ['nama', 'sku', 'kategori', 'satuan', 'harga_jual', 'harga_beli', 'stok_awal', 'stok_minimum', 'barcode', 'lacak_stok', 'varian', 'aktif'],
            $rows->map(fn ($row) => [$row->name, $row->sku, $row->category ?? '', $row->symbol ?: $row->unit_name, (float) ($row->price ?? 0), (float) $row->cost_price, (float) ($row->quantity_on_hand ?? 0),
                (float) ($row->min_stock ?? 0), $barcodes[$row->variant_id] ?? '', $row->track_stock ? 'ya' : 'tidak', $row->variant_name === 'Default' ? '' : $row->variant_name, $row->is_active ? 'ya' : 'tidak']));
    }

    public function exportCustomers(Request $request): StreamedResponse
    {
        $tenant = $request->attributes->get('tenant');
        $rows = DB::table('customers')->where('tenant_id', $tenant->id)->whereNull('deleted_at')->orderBy('name')->get(['name', 'phone', 'email', 'address', 'bank_name', 'bank_account_number', 'is_active']);

        return CsvDownload::stream('pelanggan-'.Carbon::now($tenant->timezone)->toDateString().'.csv', ['nama', 'hp', 'email', 'alamat', 'bank', 'rekening', 'aktif'],
            $rows->map(fn ($row) => [$row->name, $row->phone ?? '', $row->email ?? '', $row->address ?? '', $row->bank_name ?? '', $row->bank_account_number ?? '', $row->is_active ? 'ya' : 'tidak']));
    }

    public function exportSales(Request $request): StreamedResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $valid = fn (?string $value) => $value && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) && strtotime($value) !== false;
        $from = $valid($request->query('from')) ? $request->query('from') : Carbon::now($tenant->timezone)->startOfMonth()->toDateString();
        $to = $valid($request->query('to')) ? $request->query('to') : Carbon::now($tenant->timezone)->toDateString();
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }
        $rows = DB::table('sales')->leftJoin('customers', 'customers.id', '=', 'sales.customer_id')->where('sales.tenant_id', $tenant->id)->where('sales.outlet_id', $outlet->id)
            ->whereBetween('sales.sold_at', [Carbon::parse($from, $tenant->timezone)->startOfDay(), Carbon::parse($to, $tenant->timezone)->endOfDay()])->orderBy('sales.sold_at')
            ->get(['sales.sale_number', 'sales.sold_at', 'customers.name as customer', 'sales.status', 'sales.subtotal', 'sales.discount_total', 'sales.promo_total', 'sales.tax_total', 'sales.grand_total', 'sales.paid_total', 'sales.returned_total']);

        return CsvDownload::stream("penjualan-{$from}-sd-{$to}.csv", ['nomor', 'tanggal', 'pelanggan', 'status', 'subtotal', 'diskon_total', 'promo', 'ppn', 'total', 'dibayar', 'diretur'],
            $rows->map(fn ($row) => [$row->sale_number, Carbon::parse($row->sold_at)->timezone($tenant->timezone)->format('Y-m-d H:i'), $row->customer ?? '', $row->status, (float) $row->subtotal,
                (float) $row->discount_total, (float) $row->promo_total, (float) $row->tax_total, (float) $row->grand_total, (float) $row->paid_total, (float) $row->returned_total]));
    }

    /** @return class-string<ProductImport|CustomerImport|AssetImport> */
    private function importer(string $type): string
    {
        return match ($type) {
            'products' => ProductImport::class,
            'customers' => CustomerImport::class,
            'assets' => AssetImport::class,
            default => abort(404),
        };
    }

    private function batch(Request $request, string $id): object
    {
        $tenant = $request->attributes->get('tenant');
        $batch = DB::table('import_batches')->where('tenant_id', $tenant->id)->where('id', $id)->first();
        abort_unless($batch, 404);

        return $batch;
    }
}
