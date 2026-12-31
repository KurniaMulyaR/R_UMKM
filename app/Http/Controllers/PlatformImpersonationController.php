<?php

namespace App\Http\Controllers;

use App\Support\SupportAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class PlatformImpersonationController extends Controller
{
    public function start(Request $request, string $tenantId): RedirectResponse
    {
        $data = $request->validate(['ticket_id' => ['required', 'uuid'], 'reason' => ['required', 'string', 'min:10', 'max:300']]);
        $error = SupportAccess::start($request, $tenantId, $data['ticket_id'], $data['reason']);
        if ($error !== null) {
            return back()->withErrors(['impersonate' => $error]);
        }

        return redirect()->route('dashboard');
    }

    public function stop(Request $request): RedirectResponse
    {
        $tenantId = SupportAccess::end($request);

        return redirect($tenantId ? route('platform.tenants.show', $tenantId) : route('login'))->with('success', 'Sesi masuk sebagai toko diakhiri.');
    }
}
