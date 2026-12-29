<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;

/** Halaman tambahan dan blog toko. Isi berupa teks biasa; tidak ada HTML dari pemilik yang dirender. */
class SitePages
{
    public const MAX_PAGES = 30;

    /** Paragraf dipisah baris kosong; paragraf yang diawali "## " menjadi subjudul. */
    public static function render(string $body): HtmlString
    {
        $html = '';
        foreach (preg_split('/\R{2,}/', trim($body)) ?: [] as $block) {
            $block = trim($block);
            if ($block === '') {
                continue;
            }
            $html .= str_starts_with($block, '## ') ? '<h2>'.e(substr($block, 3)).'</h2>' : '<p>'.nl2br(e($block)).'</p>';
        }

        return new HtmlString($html);
    }

    /** @return list<array{label: string, path: string}> */
    public static function navItems(string $tenantId): array
    {
        $rows = DB::table('site_pages')->where('tenant_id', $tenantId)->where('is_published', true)->orderBy('title')->get(['type', 'slug', 'title']);
        $items = $rows->where('type', 'page')->take(8)->map(fn ($r) => ['label' => $r->title, 'path' => '/halaman/'.$r->slug])->values()->all();
        if ($rows->where('type', 'post')->isNotEmpty()) {
            $items[] = ['label' => 'Blog', 'path' => '/blog'];
        }

        return $items;
    }
}
