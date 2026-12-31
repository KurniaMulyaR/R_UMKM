<?php

namespace App\Http\Controllers;

use App\Support\SupportAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

/** Sisi toko: pemilik memberi dan mencabut izin akses dukungan, serta melihat siapa yang pernah masuk. */
class SupportAccessController extends Controller
{
    public function index(Request $request): View
    {
        $tenant = $request->attributes->get('tenant');

        return view('support-access.index', ['grant' => SupportAccess::activeGrant($tenant->id), 'sessions' => DB::table('impersonation_sessions')->leftJoin('users', 'users.id', '=', 'impersonation_sessions.admin_user_id')
            ->where('impersonation_sessions.tenant_id', $tenant->id)->orderByDesc('impersonation_sessions.started_at')->limit(50)->get(['impersonation_sessions.*', 'users.name as admin_name'])]);
    }

    public function store(Request $request): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $data = $request->validate(['hours' => ['required', 'integer', 'min:1', 'max:72']]);
        DB::table('support_access_grants')->where('tenant_id', $tenant->id)->whereNull('revoked_at')->update(['revoked_at' => now(), 'updated_at' => now()]);
        DB::table('support_access_grants')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'granted_by_user_id' => auth()->id(), 'expires_at' => now()->addHours((int) $data['hours']), 'created_at' => now(), 'updated_at' => now()]);
        SupportAccess::log($tenant->id, (string) auth()->id(), 'support_access.granted', $request->ip(), ['hours' => (int) $data['hours']]);

        return back()->with('success', 'Izin akses dukungan aktif selama '.$data['hours'].' jam.');
    }

    public function revoke(Request $request): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        DB::table('support_access_grants')->where('tenant_id', $tenant->id)->whereNull('revoked_at')->update(['revoked_at' => now(), 'updated_at' => now()]);
        SupportAccess::log($tenant->id, (string) auth()->id(), 'support_access.revoked', $request->ip(), []);

        return back()->with('success', 'Izin akses dukungan dicabut.');
    }
}
