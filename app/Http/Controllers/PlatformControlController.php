<?php

namespace App\Http\Controllers;

use App\Support\Features;
use App\Support\PlatformAnalytics;
use App\Support\PlatformRoles;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

/** Panel master v1.1 sampai v1.2: analitik agregat, kesehatan toko, kontrol fitur, pengumuman, log keamanan dan aktivitas, serta tim panel. */
class PlatformControlController extends Controller
{
    public function analytics(): View
    {
        return view('platform.analytics', ['data' => Cache::remember('platform.analytics.v1', 600, fn () => PlatformAnalytics::overview()), 'plans' => PlatformController::PLANS]);
    }

    public function health(): View
    {
        $rows = collect(PlatformAnalytics::health());

        return view('platform.health', ['rows' => $rows, 'atRisk' => $rows->where('at_risk', true)->values()]);
    }

    public function security(Request $request): View
    {
        $event = (string) $request->query('event', '');
        $events = DB::table('security_events')->when($event !== '', fn ($q) => $q->where('event', $event))->orderByDesc('occurred_at')->limit(200)->get();
        $suspicious = DB::table('security_events')->where('event', 'login_failed')->where('occurred_at', '>=', now()->subMinutes(15))->groupBy('identity')->havingRaw('count(*) >= 5')
            ->selectRaw('identity, count(*) as total, max(ip_address) as ip')->get();

        return view('platform.security', ['events' => $events, 'suspicious' => $suspicious, 'event' => $event]);
    }

    /** Log aktivitas toko: hanya metadata (aksi, toko, pelaku, waktu), tanpa isi sebelum/sesudah. */
    public function activity(Request $request): View
    {
        $filter = trim((string) $request->query('q', ''));
        $logs = DB::table('audit_logs')->leftJoin('users', 'users.id', '=', 'audit_logs.actor_user_id')->leftJoin('tenants', 'tenants.id', '=', 'audit_logs.tenant_id')
            ->where('audit_logs.action', 'not like', 'platform.%')->when($filter !== '', fn ($q) => $q->where('audit_logs.action', 'like', '%'.addcslashes($filter, '%_\\').'%'))
            ->orderByDesc('audit_logs.occurred_at')->limit(200)->get(['audit_logs.action', 'audit_logs.occurred_at', 'audit_logs.ip_address', 'users.name as actor', 'tenants.name as tenant']);

        return view('platform.activity', ['logs' => $logs, 'filter' => $filter]);
    }

    public function staff(): View
    {
        return view('platform.staff', ['admins' => DB::table('users')->where('is_platform_admin', true)->orderBy('name')->get(['id', 'name', 'email', 'phone', 'status', 'platform_role', 'two_factor_confirmed_at']), 'roles' => PlatformRoles::ROLES, 'areas' => PlatformRoles::AREAS]);
    }

    public function setRole(Request $request, string $id): RedirectResponse
    {
        $data = $request->validate(['platform_role' => ['required', 'in:'.implode(',', array_keys(PlatformRoles::ROLES))]]);
        $user = DB::table('users')->where('id', $id)->where('is_platform_admin', true)->first();
        abort_unless($user, 404);
        if ($id === auth()->id() && $data['platform_role'] !== 'super_admin') {
            return back()->withErrors(['platform_role' => 'Anda tidak bisa menurunkan peran sendiri.']);
        }
        DB::table('users')->where('id', $id)->update(['platform_role' => $data['platform_role'], 'updated_at' => now()]);
        $this->audit($request, null, 'platform.role_changed', ['user' => $user->name, 'role' => $data['platform_role']], 'Ubah peran panel');

        return back()->with('success', 'Peran diperbarui.');
    }

    public function resetTwoFactor(Request $request, string $id): RedirectResponse
    {
        $user = DB::table('users')->where('id', $id)->where('is_platform_admin', true)->first();
        abort_unless($user, 404);
        DB::table('users')->where('id', $id)->update(['two_factor_secret' => null, 'two_factor_confirmed_at' => null, 'two_factor_recovery_codes' => null, 'updated_at' => now()]);
        $this->audit($request, null, 'platform.2fa_reset', ['user' => $user->name], 'Reset 2FA');

        return back()->with('success', '2FA direset. Pengguna harus mengaturnya lagi saat masuk.');
    }

    public function updateFlags(Request $request, string $tenantId): RedirectResponse
    {
        abort_unless(DB::table('tenants')->where('id', $tenantId)->whereNull('deleted_at')->exists(), 404);
        $data = $request->validate(['enabled' => ['nullable', 'array'], 'enabled.*' => ['in:'.implode(',', array_keys(Features::KEYS))], 'reason' => ['required', 'string', 'min:5', 'max:300']]);
        $enabled = $data['enabled'] ?? [];
        $before = Features::disabledFor($tenantId);
        DB::transaction(function () use ($tenantId, $enabled, $data): void {
            foreach (array_keys(Features::KEYS) as $key) {
                $on = in_array($key, $enabled, true);
                if ($on) {
                    DB::table('tenant_feature_flags')->where('tenant_id', $tenantId)->where('feature', $key)->delete();
                } else {
                    $values = ['enabled' => false, 'reason' => $data['reason'], 'set_by_user_id' => auth()->id(), 'updated_at' => now()];
                    if (DB::table('tenant_feature_flags')->where('tenant_id', $tenantId)->where('feature', $key)->exists()) {
                        DB::table('tenant_feature_flags')->where('tenant_id', $tenantId)->where('feature', $key)->update($values);
                    } else {
                        DB::table('tenant_feature_flags')->insert($values + ['id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'feature' => $key, 'created_at' => now()]);
                    }
                }
            }
        });
        $this->audit($request, $tenantId, 'platform.features_changed', ['disabled_before' => $before, 'disabled_after' => Features::disabledFor($tenantId)], $data['reason']);

        return back()->with('success', 'Fitur toko diperbarui.');
    }

    public function storeNotice(Request $request): RedirectResponse
    {
        $data = $request->validate(['tenant_id' => ['nullable', 'uuid'], 'title' => ['required', 'string', 'max:120'], 'body' => ['required', 'string', 'max:1000'], 'days' => ['required', 'integer', 'between:1,60']]);
        if (! empty($data['tenant_id'])) {
            abort_unless(DB::table('tenants')->where('id', $data['tenant_id'])->exists(), 404);
        }
        DB::table('tenant_notices')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $data['tenant_id'] ?: null, 'title' => $data['title'], 'body' => $data['body'], 'expires_at' => now()->addDays((int) $data['days']),
            'created_by_user_id' => auth()->id(), 'created_at' => now(), 'updated_at' => now()]);
        $this->audit($request, $data['tenant_id'] ?: null, 'platform.notice_sent', ['title' => $data['title'], 'target' => $data['tenant_id'] ?: 'semua toko'], 'Kirim pengumuman');

        return back()->with('success', 'Pengumuman dikirim ke '.(! empty($data['tenant_id']) ? 'toko ini' : 'semua toko').'.');
    }

    /** @param array<string, mixed> $after */
    private function audit(Request $request, ?string $tenantId, string $action, array $after, string $reason): void
    {
        DB::table('audit_logs')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'actor_user_id' => auth()->id(), 'action' => $action, 'subject_type' => 'tenant', 'subject_id' => $tenantId,
            'before' => json_encode([]), 'after' => json_encode($after + ['reason' => $reason]), 'ip_address' => $request->ip(), 'occurred_at' => now()]);
    }
}
