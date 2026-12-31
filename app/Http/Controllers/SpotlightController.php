<?php

namespace App\Http\Controllers;

use App\Support\Spotlight;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

/** Sisi toko: izin ikut sorotan (opt-in terpisah), undangan campaign, dan keberatan atas penilaian. */
class SpotlightController extends Controller
{
    public function index(Request $request): View
    {
        $tenant = $request->attributes->get('tenant');
        $consent = DB::table('spotlight_consents')->where('tenant_id', $tenant->id)->first();
        $entries = DB::table('spotlight_entries')->join('spotlight_campaigns', 'spotlight_campaigns.id', '=', 'spotlight_entries.campaign_id')->where('spotlight_entries.tenant_id', $tenant->id)
            ->orderByDesc('spotlight_entries.created_at')->get(['spotlight_entries.*', 'spotlight_campaigns.title', 'spotlight_campaigns.theme', 'spotlight_campaigns.status as campaign_status']);
        $assessment = DB::table('spotlight_assessments')->where('tenant_id', $tenant->id)->orderByDesc('period')->first();

        return view('spotlight.index', [
            'consent' => $consent, 'active' => $consent && $consent->withdrawn_at === null, 'entries' => $entries, 'assessment' => $assessment, 'sizeClasses' => Spotlight::SIZE_CLASSES,
            'consentText' => Spotlight::CONSENT_TEXT, 'objections' => DB::table('spotlight_objections')->where('tenant_id', $tenant->id)->orderByDesc('created_at')->limit(10)->get(),
            'badge' => Spotlight::hasBadge($tenant->id), 'flagLabels' => self::FLAG_LABELS, 'rewards' => DB::table('spotlight_rewards')->where('tenant_id', $tenant->id)->where('status', '!=', 'cancelled')->orderByDesc('created_at')->get()->groupBy('entry_id'),
        ]);
    }

    public const FLAG_LABELS = [
        'void_berlebihan' => 'Terlalu banyak transaksi dibatalkan', 'lonjakan_tidak_wajar' => 'Lonjakan omzet tidak wajar', 'pembelian_ke_diri_sendiri' => 'Transaksi atas nama pemilik atau staf',
        'transaksi_berulang_identik' => 'Transaksi identik berulang',
    ];

    public function consent(Request $request): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $data = $request->validate([
            'agree' => ['accepted'], 'allow_name' => ['nullable', 'boolean'], 'allow_story' => ['nullable', 'boolean'], 'allow_growth' => ['nullable', 'boolean'], 'story' => ['nullable', 'string', 'max:600'],
        ], ['agree.accepted' => 'Centang pernyataan izin untuk ikut sorotan. Izin ini terpisah dari syarat dan ketentuan.']);
        $values = [
            'granted_by_user_id' => auth()->id(), 'version' => Spotlight::CONSENT_VERSION, 'allow_name' => $request->boolean('allow_name'), 'allow_story' => $request->boolean('allow_story'),
            'allow_growth' => $request->boolean('allow_growth'), 'story' => trim((string) ($data['story'] ?? '')), 'granted_at' => now(), 'withdrawn_at' => null, 'updated_at' => now(),
        ];
        if (DB::table('spotlight_consents')->where('tenant_id', $tenant->id)->exists()) {
            DB::table('spotlight_consents')->where('tenant_id', $tenant->id)->update($values);
        } else {
            DB::table('spotlight_consents')->insert($values + ['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'created_at' => now()]);
        }
        $this->audit($request, $tenant->id, 'spotlight.consent_granted', ['version' => Spotlight::CONSENT_VERSION, 'allow_name' => $values['allow_name'], 'allow_story' => $values['allow_story'], 'allow_growth' => $values['allow_growth']]);

        return back()->with('success', 'Izin tersimpan. Toko Anda ikut dinilai bulan berikutnya.');
    }

    public function withdraw(Request $request): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        DB::transaction(function () use ($tenant): void {
            DB::table('spotlight_consents')->where('tenant_id', $tenant->id)->update(['withdrawn_at' => now(), 'updated_at' => now()]);
            DB::table('spotlight_entries')->where('tenant_id', $tenant->id)->whereIn('status', ['invited', 'approved', 'published'])->update(['status' => 'withdrawn', 'responded_at' => now(), 'updated_at' => now()]);
        });
        $this->audit($request, $tenant->id, 'spotlight.consent_withdrawn', []);

        return back()->with('success', 'Izin ditarik. Materi Anda diturunkan dari halaman Toko Pilihan.');
    }

