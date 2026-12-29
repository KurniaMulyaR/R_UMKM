<?php

namespace App\Http\Controllers;

use App\Support\CustomDomains;
use App\Support\DnsLookup;
use App\Support\PublicCatalog;
use App\Support\SiteBuilder;
use App\Support\SiteSeo;
use App\Support\SiteStats;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class SiteSettingsController extends Controller
{
    private const MAX_DOMAINS = 3;

    public function edit(Request $request): View
    {
        $tenant = $request->attributes->get('tenant');
        $loaded = SiteBuilder::load($tenant);
        $catalog = PublicCatalog::settings($tenant);
        $isPro = CustomDomains::allowedForPlan($tenant);

        return view('site.edit', [
            'tenant' => $tenant, 'draft' => $loaded['draft'], 'publishedAt' => $loaded['published_at'], 'hasUnpublished' => $loaded['published'] !== $loaded['draft'],
            'seo' => SiteSeo::score($tenant, $loaded['draft'], $catalog, $loaded['published'] !== null),
            'stats' => SiteStats::summary($tenant), 'isPro' => $isPro,
            'domains' => DB::table('custom_domains')->where('tenant_id', $tenant->id)->orderBy('created_at')->get(),
            'baseDomain' => (string) config('rkasir.site_base_domain'), 'domainTarget' => (string) config('rkasir.domain_target'), 'domainIps' => (array) config('rkasir.domain_target_ips'),
            'subdomainUrl' => config('rkasir.site_base_domain') ? 'https://'.$tenant->slug.'.'.config('rkasir.site_base_domain') : null,
            'publicUrl' => route('catalog.public', $tenant->slug), 'verifyPrefix' => CustomDomains::VERIFY_PREFIX,
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $data = $request->validate([
            'template' => ['required', 'in:'.implode(',', array_keys(SiteBuilder::TEMPLATES))],
            'brand_color' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'font' => ['required', 'in:'.implode(',', array_keys(SiteBuilder::FONTS))],
            'button_style' => ['required', 'in:'.implode(',', array_keys(SiteBuilder::BUTTON_STYLES))],
            'blocks' => ['required', 'array'], 'blocks.*.type' => ['required', 'in:'.implode(',', array_keys(SiteBuilder::BLOCKS))], 'blocks.*.visible' => ['nullable', 'boolean'],
            'promo_title' => ['nullable', 'string', 'max:80'], 'promo_text' => ['nullable', 'string', 'max:300'],
            'testimonials' => ['nullable', 'array', 'max:6'], 'testimonials.*.name' => ['nullable', 'string', 'max:60'], 'testimonials.*.text' => ['nullable', 'string', 'max:240'],
            'faq' => ['nullable', 'array', 'max:8'], 'faq.*.q' => ['nullable', 'string', 'max:120'], 'faq.*.a' => ['nullable', 'string', 'max:400'],
            'social' => ['nullable', 'array'], 'social.*' => ['nullable', 'string', 'max:60', 'regex:/^@?[A-Za-z0-9._]+$/'],
            'logo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'], 'cover' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
            'gallery_files' => ['nullable', 'array', 'max:'.SiteBuilder::MAX_GALLERY], 'gallery_files.*' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
            'custom_css' => ['nullable', 'string', 'max:'.\App\Support\SiteCss::MAX_LENGTH],
            'remove_gallery' => ['nullable', 'array'], 'remove_gallery.*' => ['integer', 'min:0'],
            'move' => ['nullable', 'regex:/^[a-z]+:(up|down)$/'],
        ]);
        $draft = SiteBuilder::load($tenant)['draft'];
        $changedTemplate = $data['template'] !== $draft['template'];

        if ($changedTemplate) {
            $fresh = SiteBuilder::defaults($data['template']);
            $draft = array_merge($draft, ['template' => $fresh['template'], 'brand_color' => $fresh['brand_color'], 'font' => $fresh['font'], 'button_style' => $fresh['button_style'], 'blocks' => $fresh['blocks']]);
        } else {
            $seen = [];
            $blocks = [];
            foreach ($data['blocks'] as $block) {
                if (! isset($seen[$block['type']])) {
                    $seen[$block['type']] = true;
                    $blocks[] = ['type' => $block['type'], 'visible' => (bool) ($block['visible'] ?? false)];
                }
            }
            $draft = array_merge($draft, ['brand_color' => strtolower($data['brand_color']), 'font' => $data['font'], 'button_style' => $data['button_style'], 'blocks' => $blocks]);
            if (! empty($data['move'])) {
                $draft['blocks'] = $this->move($draft['blocks'], $data['move']);
            }
        }
        $draft['promo_title'] = trim((string) ($data['promo_title'] ?? ''));
        $draft['promo_text'] = trim((string) ($data['promo_text'] ?? ''));
        $draft['testimonials'] = collect($data['testimonials'] ?? [])->map(fn ($t) => ['name' => trim((string) ($t['name'] ?? '')), 'text' => trim((string) ($t['text'] ?? ''))])
            ->filter(fn ($t) => $t['text'] !== '' && $t['name'] !== '')->values()->all();
        $draft['faq'] = collect($data['faq'] ?? [])->map(fn ($f) => ['q' => trim((string) ($f['q'] ?? '')), 'a' => trim((string) ($f['a'] ?? ''))])
            ->filter(fn ($f) => $f['q'] !== '' && $f['a'] !== '')->values()->all();
        $draft['social'] = collect($data['social'] ?? [])->only(array_keys(SiteBuilder::SOCIALS))->map(fn ($h) => ltrim(trim((string) $h), '@'))->filter()->all();

        foreach (['logo' => 1000, 'cover' => 1600] as $kind => $maxWidth) {
            if ($request->boolean('remove_'.$kind)) {
                $this->deleteAsset($tenant, $draft[$kind.'_path']);
                $draft[$kind.'_path'] = null;
            }
            if ($request->hasFile($kind)) {
                $this->deleteAsset($tenant, $draft[$kind.'_path']);
                $draft[$kind.'_path'] = $this->storeImage($tenant, $request->file($kind), $kind, $maxWidth);
            }
        }
        $css = trim((string) ($data['custom_css'] ?? ''));
        if ($css !== '' && ! CustomDomains::allowedForPlan($tenant)) {
            throw ValidationException::withMessages(['custom_css' => 'CSS tambahan tersedia di paket Pro.']);
        }
        try {
            $draft['custom_css'] = $css === '' ? '' : \App\Support\SiteCss::sanitize($css);
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages(['custom_css' => $e->getMessage()]);
        }
        $gallery = array_values((array) ($draft['gallery'] ?? []));
        $remove = array_map('intval', (array) $request->input('remove_gallery', []));
        foreach ($remove as $index) {
            if (isset($gallery[$index])) {
                $this->deleteAsset($tenant, $gallery[$index]);
                unset($gallery[$index]);
            }
        }
        $gallery = array_values($gallery);
        $uploads = array_values(array_filter((array) $request->file('gallery_files', [])));
        if (count($gallery) + count($uploads) > SiteBuilder::MAX_GALLERY) {
            throw ValidationException::withMessages(['gallery_files' => 'Galeri maksimal '.SiteBuilder::MAX_GALLERY.' foto. Hapus beberapa foto lama dulu.']);
        }
        foreach ($uploads as $file) {
            $gallery[] = $this->storeImage($tenant, $file, 'galeri', 1400);
        }
        $draft['gallery'] = $gallery;
        SiteBuilder::saveDraft($tenant, $draft);
        $this->audit($request, $tenant->id, 'site.draft_saved', ['template' => $draft['template']]);

        return back()->with('success', $changedTemplate ? 'Template diterapkan; isi halaman Anda tetap. Terbitkan agar terlihat pengunjung.' : 'Draf disimpan. Terbitkan agar terlihat pengunjung.');
    }

    public function publish(Request $request): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        DB::transaction(fn () => SiteBuilder::publish($tenant));
        $this->audit($request, $tenant->id, 'site.published', []);

        return back()->with('success', 'Halaman toko diterbitkan.');
    }

    public function preview(Request $request): Response
    {
        $tenant = $request->attributes->get('tenant');
        abort_unless(PublicCatalog::settings($tenant)['enabled'], 404, 'Aktifkan toko online dulu di menu Toko online.');
        $view = app(PublicCatalogController::class)->page($request, $tenant, SiteBuilder::load($tenant)['draft'], true);

        return response($view->render())->header('X-Robots-Tag', 'noindex');
    }

    public function addDomain(Request $request): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        if (! CustomDomains::allowedForPlan($tenant)) {
            throw ValidationException::withMessages(['domain' => 'Domain sendiri tersedia di paket Pro.']);
        }
        $request->validate(['domain' => ['required', 'string', 'max:190']]);
        $host = CustomDomains::normalize((string) $request->input('domain'));
        if (! CustomDomains::isValid($host) || CustomDomains::isOwnHost($host)) {
            throw ValidationException::withMessages(['domain' => 'Nama domain tidak valid.']);
        }
        if (DB::table('custom_domains')->where('domain', $host)->exists()) {
            throw ValidationException::withMessages(['domain' => 'Domain ini sudah terdaftar.']);
        }
        if (DB::table('custom_domains')->where('tenant_id', $tenant->id)->count() >= self::MAX_DOMAINS) {
            throw ValidationException::withMessages(['domain' => 'Maksimal '.self::MAX_DOMAINS.' domain per toko.']);
        }
        CustomDomains::create($tenant->id, $host);
        $this->audit($request, $tenant->id, 'site.domain_added', ['domain' => $host]);

        return back()->with('success', 'Domain ditambahkan. Pasang catatan DNS di bawah, lalu klik Periksa.');
    }

    public function checkDomain(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $domain = DB::table('custom_domains')->where('tenant_id', $tenant->id)->where('id', $id)->first();
        abort_unless($domain, 404);
        $status = CustomDomains::check($domain, app(DnsLookup::class));
        $this->audit($request, $tenant->id, 'site.domain_checked', ['domain' => $domain->domain, 'status' => $status]);

        $message = (string) DB::table('custom_domains')->where('id', $id)->value('last_check_message');

        return $status === 'active' ? back()->with('success', $message) : back()->withErrors(['domain' => $message]);
    }

    public function removeDomain(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $domain = DB::table('custom_domains')->where('tenant_id', $tenant->id)->where('id', $id)->first();
        abort_unless($domain, 404);
        DB::table('custom_domains')->where('id', $id)->delete();
        $this->audit($request, $tenant->id, 'site.domain_removed', ['domain' => $domain->domain]);

        return back()->with('success', 'Domain dihapus.');
    }

    /** Endpoint "ask" Caddy On-Demand TLS: sertifikat hanya diterbitkan untuk domain toko yang sah. */
    public function domainAllowed(Request $request): Response
    {
        $expected = (string) config('rkasir.domain_ask_token');
        abort_unless($expected !== '' && hash_equals($expected, (string) $request->query('token', '')), 403);
        $host = CustomDomains::normalize((string) $request->query('domain', ''));
        abort_unless($host !== '' && CustomDomains::tenantForHost($host) !== null, 404);

        return response('ok', 200);
    }

    /**
     * @param  list<array{type: string, visible: bool}>  $blocks
     * @return list<array{type: string, visible: bool}>
     */
    private function move(array $blocks, string $move): array
    {
        [$type, $direction] = explode(':', $move);
        $index = collect($blocks)->search(fn ($b) => $b['type'] === $type);
        if ($index === false) {
            return $blocks;
        }
        $target = $direction === 'up' ? $index - 1 : $index + 1;
        if ($target < 0 || $target >= count($blocks)) {
            return $blocks;
        }
        [$blocks[$index], $blocks[$target]] = [$blocks[$target], $blocks[$index]];

        return array_values($blocks);
    }

    private function storeImage(object $tenant, UploadedFile $file, string $kind, int $maxWidth): string
    {
        $dir = 'site/'.$tenant->id;
        $name = $kind.'-'.Str::lower(Str::random(10));
        if (function_exists('imagewebp') && function_exists('imagecreatefromstring')) {
            $image = @imagecreatefromstring((string) file_get_contents($file->getRealPath()));
            if ($image !== false) {
                if (imagesx($image) > $maxWidth) {
                    $image = imagescale($image, $maxWidth) ?: $image;
                }
                imagepalettetotruecolor($image);
                imagealphablending($image, true);
                imagesavealpha($image, true);
                ob_start();
                imagewebp($image, null, 82);
                $binary = (string) ob_get_clean();
                if ($binary !== '') {
                    Storage::disk('local')->put($dir.'/'.$name.'.webp', $binary);

                    return $dir.'/'.$name.'.webp';
                }
            }
        }
        $extension = $file->guessExtension() ?: 'jpg';
        Storage::disk('local')->putFileAs($dir, $file, $name.'.'.$extension);

        return $dir.'/'.$name.'.'.$extension;
    }

    private function deleteAsset(object $tenant, ?string $path): void
    {
        if ($path && str_starts_with($path, 'site/'.$tenant->id.'/')) {
            Storage::disk('local')->delete($path);
        }
    }

    /** @param array<string, mixed> $after */
    private function audit(Request $request, string $tenantId, string $action, array $after): void
    {
        DB::table('audit_logs')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'outlet_id' => $request->attributes->get('outlet')->id ?? null, 'actor_user_id' => auth()->id(),
            'action' => $action, 'subject_type' => 'tenant', 'subject_id' => $tenantId, 'before' => json_encode([]), 'after' => json_encode($after),
            'ip_address' => $request->ip(), 'occurred_at' => now(),
        ]);
    }
}
