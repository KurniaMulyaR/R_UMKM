<?php

namespace App\Http\Controllers;

use App\Mail\SpotlightNewsletterMail;
use App\Support\AdPlanner;
use App\Support\SiteBuilder;
use App\Support\SocialPlanner;
use App\Support\InboxNotifier;
use App\Support\Spotlight;
use App\Support\SpotlightAi;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Sisi R Tech: penilaian, tinjauan manual, keberatan, dan pembuat campaign. Keputusan akhir ada pada tim R Tech. */
class PlatformSpotlightController extends Controller
{
    public const REWARD_KINDS = ['subscription_discount' => 'Potongan langganan', 'domain_discount' => 'Potongan domain', 'free_promo' => 'Promosi gratis', 'business_access' => 'Akses fitur Bisnis'];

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
                $ai = SpotlightAi::generate($tenant, $material['caption'], $data['theme']);
                $caption = $ai ? $ai['caption']."\n\n#RKasir #UMKM #TokoPilihan" : $material['caption'];
                DB::table('spotlight_entries')->insert(['id' => (string) Str::uuid(), 'campaign_id' => $id, 'tenant_id' => $tenant->id, 'assessment_id' => $assessment->id, 'caption' => $caption,
                    'story_text' => $ai['story'] ?? null, 'poster_headline' => $ai['headline'] ?? null, 'material_source' => $ai ? 'ai' : 'template',
                    'shows_growth' => $material['shows_growth'], 'created_at' => now(), 'updated_at' => now()]);
                $invited++;
            }
        });

        foreach (DB::table('spotlight_entries')->where('campaign_id', $id)->whereNull('notified_at')->get() as $entry) {
            $setting = DB::table('whatsapp_settings')->where('tenant_id', $entry->tenant_id)->first();
            if ($setting) {
                InboxNotifier::communityActivity($setting, 'Tokomu diundang campaign Sorotan UMKM "'.$data['title'].'". Buka menu Sorotan UMKM di R Kasir untuk meninjau materi dan menyetujuinya.');
            }
            DB::table('spotlight_entries')->where('id', $entry->id)->update(['notified_at' => now()]);
        }

        return redirect()->route('platform.spotlight.campaign', $id)->with('success', $invited.' toko diundang. Mereka perlu menyetujui materi sebelum terbit.');
    }

    public function campaign(string $id): View
    {
        $campaign = DB::table('spotlight_campaigns')->where('id', $id)->first();
        abort_unless($campaign, 404);
        $entries = DB::table('spotlight_entries')->join('tenants', 'tenants.id', '=', 'spotlight_entries.tenant_id')->where('campaign_id', $id)->orderBy('tenants.name')->get(['spotlight_entries.*', 'tenants.name as tenant_name']);

        $rewards = DB::table('spotlight_rewards')->whereIn('entry_id', $entries->pluck('id'))->orderBy('created_at')->get()->groupBy('entry_id');

        return view('platform.spotlight-campaign', ['campaign' => $campaign, 'entries' => $entries, 'rewards' => $rewards, 'rewardKinds' => self::REWARD_KINDS,
            'rewardCost' => (float) DB::table('spotlight_rewards')->whereIn('entry_id', $entries->pluck('id'))->where('status', '!=', 'cancelled')->sum('cost_idr')]);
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

    /** Hadiah wajib mencantumkan biaya bagi R Tech dan hanya untuk toko yang entrinya disetujui atau terbit. */
    public function storeReward(Request $request, string $entryId): RedirectResponse
    {
        $data = $request->validate(['kind' => ['required', Rule::in(array_keys(self::REWARD_KINDS))], 'description' => ['required', 'string', 'min:5', 'max:200'], 'cost_idr' => ['required', 'numeric', 'min:0', 'max:100000000']]);
        $entry = DB::table('spotlight_entries')->where('id', $entryId)->whereIn('status', ['approved', 'published'])->first();
        abort_unless($entry, 404);
        DB::table('spotlight_rewards')->insert(['id' => (string) Str::uuid(), 'entry_id' => $entryId, 'tenant_id' => $entry->tenant_id, 'kind' => $data['kind'], 'description' => $data['description'], 'cost_idr' => $data['cost_idr'],
            'granted_by_user_id' => auth()->id(), 'created_at' => now(), 'updated_at' => now()]);

        return back()->with('success', 'Hadiah dicatat.');
    }

    public function updateReward(Request $request, string $rewardId): RedirectResponse
    {
        $data = $request->validate(['status' => ['required', 'in:redeemed,cancelled']]);
        abort_unless(DB::table('spotlight_rewards')->where('id', $rewardId)->where('status', 'granted')->update(['status' => $data['status'], 'updated_at' => now()]) > 0, 404);

        return back()->with('success', 'Status hadiah diperbarui.');
    }

    public function poster(string $entryId): View
    {
        $entry = DB::table('spotlight_entries')->where('id', $entryId)->whereNotIn('status', ['declined', 'withdrawn'])->first();
        abort_unless($entry, 404);

        return view('spotlight.poster', Spotlight::posterData($entry, (string) DB::table('tenants')->where('id', $entry->tenant_id)->value('name')));
    }

    /** Buletin: ringkasan toko yang terbit dikirim sebagai pengumuman komunitas, sekali per campaign. */
    public function announce(string $id): RedirectResponse
    {
        $campaign = DB::table('spotlight_campaigns')->where('id', $id)->where('status', 'published')->whereNull('announced_at')->first();
        abort_unless($campaign, 404);
        $entries = DB::table('spotlight_entries')->join('tenants', 'tenants.id', '=', 'spotlight_entries.tenant_id')->join('spotlight_consents', 'spotlight_consents.tenant_id', '=', 'spotlight_entries.tenant_id')
            ->where('spotlight_entries.campaign_id', $id)->where('spotlight_entries.status', 'published')->whereNull('spotlight_consents.withdrawn_at')->where('spotlight_consents.allow_name', true)->get(['tenants.name', 'spotlight_entries.story_text']);
        if ($entries->isEmpty()) {
            return back()->withErrors(['announce' => 'Belum ada toko terbit yang boleh disebut namanya.']);
        }
        $body = 'Selamat kepada toko pilihan periode '.$campaign->period.' ('.$campaign->theme."):

".$entries->map(fn ($e) => '- '.$e->name.($e->story_text ? ': '.Str::limit($e->story_text, 160, '…') : ''))->implode("
")
            ."

Kriteria penilaian: pertumbuhan, pelanggan berulang, konsistensi, dan kerapian data, per jenis usaha dan kelas ukuran. Ingin ikut? Aktifkan izin di menu Sorotan UMKM.";
        DB::transaction(function () use ($campaign, $body): void {
            DB::table('community_announcements')->insert(['id' => (string) Str::uuid(), 'kind' => 'announcement', 'title' => 'Toko Pilihan: '.$campaign->theme, 'body' => $body, 'is_published' => true, 'published_at' => now(),
                'created_by_user_id' => auth()->id(), 'created_at' => now(), 'updated_at' => now()]);
            DB::table('spotlight_campaigns')->where('id', $campaign->id)->update(['announced_at' => now(), 'updated_at' => now()]);
        });

        return back()->with('success', 'Buletin terkirim ke papan pengumuman komunitas.');
    }
    /** Toko terbit yang namanya boleh disebut, untuk buletin dan distribusi. */
    private function namedEntries(string $campaignId): \Illuminate\Support\Collection
    {
        return DB::table('spotlight_entries')->join('tenants', 'tenants.id', '=', 'spotlight_entries.tenant_id')->join('spotlight_consents', 'spotlight_consents.tenant_id', '=', 'spotlight_entries.tenant_id')
            ->where('spotlight_entries.campaign_id', $campaignId)->where('spotlight_entries.status', 'published')->whereNull('spotlight_consents.withdrawn_at')->where('spotlight_consents.allow_name', true)
            ->get(['spotlight_entries.id', 'spotlight_entries.caption', 'spotlight_entries.story_text', 'tenants.name']);
    }

    /** Buletin lewat email dan WhatsApp ke penerima izin sorotan yang masih aktif (email hanya bila memilih ikut), sekali per campaign. */
    public function newsletter(string $id): RedirectResponse
    {
        $campaign = DB::table('spotlight_campaigns')->where('id', $id)->where('status', 'published')->whereNull('newsletter_sent_at')->first();
        abort_unless($campaign, 404);
        $entries = $this->namedEntries($id);
        if ($entries->isEmpty()) {
            return back()->withErrors(['newsletter' => 'Belum ada toko terbit yang boleh disebut namanya.']);
        }
        if (DB::table('spotlight_campaigns')->where('id', $id)->whereNull('newsletter_sent_at')->update(['newsletter_sent_at' => now(), 'updated_at' => now()]) === 0) {
            abort(404);
        }
        $title = 'Toko Pilihan: '.$campaign->theme;
        $body = 'Selamat kepada toko pilihan periode '.$campaign->period.":\n".$entries->map(fn ($e) => '- '.$e->name)->implode("\n");
        $emails = 0;
        $whatsapp = 0;
        foreach (DB::table('spotlight_consents')->whereNull('withdrawn_at')->get(['tenant_id', 'granted_by_user_id']) as $consent) {
            $user = $consent->granted_by_user_id ? DB::table('users')->where('id', $consent->granted_by_user_id)->first(['email', 'community_email_optin']) : null;
            if ($user && $user->email && $user->community_email_optin) {
                try {
                    Mail::to($user->email)->send(new SpotlightNewsletterMail($title, $body, route('spotlight.index'), route('community.notifications')));
                    $emails++;
                } catch (\Throwable $exception) {
                    Log::warning('Buletin sorotan gagal: '.$exception->getMessage());
                }
            }
            $setting = DB::table('whatsapp_settings')->where('tenant_id', $consent->tenant_id)->first();
            if ($setting) {
                InboxNotifier::communityActivity($setting, $title.': '.$entries->pluck('name')->take(3)->implode(', '));
                $whatsapp++;
            }
        }

        return back()->with('success', "Buletin dikirim: {$emails} email, {$whatsapp} toko dicoba lewat WhatsApp.");
    }

    /** Distribusi 4E: draf posting di akun media sosial R Tech (tenant dari SPOTLIGHT_SOCIAL_TENANT_ID) untuk tiap toko terbit. Diunggah manual setelah ditinjau. */
    public function distribute(string $id): RedirectResponse
    {
        $campaign = DB::table('spotlight_campaigns')->where('id', $id)->where('status', 'published')->first();
        abort_unless($campaign, 404);
        $socialTenant = (string) config('rkasir.spotlight_social_tenant_id');
        if ($socialTenant === '' || ! DB::table('tenants')->where('id', $socialTenant)->exists()) {
            return back()->withErrors(['distribute' => 'Akun media sosial R Tech belum diatur (SPOTLIGHT_SOCIAL_TENANT_ID). Pakai caption dan poster secara manual.']);
        }
        $made = 0;
        foreach ($this->namedEntries($id) as $entry) {
            if (DB::table('spotlight_entries')->where('id', $entry->id)->whereNull('social_post_id')->exists() === false) {
                continue;
            }
            $postId = (string) Str::uuid();
            DB::transaction(function () use ($postId, $socialTenant, $entry): void {
                DB::table('social_posts')->insert(['id' => $postId, 'tenant_id' => $socialTenant, 'created_by_user_id' => auth()->id(), 'title' => Str::limit('Toko Pilihan: '.$entry->name, 120, ''), 'caption' => Str::limit((string) $entry->caption, 2000, ''),
                    'tracking_code' => $this->uniqueSocialCode($socialTenant), 'status' => 'draft', 'created_at' => now(), 'updated_at' => now()]);
                foreach (['instagram', 'facebook', 'threads'] as $platform) {
                    DB::table('social_post_targets')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $socialTenant, 'post_id' => $postId, 'platform' => $platform, 'created_at' => now(), 'updated_at' => now()]);
                }
                DB::table('spotlight_entries')->where('id', $entry->id)->update(['social_post_id' => $postId, 'updated_at' => now()]);
            });
            $made++;
        }
        DB::table('spotlight_campaigns')->where('id', $id)->update(['social_distributed_at' => now(), 'updated_at' => now()]);

        return back()->with('success', "{$made} draf posting dibuat di akun media sosial R Tech. Tinjau lalu unggah manual.");
    }

    /** Sponsor iklan 4G: satu draf iklan (tidak pernah tayang otomatis) dengan anggaran harian dibatasi SPOTLIGHT_AD_DAILY_CAP. */
    public function sponsorAd(Request $request, string $id): RedirectResponse
    {
        $campaign = DB::table('spotlight_campaigns')->where('id', $id)->where('status', 'published')->whereNull('ad_drafted_at')->first();
        abort_unless($campaign, 404);
        $cap = (float) config('rkasir.spotlight_ad_daily_cap');
        $data = $request->validate(['daily_budget' => ['required', 'numeric', 'min:10000', 'max:'.max($cap, 10000)]]);
        $adTenant = (string) config('rkasir.spotlight_ad_tenant_id');
        $outletId = $adTenant !== '' ? DB::table('outlets')->where('tenant_id', $adTenant)->orderBy('created_at')->value('id') : null;
        if (! $outletId) {
            return back()->withErrors(['sponsor' => 'Akun iklan R Tech belum diatur (SPOTLIGHT_AD_TENANT_ID).']);
        }
        $names = $this->namedEntries($id)->pluck('name');
        if ($names->isEmpty()) {
            return back()->withErrors(['sponsor' => 'Belum ada toko terbit yang boleh disebut namanya.']);
        }
        do {
            $code = AdPlanner::trackingCode();
        } while (DB::table('ad_campaigns')->where('tenant_id', $adTenant)->where('tracking_code', $code)->exists());
        $adId = (string) Str::uuid();
        DB::transaction(function () use ($adId, $adTenant, $outletId, $campaign, $data, $code, $names, $id): void {
            DB::table('ad_campaigns')->insert(['id' => $adId, 'tenant_id' => $adTenant, 'outlet_id' => $outletId, 'created_by_user_id' => auth()->id(), 'name' => Str::limit('Toko Pilihan '.$campaign->period, 120, ''), 'objective' => 'visit',
                'status' => 'draft', 'tracking_code' => $code, 'daily_budget' => $data['daily_budget'], 'starts_on' => now()->addDay()->toDateString(), 'ends_on' => now()->addDays(7)->toDateString(),
                'headline' => Str::limit('Toko Pilihan UMKM: '.$campaign->theme, 120, ''), 'creative_text' => Str::limit('Kenalan dengan toko pilihan periode '.$campaign->period.': '.$names->take(5)->implode(', ').'. Dukung UMKM lokal!', 500, ''),
                'created_at' => now(), 'updated_at' => now()]);
            DB::table('spotlight_campaigns')->where('id', $id)->update(['ad_drafted_at' => now(), 'updated_at' => now()]);
        });

        return back()->with('success', 'Draf iklan dibuat dan belum tayang. Tinjau di menu Iklan akun R Tech lalu buka Ads Manager.');
    }

    private function uniqueSocialCode(string $tenantId): string
    {
        do {
            $code = SocialPlanner::trackingCode();
        } while (DB::table('social_posts')->where('tenant_id', $tenantId)->where('tracking_code', $code)->exists());

        return $code;
    }
}
