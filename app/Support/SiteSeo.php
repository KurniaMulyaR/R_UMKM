<?php

namespace App\Support;

class SiteSeo
{
    /** @return array{score: int, items: list<array{ok: bool, text: string}>} */
    public static function score(object $tenant, array $site, array $catalog, bool $published): array
    {
        $products = PublicCatalog::products($tenant);
        $withDescription = $products->filter(fn ($p) => trim((string) $p->description) !== '')->count();
        $checks = [
            [$catalog['enabled'], 'Aktifkan toko online agar halaman bisa ditemukan.', 10],
            [mb_strlen($catalog['tagline']) >= 20, 'Tulis slogan toko minimal 20 karakter; dipakai sebagai deskripsi halaman di Google.', 15],
            [mb_strlen($catalog['about']) >= 80, 'Isi tentang toko minimal 80 karakter agar Google paham usaha Anda.', 10],
            [$catalog['address'] !== '', 'Isi alamat toko agar muncul untuk pencarian terdekat.', 15],
            [$catalog['hours'] !== '', 'Isi jam buka toko.', 5],
            [$site['logo_path'] !== null, 'Unggah logo toko.', 5],
            [$site['cover_path'] !== null, 'Unggah foto sampul; dipakai sebagai gambar pratinjau saat tautan dibagikan.', 10],
            [$products->count() >= 5, 'Tampilkan minimal 5 produk di toko online.', 10],
            [$products->isNotEmpty() && $withDescription / max(1, $products->count()) >= 0.6, 'Tambahkan deskripsi produk; minimal 60% produk punya deskripsi.', 15],
            [$published, 'Terbitkan halaman agar pengaturan desain dipakai pengunjung.', 5],
        ];
        $score = 0;
        $items = [];
        foreach ($checks as [$ok, $text, $weight]) {
            $score += $ok ? $weight : 0;
            $items[] = ['ok' => (bool) $ok, 'text' => $text];
        }

        return ['score' => $score, 'items' => $items];
    }

    /** @return array<string, mixed> */
    public static function storeJsonLd(object $tenant, array $site, array $catalog, string $baseUrl): array
    {
        $schema = SiteBuilder::TEMPLATES[$site['template']]['schema'] ?? 'Store';
        $data = ['@context' => 'https://schema.org', '@type' => $schema, 'name' => $tenant->name, 'url' => $baseUrl];
        if ($catalog['whatsapp'] !== '') {
            $data['telephone'] = '+'.$catalog['whatsapp'];
        }
        if ($catalog['address'] !== '') {
            $data['address'] = ['@type' => 'PostalAddress', 'streetAddress' => $catalog['address'], 'addressCountry' => 'ID'];
        }
        if ($catalog['tagline'] !== '') {
            $data['description'] = $catalog['tagline'];
        }
        if ($site['cover_path']) {
            $data['image'] = $baseUrl.'/aset/cover';
        }

        return $data;
    }

    /** @return array<string, mixed> */
    public static function productJsonLd(object $tenant, object $product, string $url): array
    {
        $data = ['@context' => 'https://schema.org', '@type' => 'Product', 'name' => $product->name, 'url' => $url,
            'offers' => ['@type' => 'Offer', 'price' => (string) round($product->price), 'priceCurrency' => 'IDR', 'availability' => $product->available ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock']];
        if (! empty($product->has_image)) {
            $data['image'] = rtrim(preg_replace('#/produk/[^/]+$#', '', $url) ?? '', '/').'/foto/'.$product->id;
        }
        if (trim((string) $product->description) !== '') {
            $data['description'] = $product->description;
        }

        return $data;
    }
}
