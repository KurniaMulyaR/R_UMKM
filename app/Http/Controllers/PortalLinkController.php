<?php

namespace App\Http\Controllers;

use App\Support\PortalLinks;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PortalLinkController extends Controller
{
    public function store(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $sale = DB::table('sales')->where('tenant_id', $tenant->id)->where('outlet_id', $outlet->id)->where('id', $id)->first();
        abort_unless($sale && $sale->customer_id && in_array($sale->status, ['completed', 'partially_returned'], true), 404);

        $existing = DB::table('customer_portal_links')->where('tenant_id', $tenant->id)->where('sale_id', $sale->id)->whereNull('revoked_at')->where('expires_at', '>', now())->exists();
        if (! $existing) {
            $link = PortalLinks::create($tenant->id, $sale->id, auth()->id());
            $this->audit($request, $sale->id, 'portal_link.created', ['link_id' => $link['id']]);
        }

        return redirect()->route('sales.show', $sale->id)->with('success', 'Tautan portal pelanggan siap dibagikan.');
    }

    public function revoke(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        abort_unless(DB::table('sales')->where('tenant_id', $tenant->id)->where('outlet_id', $outlet->id)->where('id', $id)->exists(), 404);

        $revoked = DB::table('customer_portal_links')->where('tenant_id', $tenant->id)->where('sale_id', $id)->whereNull('revoked_at')->update(['revoked_at' => now(), 'updated_at' => now()]);
        if ($revoked > 0) {
            $this->audit($request, $id, 'portal_link.revoked', ['count' => $revoked]);
        }

        return redirect()->route('sales.show', $id)->with('success', 'Tautan portal dicabut dan langsung tidak bisa dibuka.');
    }

    /** @param array<string, mixed> $after */
    private function audit(Request $request, string $saleId, string $action, array $after): void
    {
        DB::table('audit_logs')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $request->attributes->get('tenant')->id, 'outlet_id' => $request->attributes->get('outlet')->id,
            'actor_user_id' => auth()->id(), 'action' => $action, 'subject_type' => 'sale', 'subject_id' => $saleId,
            'after' => json_encode($after), 'ip_address' => $request->ip(), 'occurred_at' => now(),
        ]);
    }
}
