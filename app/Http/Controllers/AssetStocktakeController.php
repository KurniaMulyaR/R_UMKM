<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * Label QR aset dan opname berkala: setiap aset dipindai dengan kamera HP (atau kodenya diketik), sisanya ditandai tidak ditemukan.
 */
class AssetStocktakeController extends Controller
{
    public const CONDITIONS = ['good' => 'Baik', 'needs_service' => 'Perlu servis', 'damaged' => 'Rusak'];

    public function labels(Request $request): View
    {
        $tenant = $request->attributes->get('tenant');
        $ids = collect((array) $request->query('ids', []))->filter(fn ($id) => is_string($id) && Str::isUuid($id))->values();
        $assets = DB::table('business_assets')->where('tenant_id', $tenant->id)->whereIn('status', ['active', 'inactive'])
            ->when($ids->isNotEmpty(), fn ($query) => $query->whereIn('id', $ids->all()))->orderBy('code')->limit(300)->get(['id', 'code', 'name', 'location']);

        return view('assets.labels', ['assets' => $assets, 'tenantName' => $tenant->name]);
    }

    public function index(Request $request): View
    {
        $tenant = $request->attributes->get('tenant');
        $stocktakes = DB::table('asset_stocktakes')->where('tenant_id', $tenant->id)->orderByDesc('created_at')->limit(30)->get()->map(function ($stocktake) {
            $items = DB::table('asset_stocktake_items')->where('asset_stocktake_id', $stocktake->id);
            $stocktake->total = (clone $items)->count();
            $stocktake->found = (clone $items)->where('found', true)->count();
            $stocktake->missing = (clone $items)->where('found', false)->count();

            return $stocktake;
        });

        return view('assets.stocktakes', ['stocktakes' => $stocktakes]);
    }

    public function store(Request $request): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $data = $request->validate(['title' => ['nullable', 'string', 'max:120']]);
        if (DB::table('asset_stocktakes')->where('tenant_id', $tenant->id)->where('status', 'open')->exists()) {
            return back()->withErrors(['title' => 'Masih ada opname yang berjalan. Selesaikan dulu sebelum memulai yang baru.']);
        }
        $assets = DB::table('business_assets')->where('tenant_id', $tenant->id)->whereIn('status', ['active', 'inactive'])->orderBy('code')->get(['id', 'name', 'code', 'location']);
        if ($assets->isEmpty()) {
            return back()->withErrors(['title' => 'Belum ada aset yang bisa diperiksa.']);
        }
        $now = now($tenant->timezone);
        $id = (string) Str::uuid();
        DB::transaction(function () use ($tenant, $data, $assets, $id, $now) {
            DB::table('asset_stocktakes')->insert(['id' => $id, 'tenant_id' => $tenant->id, 'title' => ($data['title'] ?? null) ?: 'Opname aset '.$now->format('d M Y'), 'status' => 'open', 'created_by_user_id' => auth()->id(), 'created_at' => $now, 'updated_at' => $now]);
            foreach ($assets as $asset) {
                DB::table('asset_stocktake_items')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'asset_stocktake_id' => $id, 'business_asset_id' => $asset->id, 'asset_name' => $asset->name, 'asset_code' => $asset->code,
                    'expected_location' => $asset->location, 'created_at' => $now, 'updated_at' => $now]);
            }
        });

        return redirect()->route('assets.stocktakes.show', $id);
    }

    public function show(Request $request, string $id): View
    {
        $stocktake = $this->find($request, $id);
        $items = DB::table('asset_stocktake_items')->where('asset_stocktake_id', $id)->orderByRaw('CASE WHEN found IS NULL THEN 0 ELSE 1 END')->orderBy('asset_code')->get();

        return view('assets.stocktake', ['stocktake' => $stocktake, 'items' => $items, 'conditions' => self::CONDITIONS]);
    }

    /** Menerima isi QR (alamat halaman aset atau kode aset) dan menandai aset itu ditemukan. */
    public function scan(Request $request, string $id): JsonResponse
    {
        $tenant = $request->attributes->get('tenant');
        $stocktake = $this->find($request, $id);
        if ($stocktake->status !== 'open') {
            return response()->json(['ok' => false, 'message' => 'Opname ini sudah selesai.'], 409);
        }
        $data = $request->validate(['code' => ['required', 'string', 'max:300'], 'condition' => ['nullable', 'in:'.implode(',', array_keys(self::CONDITIONS))]]);
        $code = trim($data['code']);
        $assetId = preg_match('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i', $code, $match) ? strtolower($match[0]) : null;
        $item = DB::table('asset_stocktake_items')->where('asset_stocktake_id', $id)->where('tenant_id', $tenant->id)
            ->when($assetId, fn ($query) => $query->where('business_asset_id', $assetId), fn ($query) => $query->whereRaw('LOWER(asset_code) = ?', [mb_strtolower($code)]))->first();
        if (! $item) {
            return response()->json(['ok' => false, 'message' => 'Kode "'.Str::limit($code, 40).'" tidak ada di daftar opname ini.'], 404);
        }
        $already = $item->found === 1 || $item->found === true;
        $now = now($tenant->timezone);
        DB::table('asset_stocktake_items')->where('id', $item->id)->update(['found' => true, 'condition' => $data['condition'] ?? $item->condition ?? 'good', 'checked_at' => $item->checked_at ?: $now, 'updated_at' => $now]);
        $remaining = DB::table('asset_stocktake_items')->where('asset_stocktake_id', $id)->whereNull('found')->count();

        return response()->json(['ok' => true, 'already' => $already, 'name' => $item->asset_name, 'code' => $item->asset_code, 'remaining' => $remaining,
            'message' => $already ? $item->asset_name.' sudah dipindai sebelumnya.' : $item->asset_name.' ditemukan.']);
    }

    public function updateItem(Request $request, string $id, string $itemId): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $stocktake = $this->find($request, $id);
        abort_unless($stocktake->status === 'open', 404);
        $data = $request->validate(['found' => ['required', 'in:1,0'], 'condition' => ['nullable', 'in:'.implode(',', array_keys(self::CONDITIONS))], 'note' => ['nullable', 'string', 'max:255']]);
        $now = now($tenant->timezone);
        $updated = DB::table('asset_stocktake_items')->where('asset_stocktake_id', $id)->where('id', $itemId)->update([
            'found' => $data['found'] === '1', 'condition' => $data['found'] === '1' ? ($data['condition'] ?? 'good') : null, 'note' => $data['note'] ?? null, 'checked_at' => $now, 'updated_at' => $now]);
        abort_unless($updated === 1, 404);

        return back();
    }

    public function complete(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $stocktake = $this->find($request, $id);
        abort_unless($stocktake->status === 'open', 404);
        $now = now($tenant->timezone);
        DB::transaction(function () use ($id, $now) {
            DB::table('asset_stocktake_items')->where('asset_stocktake_id', $id)->whereNull('found')->update(['found' => false, 'checked_at' => $now, 'updated_at' => $now]);
            DB::table('asset_stocktakes')->where('id', $id)->update(['status' => 'completed', 'completed_at' => $now, 'updated_at' => $now]);
        });

        return redirect()->route('assets.stocktakes.show', $id)->with('success', 'Opname selesai. Aset yang belum dipindai ditandai tidak ditemukan.');
    }

    private function find(Request $request, string $id): object
    {
        $tenant = $request->attributes->get('tenant');
        $stocktake = DB::table('asset_stocktakes')->where('tenant_id', $tenant->id)->where('id', $id)->first();
        abort_unless($stocktake !== null, 404);

        return $stocktake;
    }
}
