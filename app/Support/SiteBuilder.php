<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Konfigurasi landing page toko: template per niche, blok yang bisa diurutkan dan disembunyikan, serta desain terbatas
 * (tanpa kode bebas). Draf dan versi terbit disimpan di tenants.settings['site'].
 */
class SiteBuilder
{
    public const BLOCKS = [
        'hero' => 'Judul toko', 'catalog' => 'Katalog produk', 'promo' => 'Promo', 'testimonials' => 'Testimoni',
        'hours' => 'Jam buka dan alamat', 'whatsapp' => 'Tombol WhatsApp', 'faq' => 'Pertanyaan umum', 'social' => 'Media sosial', 'gallery' => 'Galeri foto',
    ];

    public const MAX_GALLERY = 8;

    public const FONTS = [
        'sans' => ['label' => 'Sans modern', 'stack' => 'system-ui, -apple-system, "Segoe UI", Roboto, sans-serif'],
        'serif' => ['label' => 'Serif klasik', 'stack' => 'Georgia, "Times New Roman", serif'],
        'rounded' => ['label' => 'Bulat ramah', 'stack' => 'ui-rounded, "Nunito", "Segoe UI", system-ui, sans-serif'],
    ];

    public const BUTTON_STYLES = ['rounded' => 'Membulat', 'square' => 'Kotak', 'pill' => 'Kapsul'];

    public const SOCIALS = ['instagram' => 'Instagram', 'facebook' => 'Facebook', 'tiktok' => 'TikTok', 'threads' => 'Threads'];

    /** @var array<string, array{label: string, schema: string, blocks: list<string>, palettes: list<string>, fonts: list<string>}> */
    public const TEMPLATES = [
        'warung' => ['label' => 'Warung / kelontong', 'schema' => 'GroceryStore', 'blocks' => ['hero', 'whatsapp', 'catalog', 'hours', 'faq', 'social'], 'palettes' => ['#0f7a55', '#b45309', '#1d4ed8'], 'fonts' => ['sans', 'rounded']],
        'fnb' => ['label' => 'Makanan & minuman', 'schema' => 'Restaurant', 'blocks' => ['hero', 'catalog', 'promo', 'whatsapp', 'testimonials', 'hours', 'social'], 'palettes' => ['#c2410c', '#9f1239', '#15803d'], 'fonts' => ['rounded', 'serif']],
        'elektronik' => ['label' => 'Elektronik & alat rumah tangga', 'schema' => 'ElectronicsStore', 'blocks' => ['hero', 'catalog', 'promo', 'faq', 'whatsapp', 'hours', 'social'], 'palettes' => ['#1d4ed8', '#0e7490', '#334155'], 'fonts' => ['sans', 'sans']],
        'jasa' => ['label' => 'Jasa & usaha kecil', 'schema' => 'LocalBusiness', 'blocks' => ['hero', 'catalog', 'testimonials', 'whatsapp', 'faq', 'hours', 'social'], 'palettes' => ['#7c3aed', '#0f766e', '#be185d'], 'fonts' => ['sans', 'serif']],
        'umum' => ['label' => 'Umum', 'schema' => 'Store', 'blocks' => ['hero', 'catalog', 'whatsapp', 'hours'], 'palettes' => ['#0f7a55', '#1d4ed8', '#b45309'], 'fonts' => ['sans', 'rounded']],
    ];

    public static function templateKeyFor(?string $businessType): string
    {
        return match ($businessType) {
            'grocery' => 'warung', 'food', 'catering' => 'fnb', 'electronics', 'phone' => 'elektronik', 'workshop' => 'jasa',
            default => 'umum',
        };
    }

    /** @return array<string, mixed> */
    public static function defaults(string $template): array
    {
        $template = isset(self::TEMPLATES[$template]) ? $template : 'umum';
        $spec = self::TEMPLATES[$template];

        return [
            'template' => $template, 'brand_color' => $spec['palettes'][0], 'font' => $spec['fonts'][0], 'button_style' => 'rounded',
            'blocks' => array_map(fn ($type) => ['type' => $type, 'visible' => true], $spec['blocks']),
            'promo_title' => '', 'promo_text' => '', 'testimonials' => [], 'faq' => [], 'social' => [], 'logo_path' => null, 'cover_path' => null, 'gallery' => [], 'custom_css' => '',
        ];
    }

