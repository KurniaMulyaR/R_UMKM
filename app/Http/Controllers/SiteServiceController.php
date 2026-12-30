<?php

namespace App\Http\Controllers;

use App\Support\AiSeoSuggester;
use App\Support\DnsLookup;
use App\Support\PublicCatalog;
use App\Support\SiteServices;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use RuntimeException;

class SiteServiceController extends Controller
{
    public function index(Request $request): View
    {
        $tenant = $request->attributes->get('tenant');

        return view('site.services', [
            'tenant' => $tenant,
            'requests' => DB::table('site_service_requests')->where('tenant_id', $tenant->id)->orderByDesc('created_at')->limit(30)->get(),
            'domains' => DB::table('custom_domains')->where('tenant_id', $tenant->id)->orderBy('created_at')->get(),
            'expiring' => SiteServices::expiringDomains($tenant->id),
            'suggestion' => session('seo_suggestion'),
            'sitemapUrl' => route('catalog.public', $tenant->slug).'/sitemap.xml',
            'types' => SiteServices::TYPES, 'statuses' => SiteServices::STATUSES,
        ]);
    }

    public function suggest(Request $request): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        try {
            $suggestion = AiSeoSuggester::suggest($tenant, auth()->id());
        } catch (RuntimeException $e) {
            return back()->withErrors(['ai' => $e->getMessage()]);
        }

        return back()->with('seo_suggestion', $suggestion);
    }

    /** Menyimpan hanya teks yang dicentang dan sudah diperiksa pemilik; produk harus milik toko ini dan masih kosong deskripsinya. */
    public function apply(Request $request): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $data = $request->validate([
            'tagline' => ['nullable', 'string', 'max:160'], 'about' => ['nullable', 'string', 'max:800'],
            'apply_tagline' => ['nullable', 'boolean'], 'apply_about' => ['nullable', 'boolean'],
            'products' => ['nullable', 'array', 'max:20'], 'products.*.id' => ['required', 'uuid'], 'products.*.apply' => ['nullable', 'boolean'], 'products.*.description' => ['nullable', 'string', 'max:300'],
        ]);
        $settings = json_decode((string) $tenant->settings, true) ?: [];
        $saved = 0;
        if ($request->boolean('apply_tagline') && filled($data['tagline'] ?? null)) {
            $settings['catalog_tagline'] = trim($data['tagline']);
            $saved++;
        }
        if ($request->boolean('apply_about') && filled($data['about'] ?? null)) {
            $settings['catalog_about'] = trim($data['about']);
            $saved++;
        }
        DB::transaction(function () use ($data, $tenant, $settings, &$saved, $request): void {
            foreach ((array) ($data['products'] ?? []) as $row) {
                $text = trim((string) ($row['description'] ?? ''));
                if (empty($row['apply']) || $text === '') {
                    continue;
                }
                $changed = DB::table('products')->where('tenant_id', $tenant->id)->where('id', $row['id'])
                    ->where(fn ($q) => $q->whereNull('description')->orWhere('description', ''))->update(['description' => $text, 'updated_at' => now()]);
                $saved += $changed;
            }
            DB::table('tenants')->where('id', $tenant->id)->update(['settings' => json_encode($settings), 'updated_at' => now()]);
            DB::table('audit_logs')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'outlet_id' => $request->attributes->get('outlet')->id ?? null, 'actor_user_id' => auth()->id(),
                'action' => 'site.seo_text_applied', 'subject_type' => 'tenant', 'subject_id' => $tenant->id, 'before' => json_encode([]), 'after' => json_encode(['items' => $saved]), 'ip_address' => $request->ip(), 'occurred_at' => now()]);
        });

        return redirect()->route('site.services')->with('success', $saved > 0 ? "$saved teks disimpan. Terbitkan ulang halaman bila perlu." : 'Tidak ada teks yang dipilih.');
    }

    public function requestService(Request $request): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $type = (string) $request->input('type');
        abort_unless(array_key_exists($type, SiteServices::TYPES), 422);
        if (DB::table('site_service_requests')->where('tenant_id', $tenant->id)->where('type', $type)->whereIn('status', ['new', 'in_progress'])->exists()) {
            throw ValidationException::withMessages(['type' => 'Permintaan jenis ini masih berjalan. Tunggu sampai selesai.']);
        }
        $identity = null;
        if ($type === 'domain_purchase') {
            $data = $request->validate([
                'domain' => ['required', 'string', 'max:190'], 'name' => ['required', 'string', 'max:120'], 'id_number' => ['required', 'string', 'max:30'],
                'address' => ['required', 'string', 'max:300'], 'phone' => ['required', 'string', 'max:24'], 'consent' => ['accepted'],
            ]);
            $host = \App\Support\CustomDomains::normalize($data['domain']);
            if (! \App\Support\CustomDomains::isValid($host) || \App\Support\CustomDomains::isOwnHost($host)) {
                throw ValidationException::withMessages(['domain' => 'Nama domain tidak valid.']);
            }
            if (! SiteServices::idNumberValid($data['id_number'])) {
                throw ValidationException::withMessages(['id_number' => 'Isi NIK (16 digit) atau NPWP (15 atau 16 digit).']);
            }
            $payload = ['domain' => $host, 'dns_hint' => SiteServices::availabilityHint($host, app(DnsLookup::class))];
            $identity = ['name' => trim($data['name']), 'id_number' => preg_replace('/\D/', '', $data['id_number']), 'address' => trim($data['address']), 'phone' => trim($data['phone'])];
        } elseif ($type === 'email_addon') {
            $data = $request->validate(['domain_id' => ['required', 'uuid'], 'mailboxes' => ['required', 'string', 'max:200']]);
            $domain = DB::table('custom_domains')->where('tenant_id', $tenant->id)->where('id', $data['domain_id'])->value('domain');
            if ($domain === null) {
                throw ValidationException::withMessages(['domain_id' => 'Pilih domain milik toko Anda. Tambahkan atau beli domain dulu.']);
            }
            $payload = ['domain' => $domain, 'mailboxes' => Str::limit(trim(strip_tags($data['mailboxes'])), 200, '')];
        } else {
            $payload = ['note' => Str::limit(trim(strip_tags((string) $request->validate(['note' => ['nullable', 'string', 'max:500']])['note'] ?? '')), 500, '')];
        }
        SiteServices::create($tenant->id, auth()->id(), $type, $payload, $identity);

        return back()->with('success', 'Permintaan terkirim. Tim R Tech akan menghubungi lewat WhatsApp atau email dengan penawaran harga.');
    }

    public function cancel(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $updated = DB::table('site_service_requests')->where('tenant_id', $tenant->id)->where('id', $id)->where('status', 'new')
            ->update(['status' => 'cancelled', 'identity_encrypted' => null, 'completed_at' => now(), 'updated_at' => now()]);
        abort_unless($updated === 1, 404);

        return back()->with('success', 'Permintaan dibatalkan.');
    }

    public function domainDetails(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $data = $request->validate(['registrar' => ['nullable', 'string', 'max:60'], 'expires_on' => ['nullable', 'date']]);
        $updated = DB::table('custom_domains')->where('tenant_id', $tenant->id)->where('id', $id)
            ->update(['registrar' => $data['registrar'] ?? null, 'expires_on' => $data['expires_on'] ?? null, 'updated_at' => now()]);
        abort_unless($updated === 1, 404);

        return back()->with('success', 'Data domain disimpan.');
    }
}
