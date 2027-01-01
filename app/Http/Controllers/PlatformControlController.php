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
        $tenantId = $data['tenant_id'] ?? null;
        if ($tenantId !== null) {
            abort_unless(DB::table('tenants')->where('id', $tenantId)->exists(), 404);
        }
        DB::table('tenant_notices')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'title' => $data['title'], 'body' => $data['body'], 'expires_at' => now()->addDays((int) $data['days']),
            'created_by_user_id' => auth()->id(), 'created_at' => now(), 'updated_at' => now()]);
        $this->audit($request, $tenantId, 'platform.notice_sent', ['title' => $data['title'], 'target' => $tenantId ?: 'semua toko'], 'Kirim pengumuman');

        return back()->with('success', 'Pengumuman dikirim ke '.($tenantId !== null ? 'toko ini' : 'semua toko').'.');
    }

    /** @param array<string, mixed> $after */
    private function audit(Request $request, ?string $tenantId, string $action, array $after, string $reason): void
    {
        DB::table('audit_logs')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'actor_user_id' => auth()->id(), 'action' => $action, 'subject_type' => 'tenant', 'subject_id' => $tenantId,
            'before' => json_encode([]), 'after' => json_encode($after + ['reason' => $reason]), 'ip_address' => $request->ip(), 'occurred_at' => now()]);

        \App\Support\PlatformAudit::record($action, $tenantId, ['reason' => $reason]);
    }

    public function alerts(): View
    {
        return view('platform.alerts', ['alerts' => DB::table('platform_alerts')->leftJoin('tenants', 'tenants.id', '=', 'platform_alerts.tenant_id')->whereNull('platform_alerts.resolved_at')
            ->orderByRaw("case platform_alerts.severity when 'danger' then 0 else 1 end")->orderByDesc('platform_alerts.created_at')->limit(200)->get(['platform_alerts.*', 'tenants.name as tenant_name'])]);
    }

    /** Pemakaian AI dan WhatsApp keluar per toko bulan ini; biaya hanya muncul bila harga satuan diisi di konfigurasi. */
    public function usage(): View
    {
        $start = now()->startOfMonth();
        $ai = DB::table('ai_requests')->where('created_at', '>=', $start)->where('status', 'ok')->groupBy('tenant_id')->selectRaw('tenant_id, count(*) as requests, sum(input_tokens) as input_tokens, sum(output_tokens) as output_tokens')->get()->keyBy('tenant_id');
        $wa = DB::table('inbox_messages')->where('direction', 'out')->where('created_at', '>=', $start)->groupBy('tenant_id')->selectRaw('tenant_id, count(*) as total')->get()->keyBy('tenant_id');
        $priceIn = (float) config('rkasir.ai_price_per_million_input_idr');
        $priceOut = (float) config('rkasir.ai_price_per_million_output_idr');
        $priceWa = (float) config('rkasir.wa_price_per_message_idr');
        $rows = DB::table('tenants')->whereNull('deleted_at')->get(['id', 'name', 'plan'])->map(function ($tenant) use ($ai, $wa, $priceIn, $priceOut, $priceWa) {
            $a = $ai[$tenant->id] ?? null;
            $w = (int) ($wa[$tenant->id]->total ?? 0);

            return (object) ['name' => $tenant->name, 'plan' => $tenant->plan, 'ai_requests' => (int) ($a->requests ?? 0), 'input_tokens' => (int) ($a->input_tokens ?? 0), 'output_tokens' => (int) ($a->output_tokens ?? 0), 'wa' => $w,
                'ai_cost' => (($a->input_tokens ?? 0) * $priceIn + ($a->output_tokens ?? 0) * $priceOut) / 1000000, 'wa_cost' => $w * $priceWa];
        })->filter(fn ($r) => $r->ai_requests > 0 || $r->wa > 0)->sortByDesc(fn ($r) => $r->ai_cost + $r->wa_cost + $r->ai_requests)->values();

        return view('platform.usage', ['rows' => $rows, 'priced' => $priceIn + $priceOut + $priceWa > 0]);
    }

    public function auditChain(): View
    {
        return view('platform.audit-chain', ['check' => \App\Support\PlatformAudit::verify(), 'rows' => DB::table('platform_audit_chain')->leftJoin('users', 'users.id', '=', 'platform_audit_chain.actor_user_id')->leftJoin('tenants', 'tenants.id', '=', 'platform_audit_chain.tenant_id')
            ->orderByDesc('platform_audit_chain.id')->limit(200)->get(['platform_audit_chain.*', 'users.name as actor', 'tenants.name as tenant'])]);
    }

    /** Log integrasi 7 hari terakhir: ringkasan per penyedia dan daftar panggilan terbaru (hanya metadata). */
    public function integrations(Request $request): View
    {
        $provider = (string) $request->query('provider', '');
        $onlyFailed = $request->boolean('failed');
        $since = now()->subDays(7);
        $summary = DB::table('integration_logs')->where('created_at', '>=', now()->subDay())->groupBy('provider', 'direction')
            ->selectRaw('provider, direction, count(*) as total, sum(case when ok then 0 else 1 end) as failed, avg(duration_ms) as avg_ms')->get();
        $logs = DB::table('integration_logs')->leftJoin('tenants', 'tenants.id', '=', 'integration_logs.tenant_id')->where('integration_logs.created_at', '>=', $since)
            ->when(isset(\App\Support\IntegrationLog::PROVIDERS[$provider]), fn ($q) => $q->where('integration_logs.provider', $provider))->when($onlyFailed, fn ($q) => $q->where('integration_logs.ok', false))
            ->orderByDesc('integration_logs.created_at')->limit(200)->get(['integration_logs.*', 'tenants.name as tenant_name']);

        return view('platform.integrations', ['summary' => $summary, 'logs' => $logs, 'provider' => $provider, 'onlyFailed' => $onlyFailed, 'providers' => \App\Support\IntegrationLog::PROVIDERS]);
    }

    /** Sebaran toko per provinsi (agregat). Toko tanpa provinsi dihitung terpisah; peta bergambar belum ada karena belum ada data geometri. */
    public function regions(): View
    {
        $rows = DB::table('tenants')->whereNull('deleted_at')->whereNotNull('province')->groupBy('province')->selectRaw('province, count(*) as total, sum(case when plan != \'free\' then 1 else 0 end) as paid')->orderByDesc('total')->get();

        return view('platform.regions', ['rows' => $rows, 'unset' => DB::table('tenants')->whereNull('deleted_at')->whereNull('province')->count(), 'max' => max(1, (int) $rows->max('total'))]);
    }

    /** Ekspor log terbatas ke CSV: jenis tertentu, paling lama 90 hari, paling banyak 5.000 baris; tiap ekspor tercatat di rantai audit. */
    public function exportLogs(Request $request): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        $data = $request->validate(['type' => ['required', 'in:audit,integration,security'], 'days' => ['required', 'integer', 'min:1', 'max:90']]);
        $since = now()->subDays((int) $data['days']);
        [$table, $timeColumn, $columns] = match ($data['type']) {
            'audit' => ['platform_audit_chain', 'occurred_at', ['id', 'occurred_at', 'action', 'tenant_id', 'actor_user_id', 'detail']],
            'integration' => ['integration_logs', 'created_at', ['created_at', 'provider', 'direction', 'endpoint', 'status_code', 'ok', 'duration_ms', 'error', 'tenant_id']],
            default => ['security_events', 'occurred_at', ['occurred_at', 'event', 'ip_address']],
        };
        \App\Support\PlatformAudit::record('platform.logs_exported', null, ['type' => $data['type'], 'days' => (int) $data['days']]);

        return response()->streamDownload(function () use ($table, $timeColumn, $columns, $since): void {
            $out = fopen('php://output', 'w');
            fputcsv($out, $columns);
            foreach (DB::table($table)->where($timeColumn, '>=', $since)->orderBy($timeColumn)->limit(5000)->cursor() as $row) {
                $line = [];
                foreach ($columns as $column) {
                    $value = (string) ($row->{$column} ?? '');
                    $line[] = preg_match('/^[=+\-@\t\r]/', $value) ? "'".$value : $value;
                }
                fputcsv($out, $line);
            }
            fclose($out);
        }, 'log-'.$data['type'].'-'.now()->format('Ymd').'.csv', ['Content-Type' => 'text/csv']);
    }
}