    /** @return array{draft: array<string, mixed>, published: ?array<string, mixed>, published_at: ?string} */
    public static function load(object $tenant): array
    {
        $settings = json_decode((string) $tenant->settings, true) ?: [];
        $site = $settings['site'] ?? [];
        $fallback = self::defaults(self::templateKeyFor($tenant->business_type));

        return [
            'draft' => self::merge($fallback, $site['draft'] ?? []),
            'published' => isset($site['published']) ? self::merge($fallback, $site['published']) : null,
            'published_at' => $site['published_at'] ?? null,
        ];
    }

    /** Konfigurasi yang dilihat pengunjung: versi terbit, atau bawaan template bila belum pernah terbit. */
    public static function live(object $tenant): array
    {
        $loaded = self::load($tenant);

        return $loaded['published'] ?? self::defaults(self::templateKeyFor($tenant->business_type));
    }

    /** @param array<string, mixed> $draft */
    public static function saveDraft(object $tenant, array $draft): void
    {
        self::write($tenant, fn (array $site) => ['draft' => $draft] + $site);
    }

    public static function publish(object $tenant): void
    {
        $draft = self::load($tenant)['draft'];
        self::write($tenant, fn (array $site) => ['published' => $draft, 'published_at' => now()->toIso8601String()] + $site);
    }

    /** @param \Closure(array<string, mixed>): array<string, mixed> $change */
    private static function write(object $tenant, \Closure $change): void
    {
        $fresh = DB::table('tenants')->where('id', $tenant->id)->lockForUpdate()->value('settings');
        $settings = json_decode((string) $fresh, true) ?: [];
        $settings['site'] = $change($settings['site'] ?? []) + ($settings['site'] ?? []);
        DB::table('tenants')->where('id', $tenant->id)->update(['settings' => json_encode($settings), 'updated_at' => now()]);
    }

    /**
     * @param  array<string, mixed>  $base
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private static function merge(array $base, array $override): array
    {
        $merged = array_replace($base, array_intersect_key($override, $base));
        $known = array_keys(self::BLOCKS);
        $blocks = [];
        foreach ((array) ($merged['blocks'] ?? []) as $block) {
            if (isset($block['type']) && in_array($block['type'], $known, true) && ! isset($blocks[$block['type']])) {
                $blocks[$block['type']] = ['type' => $block['type'], 'visible' => (bool) ($block['visible'] ?? true)];
            }
        }
        foreach ($known as $type) {
            $blocks[$type] ??= ['type' => $type, 'visible' => false];
        }
        $merged['blocks'] = array_values($blocks);

        return $merged;
    }

    public static function socialUrl(string $network, string $handle): string
    {
        $handle = ltrim($handle, '@');

        return match ($network) {
            'instagram' => 'https://www.instagram.com/'.$handle, 'facebook' => 'https://www.facebook.com/'.$handle,
            'tiktok' => 'https://www.tiktok.com/@'.$handle, 'threads' => 'https://www.threads.net/@'.$handle,
            default => '#',
        };
    }

    public static function fontStack(string $font): string
    {
        return (self::FONTS[$font] ?? self::FONTS['sans'])['stack'];
    }

    public static function buttonRadius(string $style): string
    {
        return match ($style) {
            'square' => '4px', 'pill' => '999px',
            default => '10px',
        };
    }

    /** Warna teks tombol yang terbaca di atas warna merek. */
    public static function contrastInk(string $hex): string
    {
        $hex = ltrim($hex, '#');
        [$r, $g, $b] = [hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2))];

        return (0.299 * $r + 0.587 * $g + 0.114 * $b) > 160 ? '#16181d' : '#ffffff';
    }

    public static function showBadge(object $tenant): bool
    {
        return ! in_array($tenant->plan, config('rkasir.pro_plans'), true);
    }
}
