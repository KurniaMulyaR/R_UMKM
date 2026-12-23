<?php

namespace App\Http\Controllers;

use App\Support\RestockAdvisor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class RestockController extends Controller
{
    public function index(Request $request): View
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $cover = max(1, min((int) $request->query('cover', 14), 60));
        $lead = max(0, min((int) $request->query('lead', 3), 30));
        $window = max(7, min((int) $request->query('window', 28), 90));
        $season = $request->query('season', '1') !== '0';
        $rows = RestockAdvisor::suggestions($tenant, $outlet->id, $cover, $lead, $window, $season);
        $suppliers = DB::table('suppliers')->where('tenant_id', $tenant->id)->where('is_active', true)->whereNull('deleted_at')->orderBy('name')->get(['id', 'name']);

        return view('purchasing.restock', compact('rows', 'suppliers', 'cover', 'lead', 'window', 'season'));
    }

    /** Buat draf PO per pemasok dari baris yang dicentang. Draf tetap harus disetujui di halaman PO. */
    public function draft(Request $request, PurchasingController $purchasing): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $data = $request->validate(['lead' => ['nullable', 'integer', 'min:0', 'max:30'], 'items' => ['required', 'array', 'max:100'], 'items.*.variant_id' => ['required', 'uuid'], 'items.*.include' => ['nullable', 'boolean'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'max:999999'], 'items.*.unit_cost' => ['required', 'numeric', 'min:0', 'max:99999999999'], 'items.*.supplier_id' => ['nullable', 'uuid']]);
        $chosen = collect($data['items'])->filter(fn (array $row) => ! empty($row['include']))->values();
        if ($chosen->isEmpty()) {
            return back()->withErrors(['items' => 'Centang minimal satu produk untuk dibuatkan draf PO.']);
        }
        if ($chosen->contains(fn (array $row) => empty($row['supplier_id']))) {
            return back()->withErrors(['items' => 'Pilih pemasok untuk semua produk yang dicentang.']);
        }
        $neededAt = Carbon::now($tenant->timezone)->addDays((int) ($data['lead'] ?? 3))->toDateString();
        $orderIds = DB::transaction(fn () => $chosen->groupBy('supplier_id')->map(fn ($group, $supplierId) => $purchasing->createDraftOrder($tenant, $outlet, [
            'supplier_id' => (string) $supplierId, 'needed_at' => $neededAt,
            'items' => $group->map(fn (array $row) => ['variant_id' => $row['variant_id'], 'quantity' => $row['quantity'], 'unit_cost' => $row['unit_cost']])->values()->all(),
        ]))->values()->all());

        return redirect()->route('purchasing.index')->with('success', count($orderIds).' draf pesanan beli dibuat dari rekomendasi restock. Periksa lalu setujui satu per satu.');
    }
}
