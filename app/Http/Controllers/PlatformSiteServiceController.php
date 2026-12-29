<?php

namespace App\Http\Controllers;

use App\Support\CustomDomains;
use App\Support\SiteServices;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

class PlatformSiteServiceController extends Controller
{
    public function index(Request $request): View
    {
        $status = (string) $request->query('status', 'active');
        $items = DB::table('site_service_requests')->join('tenants', 'tenants.id', '=', 'site_service_requests.tenant_id')
            ->when($status === 'active', fn ($q) => $q->whereIn('site_service_requests.status', ['new', 'in_progress']))
            ->when(array_key_exists($status, SiteServices::STATUSES), fn ($q) => $q->where('site_service_requests.status', $status))
            ->select('site_service_requests.*', 'tenants.name as tenant_name')->orderByDesc('site_service_requests.created_at')->paginate(25)->withQueryString();

        return view('platform.site-services.index', ['items' => $items, 'status' => $status, 'types' => SiteServices::TYPES, 'statuses' => SiteServices::STATUSES]);
    }

    public const ABUSE_STATUSES = ['new' => 'Baru', 'reviewed' => 'Ditinjau', 'actioned' => 'Ditindak', 'dismissed' => 'Tidak berlanjut'];

    public function abuse(Request $request): View
    {
        $status = (string) $request->query('status', 'new');
        $items = DB::table('site_abuse_reports')->join('tenants', 'tenants.id', '=', 'site_abuse_reports.tenant_id')
            ->when(array_key_exists($status, self::ABUSE_STATUSES), fn ($q) => $q->where('site_abuse_reports.status', $status))
            ->select('site_abuse_reports.*', 'tenants.name as tenant_name', 'tenants.slug as tenant_slug')->orderByDesc('site_abuse_reports.created_at')->paginate(25)->withQueryString();
        $repeat = DB::table('site_abuse_reports')->selectRaw('tenant_id, count(*) as total')->groupBy('tenant_id')->pluck('total', 'tenant_id');

        return view('platform.site-services.abuse', ['items' => $items, 'status' => $status, 'statuses' => self::ABUSE_STATUSES, 'reasons' => PublicCatalogController::REPORT_REASONS, 'repeat' => $repeat]);
    }

    public function abuseUpdate(Request $request, string $id): RedirectResponse
    {
        $report = DB::table('site_abuse_reports')->where('id', $id)->first();
        abort_unless($report !== null, 404);
        $data = $request->validate(['status' => ['required', 'in:'.implode(',', array_keys(self::ABUSE_STATUSES))], 'admin_note' => ['nullable', 'string', 'max:1000']]);
        DB::table('site_abuse_reports')->where('id', $id)->update(['status' => $data['status'], 'admin_note' => $data['admin_note'] ?? null, 'handled_at' => $data['status'] === 'new' ? null : now(), 'updated_at' => now()]);
        DB::table('audit_logs')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $report->tenant_id, 'actor_user_id' => auth()->id(), 'action' => 'platform.abuse_report_handled', 'subject_type' => 'tenant', 'subject_id' => $report->tenant_id,
            'before' => json_encode(['status' => $report->status]), 'after' => json_encode(['status' => $data['status'], 'reason' => $report->reason]), 'ip_address' => $request->ip(), 'occurred_at' => now()]);

        return back()->with('success', 'Laporan diperbarui. Untuk menonaktifkan toko, pakai tombol Suspend di halaman usaha.');
    }

    public function show(string $id): View
    {
        $item = DB::table('site_service_requests')->join('tenants', 'tenants.id', '=', 'site_service_requests.tenant_id')->where('site_service_requests.id', $id)
            ->select('site_service_requests.*', 'tenants.name as tenant_name')->first();
        abort_unless($item !== null, 404);

        return view('platform.site-services.show', ['item' => $item, 'payload' => (array) json_decode((string) $item->payload, true), 'identity' => SiteServices::identity($item),
            'types' => SiteServices::TYPES, 'statuses' => SiteServices::STATUSES]);
    }

    /** Saat selesai atau dibatalkan, identitas pemilik dihapus. Domain yang dibeli otomatis tercatat di toko beserta tanggal kedaluwarsanya. */
    public function update(Request $request, string $id): RedirectResponse
    {
        $item = DB::table('site_service_requests')->where('id', $id)->first();
        abort_unless($item !== null, 404);
        abort_if(in_array($item->status, ['done', 'cancelled'], true), 422, 'Permintaan sudah ditutup.');
        $data = $request->validate([
            'status' => ['required', 'in:'.implode(',', array_keys(SiteServices::STATUSES))], 'admin_note' => ['nullable', 'string', 'max:1000'],
            'quoted_price' => ['nullable', 'integer', 'min:0', 'max:999999999'], 'registrar' => ['nullable', 'string', 'max:60'], 'expires_on' => ['nullable', 'date'],
        ]);
        $closing = in_array($data['status'], ['done', 'cancelled'], true);
        DB::transaction(function () use ($item, $data, $closing, $id, $request): void {
            if ($data['status'] === 'done' && $item->type === 'domain_purchase') {
                $domain = (string) (json_decode((string) $item->payload, true)['domain'] ?? '');
                if ($domain !== '' && ! DB::table('custom_domains')->where('domain', $domain)->exists()) {
                    $newId = CustomDomains::create($item->tenant_id, $domain);
                    DB::table('custom_domains')->where('id', $newId)->update(['source' => 'purchased', 'registrar' => $data['registrar'] ?? null, 'expires_on' => $data['expires_on'] ?? null]);
                }
            }
            DB::table('site_service_requests')->where('id', $id)->update([
                'status' => $data['status'], 'admin_note' => $data['admin_note'] ?? null, 'quoted_price' => $data['quoted_price'] ?? $item->quoted_price,
                'identity_encrypted' => $closing ? null : $item->identity_encrypted, 'completed_at' => $closing ? now() : null, 'updated_at' => now(),
            ]);
            DB::table('audit_logs')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $item->tenant_id, 'actor_user_id' => auth()->id(), 'action' => 'platform.site_service_updated',
                'subject_type' => 'tenant', 'subject_id' => $item->tenant_id, 'before' => json_encode(['status' => $item->status]), 'after' => json_encode(['status' => $data['status'], 'type' => $item->type]),
                'ip_address' => $request->ip(), 'occurred_at' => now()]);
        });

        return redirect()->route('platform.tickets.site-services')->with('success', 'Permintaan diperbarui.');
    }
}