    public function respond(Request $request, string $entryId): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $data = $request->validate(['decision' => ['required', 'in:approve,decline']]);
        $entry = DB::table('spotlight_entries')->where('tenant_id', $tenant->id)->where('id', $entryId)->where('status', 'invited')->first();
        abort_unless($entry, 404);
        abort_unless(Spotlight::consent($tenant->id) !== null, 403, 'Izin sorotan sudah ditarik.');
        DB::table('spotlight_entries')->where('id', $entryId)->update(['status' => $data['decision'] === 'approve' ? 'approved' : 'declined', 'responded_at' => now(), 'updated_at' => now()]);
        $this->audit($request, $tenant->id, 'spotlight.entry_'.$data['decision'], ['entry_id' => $entryId]);

        return back()->with('success', $data['decision'] === 'approve' ? 'Materi disetujui. Terbit saat campaign diterbitkan.' : 'Undangan ditolak.');
    }

    public function objection(Request $request): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $data = $request->validate(['message' => ['required', 'string', 'min:10', 'max:1000']]);
        $assessment = DB::table('spotlight_assessments')->where('tenant_id', $tenant->id)->orderByDesc('period')->first();
        abort_unless($assessment, 404);
        $result = Spotlight::reassess($assessment);
        DB::table('spotlight_objections')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'assessment_id' => $assessment->id, 'message' => $data['message'], 'recheck_result' => $result, 'rechecked_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        return back()->with('success', 'Keberatan terkirim. '.$result.' Tim R Tech tetap akan menjawab.');
    }

    public function publicPage(): View
    {
        $entries = DB::table('spotlight_entries')->join('spotlight_campaigns', 'spotlight_campaigns.id', '=', 'spotlight_entries.campaign_id')
            ->join('tenants', 'tenants.id', '=', 'spotlight_entries.tenant_id')->join('spotlight_consents', 'spotlight_consents.tenant_id', '=', 'spotlight_entries.tenant_id')
            ->where('spotlight_entries.status', 'published')->where('spotlight_campaigns.status', 'published')->whereNull('spotlight_consents.withdrawn_at')->where('spotlight_consents.allow_name', true)
            ->whereNull('tenants.deleted_at')->orderByDesc('spotlight_campaigns.published_at')->limit(60)
            ->get(['spotlight_entries.caption', 'spotlight_campaigns.theme', 'spotlight_campaigns.published_at', 'tenants.name', 'tenants.slug', 'tenants.settings', 'tenants.business_type']);
        $entries->each(function ($e) {
            $settings = json_decode((string) $e->settings, true) ?: [];
            $e->has_catalog = (bool) ($settings['catalog_enabled'] ?? false);
        });

        return view('spotlight.public', ['entries' => $entries]);
    }

    /** Poster siap cetak dari materi yang sudah disetujui toko. */
    public function poster(Request $request, string $entryId): View
    {
        $tenant = $request->attributes->get('tenant');
        $entry = DB::table('spotlight_entries')->where('id', $entryId)->where('tenant_id', $tenant->id)->whereIn('status', ['approved', 'published'])->first();
        abort_unless($entry && Spotlight::consent($tenant->id) !== null, 404);

        return view('spotlight.poster', Spotlight::posterData($entry, $tenant->name));
    }

    /** @param array<string, mixed> $after */
    private function audit(Request $request, string $tenantId, string $action, array $after): void
    {
        DB::table('audit_logs')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'outlet_id' => $request->attributes->get('outlet')->id ?? null, 'actor_user_id' => auth()->id(), 'action' => $action,
            'subject_type' => 'tenant', 'subject_id' => $tenantId, 'before' => json_encode([]), 'after' => json_encode($after), 'ip_address' => $request->ip(), 'occurred_at' => now(),
        ]);
    }
}
