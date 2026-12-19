<?php

namespace App\Http\Controllers;

use App\Support\ApiTokens;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

class ApiTokenController extends Controller
{
    public function index(Request $request): View
    {
        $tenant = $request->attributes->get('tenant');
        $tokens = DB::table('api_tokens')->join('users', 'users.id', '=', 'api_tokens.user_id')->where('api_tokens.tenant_id', $tenant->id)
            ->orderByDesc('api_tokens.created_at')->get(['api_tokens.*', 'users.name as user_name']);

        return view('api-tokens.index', ['tokens' => $tokens, 'baseUrl' => url('/api/v1'), 'specUrl' => route('api.openapi')]);
    }

    public function store(Request $request): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'], 'scope' => ['required', 'in:read,write'],
            'rate_limit_per_minute' => ['required', 'integer', 'min:10', 'max:600'], 'expires_in_days' => ['nullable', 'integer', 'min:1', 'max:730'],
        ]);
        $created = ApiTokens::create($tenant->id, (string) auth()->id(), $outlet->id, $data['name'], $data['scope'], (int) $data['rate_limit_per_minute'], isset($data['expires_in_days']) ? (int) $data['expires_in_days'] : null);
        $this->audit($request, 'api_token.created', $created['id'], ['name' => $data['name'], 'scope' => $data['scope']]);

        return redirect()->route('api-tokens.index')->with('new_token', $created['token'])->with('success', 'Token dibuat. Salin sekarang, token tidak akan ditampilkan lagi.');
    }

    public function revoke(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $token = DB::table('api_tokens')->where('tenant_id', $tenant->id)->where('id', $id)->first();
        abort_unless($token, 404);
        if (! $token->revoked_at) {
            DB::table('api_tokens')->where('id', $id)->update(['revoked_at' => now(), 'updated_at' => now()]);
            $this->audit($request, 'api_token.revoked', $id, ['name' => $token->name]);
        }

        return redirect()->route('api-tokens.index')->with('success', 'Token dicabut dan langsung ditolak.');
    }

    /** @param array<string, mixed> $after */
    private function audit(Request $request, string $action, string $subjectId, array $after): void
    {
        DB::table('audit_logs')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $request->attributes->get('tenant')->id, 'outlet_id' => $request->attributes->get('outlet')->id,
            'actor_user_id' => auth()->id(), 'action' => $action, 'subject_type' => 'api_token', 'subject_id' => $subjectId,
            'after' => json_encode($after), 'ip_address' => $request->ip(), 'occurred_at' => now(),
        ]);
    }
}
