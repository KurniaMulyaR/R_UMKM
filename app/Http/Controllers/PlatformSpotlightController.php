<?php

namespace App\Http\Controllers;

use App\Support\SiteBuilder;
use App\Support\Spotlight;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

/** Sisi R Tech: penilaian, tinjauan manual, keberatan, dan pembuat campaign. Keputusan akhir ada pada tim R Tech. */
class PlatformSpotlightController extends Controller
{
    public function index(Request $request): View
    {
        $period = preg_match('/^\d{4}-\d{2}$/', (string) $request->query('period')) ? (string) $request->query('period') : Spotlight::defaultPeriod();
        $assessments = DB::table('spotlight_assessments')->join('tenants', 'tenants.id', '=', 'spotlight_assessments.tenant_id')->where('period', $period)
            ->orderBy('niche')->orderBy('size_class')->orderBy('rank_in_group')->get(['spotlight_assessments.*', 'tenants.name as tenant_name']);

        return view('platform.spotlight', [
            'period' => $period, 'assessments' => $assessments, 'consentCount' => DB::table('spotlight_consents')->whereNull('withdrawn_at')->count(),
            'objections' => DB::table('spotlight_objections')->join('tenants', 'tenants.id', '=', 'spotlight_objections.tenant_id')->where('spotlight_objections.status', 'open')->get(['spotlight_objections.*', 'tenants.name as tenant_name']),
            'campaigns' => DB::table('spotlight_campaigns')->orderByDesc('created_at')->limit(20)->get(), 'sizeClasses' => Spotlight::SIZE_CLASSES, 'niches' => SiteBuilder::TEMPLATES, 'flagLabels' => SpotlightController::FLAG_LABELS,
        ]);
    }

    public function run(Request $request): RedirectResponse
    {
        $data = $request->validate(['period' => ['required', 'regex:/^\d{4}-\d{2}$/']]);
        $count = Spotlight::run($data['period']);

        return redirect()->route('platform.spotlight', ['period' => $data['period']])->with('success', $count.' toko dinilai untuk periode '.$data['period'].'.');
    }

    public function review(Request $request, string $id): RedirectResponse
    {
        $data = $request->validate(['decision' => ['required', 'in:approved,rejected'], 'note' => ['required', 'string', 'min:5', 'max:500']]);
        $assessment = DB::table('spotlight_assessments')->where('id', $id)->whereIn('status', ['flagged', 'candidate', 'approved', 'rejected'])->first();
        abort_unless($assessment, 404);
        DB::table('spotlight_assessments')->where('id', $id)->update(['status' => $data['decision'], 'review_note' => $data['note'], 'reviewed_by_user_id' => auth()->id(), 'reviewed_at' => now(), 'updated_at' => now()]);
        Spotlight::rank($assessment->period);

        return back()->with('success', 'Hasil tinjauan disimpan.');
    }

    public function objection(Request $request, string $id): RedirectResponse
    {
        $data = $request->validate(['response' => ['required', 'string', 'min:5', 'max:1000']]);
        abort_unless(DB::table('spotlight_objections')->where('id', $id)->update(['status' => 'resolved', 'response' => $data['response'], 'responded_at' => now(), 'updated_at' => now()]) > 0, 404);

        return back()->with('success', 'Jawaban terkirim.');
    }

    public function storeCampaign(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:120'], 'theme' => ['required', 'string', 'max:120'], 'period' => ['required', 'regex:/^\d{4}-\d{2}$/'], 'channel' => ['nullable', 'string', 'max:160'],
            'assessments' => ['required', 'array', 'min:1', 'max:30'], 'assessments.*' => ['uuid'],
        ]);
        $id = (string) Str::uuid();
        $invited = 0;
        DB::transaction(function () use ($data, $id, &$invited): void {
            DB::table('spotlight_campaigns')->insert(['id' => $id, 'title' => $data['title'], 'theme' => $data['theme'], 'period' => $data['period'], 'channel' => $data['channel'] ?? null, 'created_by_user_id' => auth()->id(), 'created_at' => now(), 'updated_at' => now()]);
            foreach ($data['assessments'] as $assessmentId) {
                $assessment = DB::table('spotlight_assessments')->where('id', $assessmentId)->whereIn('status', ['candidate', 'approved'])->first();
                $tenant = $assessment ? DB::table('tenants')->where('id', $assessment->tenant_id)->first() : null;
                $consent = $tenant ? Spotlight::consent($tenant->id) : null;
                if (! $consent || ! $consent->allow_name) {
                    continue;
                }
                $material = Spotlight::material($tenant, $consent, $assessment, $data['theme']);
                DB::table('spotlight_entries')->insert(['id' => (string) Str::uuid(), 'campaign_id' => $id, 'tenant_id' => $tenant->id, 'assessment_id' => $assessment->id, 'caption' => $material['caption'],
                    'shows_growth' => $material['shows_growth'], 'created_at' => now(), 'updated_at' => now()]);
                $invited++;
            }
        });

        return redirect()->route('platform.spotlight.campaign', $id)->with('success', $invited.' toko diundang. Mereka perlu menyetujui materi sebelum terbit.');
    }

    public function campaign(string $id): View
    {
        $campaign = DB::table('spotlight_campaigns')->where('id', $id)->first();
        abort_unless($campaign, 404);
        $entries = DB::table('spotlight_entries')->join('tenants', 'tenants.id', '=', 'spotlight_entries.tenant_id')->where('campaign_id', $id)->orderBy('tenants.name')->get(['spotlight_entries.*', 'tenants.name as tenant_name']);

        return view('platform.spotlight-campaign', ['campaign' => $campaign, 'entries' => $entries]);
    }

    /** Hanya materi yang disetujui toko dan izinnya masih aktif yang terbit. */
    public function publish(string $id): RedirectResponse
    {
        $campaign = DB::table('spotlight_campaigns')->where('id', $id)->whereIn('status', ['draft', 'published'])->first();
        abort_unless($campaign, 404);
        $published = 0;
        DB::transaction(function () use ($id, $campaign, &$published): void {
            foreach (DB::table('spotlight_entries')->where('campaign_id', $id)->where('status', 'approved')->get() as $entry) {
                if (Spotlight::consent($entry->tenant_id)) {
                    DB::table('spotlight_entries')->where('id', $entry->id)->update(['status' => 'published', 'updated_at' => now()]);
                    $published++;
                }
            }
            DB::table('spotlight_campaigns')->where('id', $id)->update(['status' => 'published', 'published_at' => $campaign->published_at ?? now(), 'updated_at' => now()]);
        });

        return back()->with('success', $published.' toko diterbitkan di halaman Toko Pilihan.');
    }

    public function close(string $id): RedirectResponse
    {
        abort_unless(DB::table('spotlight_campaigns')->where('id', $id)->update(['status' => 'closed', 'updated_at' => now()]) > 0, 404);

        return back()->with('success', 'Campaign ditutup.');
    }
}
