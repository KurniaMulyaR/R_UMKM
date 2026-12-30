<?php

namespace App\Http\Controllers;

use App\Support\CustomDomains;
use App\Support\InstallmentMath;
use App\Support\PublicCatalog;
use App\Support\SiteBuilder;
use App\Support\SiteSeo;
use App\Support\SiteStats;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PublicCatalogController extends Controller
{
    public function show(Request $request, string $slug): View
    {
        $tenant = $this->tenant($slug);
        SiteStats::record($tenant, $request, 'visit');

        return $this->page($request, $tenant, SiteBuilder::live($tenant), false);
    }

    /** Merender halaman utama dengan konfigurasi tertentu (terbit untuk publik, draf untuk pratinjau pemilik). */
    public function page(Request $request, object $tenant, array $site, bool $preview): View
    {
        $settings = PublicCatalog::settings($tenant);
        $search = trim((string) $request->query('q', ''));
        $categoryId = (string) $request->query('kategori', '');
        $products = PublicCatalog::products($tenant, $search !== '' ? $search : null, $categoryId !== '' ? $categoryId : null);
        $categories = DB::table('product_categories')->where('tenant_id', $tenant->id)
            ->whereIn('id', DB::table('products')->where('tenant_id', $tenant->id)->where('is_active', true)->where('show_in_catalog', true)->whereNull('deleted_at')->whereNotNull('category_id')->select('category_id'))
            ->orderBy('name')->get(['id', 'name']);
        $links = $this->links($request, $tenant);
        if ($preview) {
            $links['asset'] = fn (string $kind) => route('site.preview.asset', $kind);
        }

        return view('catalog.show', [
            'tenant' => $tenant, 'settings' => $settings, 'products' => $products, 'categories' => $categories, 'search' => $search, 'categoryId' => $categoryId,
            'site' => $site, 'links' => $links, 'preview' => $preview, 'badge' => SiteBuilder::showBadge($tenant), 'spotlight' => \App\Support\Spotlight::hasBadge($tenant->id),
            'jsonLd' => SiteSeo::storeJsonLd($tenant, $site, $settings, $links['canonical']), 'nav' => \App\Support\SitePages::navItems($tenant->id),
        ]);
    }

    public function staticPage(Request $request, string $slug, string $pageSlug): View
    {
        $tenant = $this->tenant($slug);
        $page = DB::table('site_pages')->where('tenant_id', $tenant->id)->where('slug', $pageSlug)->where('is_published', true)->first();
        abort_unless($page !== null, 404);
        $site = SiteBuilder::live($tenant);
        $links = $this->links($request, $tenant);
        $url = $links['pageUrl']('/halaman/'.$page->slug);
        $jsonLd = $page->type === 'post'
            ? ['@context' => 'https://schema.org', '@type' => 'BlogPosting', 'headline' => $page->title, 'datePublished' => \Illuminate\Support\Carbon::parse($page->published_at)->toIso8601String(), 'url' => $url, 'publisher' => ['@type' => 'Organization', 'name' => $tenant->name]]
            : SiteSeo::storeJsonLd($tenant, $site, PublicCatalog::settings($tenant), $links['canonical']);

        return view('catalog.page', ['tenant' => $tenant, 'settings' => PublicCatalog::settings($tenant), 'page' => $page, 'site' => $site, 'links' => $links, 'badge' => SiteBuilder::showBadge($tenant),
            'pageUrl' => $url, 'jsonLd' => $jsonLd, 'nav' => \App\Support\SitePages::navItems($tenant->id), 'posts' => collect()]);
    }

    public function blog(Request $request, string $slug): View
    {
        $tenant = $this->tenant($slug);
        $posts = DB::table('site_pages')->where('tenant_id', $tenant->id)->where('type', 'post')->where('is_published', true)->orderByDesc('published_at')->limit(50)->get();
        abort_unless($posts->isNotEmpty(), 404);
        $site = SiteBuilder::live($tenant);
        $links = $this->links($request, $tenant);

        return view('catalog.page', ['tenant' => $tenant, 'settings' => PublicCatalog::settings($tenant), 'page' => null, 'site' => $site, 'links' => $links, 'badge' => SiteBuilder::showBadge($tenant),
            'pageUrl' => $links['pageUrl']('/blog'), 'jsonLd' => SiteSeo::storeJsonLd($tenant, $site, PublicCatalog::settings($tenant), $links['canonical']), 'nav' => \App\Support\SitePages::navItems($tenant->id), 'posts' => $posts]);
    }

    /** Foto produk hanya disajikan untuk produk yang tampil di katalog publik. */
    public function productPhoto(string $slug, string $productId): StreamedResponse
    {
        $tenant = $this->tenant($slug);
        abort_unless(preg_match('/^[0-9a-f-]{36}$/', $productId) === 1, 404);
        $path = DB::table('products')->where('tenant_id', $tenant->id)->where('id', $productId)->where('is_active', true)->where('show_in_catalog', true)->whereNull('deleted_at')->value('image_path');
        abort_unless($path && str_starts_with($path, 'site/'.$tenant->id.'/') && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, null, ['Cache-Control' => 'public, max-age=3600', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function product(Request $request, string $slug, string $productId): View
    {
        $tenant = $this->tenant($slug);
        $product = PublicCatalog::products($tenant, null, null, $productId)->first();
        abort_unless($product, 404);
        SiteStats::record($tenant, $request, 'product_view', $product->id);

        $installment = InstallmentMath::settings($tenant);
        $simulation = [];
        if ($installment['show_in_catalog'] && $installment['schemes'] !== [] && $product->price > 0) {
            $downPayment = round($product->price * $installment['min_dp_percent'] / 100, 2);
            $financed = round($product->price - $downPayment, 2);
            foreach ($installment['schemes'] as $months => $rate) {
                $margin = InstallmentMath::margin($financed, $rate, $months);
                $simulation[] = ['months' => $months, 'monthly' => round(($financed + $margin) / $months, 2), 'total' => round($financed + $margin, 2)];
            }
        }
        $site = SiteBuilder::live($tenant);
        $links = $this->links($request, $tenant);
        $url = $links['product']($product->id);

        return view('catalog.product', [
            'tenant' => $tenant, 'settings' => PublicCatalog::settings($tenant), 'product' => $product, 'simulation' => $simulation, 'downPayment' => $downPayment ?? 0,
            'site' => $site, 'links' => $links, 'badge' => SiteBuilder::showBadge($tenant), 'productUrl' => $url, 'jsonLd' => SiteSeo::productJsonLd($tenant, $product, $url),
        ]);
    }

    public function sitemap(Request $request, string $slug): Response
    {
        $tenant = $this->tenant($slug);
        $links = $this->links($request, $tenant);
        $urls = [$links['canonical']];
        foreach (PublicCatalog::products($tenant) as $product) {
            $urls[] = $links['product']($product->id);
        }
        foreach (DB::table('site_pages')->where('tenant_id', $tenant->id)->where('is_published', true)->orderBy('title')->get(['slug']) as $page) {
            $urls[] = $links['pageUrl']('/halaman/'.$page->slug);
        }
        if (DB::table('site_pages')->where('tenant_id', $tenant->id)->where('is_published', true)->where('type', 'post')->exists()) {
            $urls[] = $links['pageUrl']('/blog');
        }
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'."\n".'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'."\n";
        foreach ($urls as $url) {
            $xml .= '  <url><loc>'.htmlspecialchars($url, ENT_XML1).'</loc></url>'."\n";
        }

        return response($xml.'</urlset>', 200, ['Content-Type' => 'application/xml; charset=UTF-8']);
    }

    public function robots(Request $request, string $slug): Response
    {
        $tenant = $this->tenant($slug);
        $links = $this->links($request, $tenant);

        return response("User-agent: *\nAllow: /\nSitemap: ".$links['sitemap']."\n", 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }

    public function asset(string $slug, string $kind): StreamedResponse
    {
        $tenant = $this->tenant($slug);
        abort_unless(in_array($kind, ['logo', 'cover'], true) || preg_match('/^galeri-[1-8]$/', $kind) === 1, 404);
        $site = SiteBuilder::live($tenant);
        $path = str_starts_with($kind, 'galeri-') ? ((array) ($site['gallery'] ?? []))[((int) substr($kind, 7)) - 1] ?? null : ($site[$kind.'_path'] ?? null);
        abort_unless($path && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, null, ['Cache-Control' => 'public, max-age=3600', 'X-Content-Type-Options' => 'nosniff']);
    }

    public const REPORT_REASONS = ['penipuan' => 'Penipuan atau menyesatkan', 'produk_terlarang' => 'Menjual barang terlarang', 'meniru_merek' => 'Meniru merek atau usaha lain', 'konten_tidak_pantas' => 'Konten tidak pantas', 'lainnya' => 'Lainnya'];

    /** Laporan dari pengunjung. Satu pelapor hanya satu laporan per toko per 24 jam; kolom "website" adalah jebakan bot. */
    public function report(Request $request, string $slug): RedirectResponse
    {
        $tenant = $this->tenant($slug);
        $home = ($request->attributes->get('site_root') ? $request->getSchemeAndHttpHost() : url('/toko/'.$tenant->slug)).'?dilapor=';
        $validator = \Illuminate\Support\Facades\Validator::make($request->all(), ['reason' => ['required', 'in:'.implode(',', array_keys(self::REPORT_REASONS))], 'detail' => ['nullable', 'string', 'max:500'], 'contact' => ['nullable', 'string', 'max:120']]);
        if ($validator->fails()) {
            return redirect($home.'gagal');
        }
        $data = $validator->validated();
        if ($request->filled('website')) {
            return redirect($home.'1');
        }
        $hash = hash_hmac('sha256', (string) $request->ip(), (string) config('app.key'));
        $duplicate = DB::table('site_abuse_reports')->where('tenant_id', $tenant->id)->where('reporter_hash', $hash)->where('created_at', '>=', now()->subDay())->exists();
        if (! $duplicate) {
            DB::table('site_abuse_reports')->insert(['id' => (string) \Illuminate\Support\Str::uuid(), 'tenant_id' => $tenant->id, 'reason' => $data['reason'],
                'detail' => isset($data['detail']) ? trim(strip_tags($data['detail'])) : null, 'contact' => isset($data['contact']) ? trim(strip_tags($data['contact'])) : null,
                'reporter_hash' => $hash, 'status' => 'new', 'created_at' => now(), 'updated_at' => now()]);
        }

        return redirect($home.'1');
    }

    /** Pesanan dari keranjang. Menjawab JSON agar halaman tidak berpindah; harga tidak pernah diambil dari browser. */
    public function order(Request $request, string $slug): JsonResponse
    {
        $tenant = $this->tenant($slug);
        $validator = \Illuminate\Support\Facades\Validator::make($request->all(), [
            'name' => ['required', 'string', 'min:2', 'max:120'], 'phone' => ['required', 'string', 'max:24'], 'note' => ['nullable', 'string', 'max:300'], 'website' => ['nullable', 'string'],
            'items' => ['required', 'array', 'min:1', 'max:'.\App\Support\WebOrders::MAX_LINES], 'items.*.id' => ['required', 'uuid'], 'items.*.qty' => ['required', 'integer', 'min:1', 'max:'.\App\Support\WebOrders::MAX_QTY],
        ]);
        if ($validator->fails()) {
            return response()->json(['ok' => false, 'message' => 'Lengkapi nama dan nomor WhatsApp Anda, lalu coba lagi.'], 422);
        }
        $data = $validator->validated();
        if (filled($data['website'] ?? null)) {
            return response()->json(['ok' => true, 'number' => 'WEB-000', 'whatsapp' => null]);
        }
        $phone = \App\Support\WebOrders::normalizePhone($data['phone']);
        if (preg_match('/^\d{9,15}$/', $phone) !== 1) {
            return response()->json(['ok' => false, 'message' => 'Nomor WhatsApp tidak valid.'], 422);
        }
        try {
            $result = \App\Support\WebOrders::place($tenant, trim(strip_tags($data['name'])), $phone, isset($data['note']) ? trim(strip_tags($data['note'])) : null, array_values($data['items']), hash_hmac('sha256', (string) $request->ip(), (string) config('app.key')));
        } catch (\InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage()], 422);
        }
        $inbox = \App\Support\InboxSettings::find($tenant->id);
        if ($inbox) {
            \App\Support\InboxNotifier::webOrder($inbox, $result['number'], trim(strip_tags($data['name'])), $result['total']);
        }
        $settings = PublicCatalog::settings($tenant);
        $text = 'Halo '.$tenant->name.', saya sudah kirim pesanan '.$result['number'].' lewat halaman toko atas nama '.trim(strip_tags($data['name'])).'.';

        return response()->json(['ok' => true, 'number' => $result['number'], 'total' => $result['total'], 'track_url' => $this->links($request, $tenant)['home'].'/pesanan/'.$result['token'], 'whatsapp' => 'https://wa.me/'.$settings['whatsapp'].'?text='.rawurlencode($text)]);
    }

    /** Halaman status pesanan untuk pelanggan; tautannya bersifat rahasia (token acak) dan tidak diindeks. */
    public function orderPage(Request $request, string $slug, string $token): Response
    {
        $tenant = $this->tenant($slug);
        $order = $this->orderByToken($tenant, $token);
        $links = $this->links($request, $tenant);
        $html = view('catalog.order', ['tenant' => $tenant, 'settings' => PublicCatalog::settings($tenant), 'order' => $order,
            'items' => DB::table('web_order_items')->where('web_order_id', $order->id)->get(), 'statuses' => \App\Support\WebOrders::STATUSES, 'links' => $links, 'token' => $token,
            'canPay' => \App\Support\WebOrders::canPayQris($order), 'site' => SiteBuilder::live($tenant), 'jsonLd' => [], 'preview' => true,
            'qrisUrl' => $links['home'].'/pesanan/'.$token.'/qris'])->render();

        return response($html)->header('X-Robots-Tag', 'noindex, nofollow')->header('Referrer-Policy', 'no-referrer')->header('Cache-Control', 'no-store');
    }

    public function orderQris(Request $request, string $slug, string $token): JsonResponse
    {
        $tenant = $this->tenant($slug);
        $order = $this->orderByToken($tenant, $token);
        if ($order->paid_at !== null) {
            return response()->json(['message' => 'Pesanan ini sudah dibayar.'], 422);
        }
        if (! \App\Support\WebOrders::canPayQris($order)) {
            return response()->json(['message' => 'Pembayaran QRIS belum tersedia untuk pesanan ini. Bayar langsung ke toko.'], 422);
        }
        $pending = DB::table('payment_gateway_charges')->where('tenant_id', $tenant->id)->where('web_order_id', $order->id)->where('status', 'pending')->where('expires_at', '>', now())->orderByDesc('created_at')->first();
        if ($pending) {
            $charge = ['id' => $pending->id, 'qr_string' => $pending->qr_string, 'expires_at' => \Illuminate\Support\Carbon::parse($pending->expires_at)->toIso8601String()];
        } else {
            try {
                $charge = \App\Support\WebOrders::createQris($order);
            } catch (\RuntimeException $exception) {
                report($exception);

                return response()->json(['message' => 'QRIS belum bisa dibuat. Coba lagi sebentar.'], 502);
            }
        }

        return response()->json($charge + ['amount' => $order->total, 'status_url' => $this->links($request, $tenant)['home'].'/pesanan/'.$token.'/qris/'.$charge['id']]);
    }

    public function orderQrisStatus(Request $request, string $slug, string $token, string $chargeId): JsonResponse
    {
        $tenant = $this->tenant($slug);
        $order = $this->orderByToken($tenant, $token);
        $charge = DB::table('payment_gateway_charges')->where('tenant_id', $tenant->id)->where('web_order_id', $order->id)->where('id', $chargeId)->first();
        abort_unless($charge, 404);
        $status = $charge->status;
        if ($status === 'pending' && $charge->expires_at && now()->greaterThan($charge->expires_at)) {
            DB::table('payment_gateway_charges')->where('id', $charge->id)->where('status', 'pending')->update(['status' => 'expired', 'updated_at' => now()]);
            $status = 'expired';
        }

        return response()->json(['status' => $status === 'used' ? 'paid' : $status]);
    }

    private function orderByToken(object $tenant, string $token): object
    {
        abort_unless(preg_match('/^[a-z0-9]{40}$/', $token) === 1, 404);
        $order = DB::table('web_orders')->where('tenant_id', $tenant->id)->where('public_token', $token)->first();
        abort_unless($order !== null, 404);

        return $order;
    }

    public function click(Request $request, string $slug): JsonResponse
    {
        $tenant = $this->tenant($slug);
        $productId = $request->input('product');
        $valid = is_string($productId) && DB::table('products')->where('tenant_id', $tenant->id)->where('id', $productId)->exists() ? $productId : null;
        SiteStats::record($tenant, $request, 'wa_click', $valid);

        return response()->json(['ok' => true]);
    }

    /** @return array<string, mixed> */
    private function links(Request $request, object $tenant): array
    {
        $root = $request->attributes->get('site_root') ? $request->getSchemeAndHttpHost() : url('/toko/'.$tenant->slug);
        $canonical = CustomDomains::baseUrl($tenant);
        $canonicalIsCustom = CustomDomains::activeFor($tenant) !== null;

        return [
            'home' => $root, 'asset' => fn (string $kind) => $root.'/aset/'.$kind, 'click' => $root.'/klik', 'photo' => fn (string $id) => $root.'/foto/'.$id, 'product' => fn (string $id) => ($canonicalIsCustom ? $canonical : $root).'/produk/'.$id,
            'productLocal' => fn (string $id) => $root.'/produk/'.$id, 'pageUrl' => fn (string $path) => ($canonicalIsCustom ? $canonical : $root).$path, 'canonical' => $canonical, 'sitemap' => $canonical.'/sitemap.xml',
        ];
    }

    private function tenant(string $slug): object
    {
        $tenant = DB::table('tenants')->where('slug', $slug)->where('status', 'active')->whereNull('deleted_at')->first();
        abort_unless($tenant && PublicCatalog::settings($tenant)['enabled'], 404);

        return $tenant;
    }
}
