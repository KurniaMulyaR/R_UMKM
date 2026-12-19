<?php

namespace App\Http\Controllers;

use App\Support\StarterPacks;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

class StarterPackController extends Controller
{
    public function index(Request $request): View
    {
        $tenant = $request->attributes->get('tenant');
        $settings = json_decode((string) $tenant->settings, true) ?: [];
        $packs = [];
        foreach (StarterPacks::all() as $key => $pack) {
            $packs[$key] = $pack + ['plan' => StarterPacks::plan($tenant->id, $key), 'applied_at' => $settings['starter_packs'][$key] ?? null];
        }

        return view('starter-packs.index', ['packs' => $packs, 'recommended' => $tenant->business_type]);
    }

    public function apply(Request $request): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $data = $request->validate(['pack' => ['required', 'in:'.implode(',', array_keys(StarterPacks::all()))]]);

        $counts = StarterPacks::apply($tenant->id, $data['pack']);
        DB::table('audit_logs')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'outlet_id' => $request->attributes->get('outlet')?->id, 'actor_user_id' => auth()->id(),
            'action' => 'starter_pack.applied', 'subject_type' => 'tenant', 'subject_id' => $tenant->id,
            'after' => json_encode(['pack' => $data['pack']] + $counts), 'ip_address' => $request->ip(), 'occurred_at' => now(),
        ]);

        $added = array_sum($counts);

        return back()->with('success', $added === 0
            ? 'Paket sudah terpasang semua; tidak ada yang perlu ditambahkan.'
            : "Paket awal dipasang: {$counts['units']} satuan, {$counts['categories']} kategori, {$counts['expense_accounts']} akun biaya, {$counts['quick_replies']} balasan cepat.");
    }
}
