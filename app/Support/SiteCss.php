<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * CSS tambahan untuk halaman toko (paket Pro). Tidak diizinkan: memuat sumber luar, skrip, tumpukan layar penuh,
 * serta menyembunyikan atau mengubah form pesanan, tautan laporan, dan lencana R Kasir.
 */
class SiteCss
{
    public const MAX_LENGTH = 4000;

    /** @throws InvalidArgumentException */
    public static function sanitize(string $css): string
    {
        $css = trim($css);
        if (mb_strlen($css) > self::MAX_LENGTH) {
            throw new InvalidArgumentException('CSS maksimal '.self::MAX_LENGTH.' karakter.');
        }
        $plain = preg_replace('#/\*.*?\*/#s', '', $css) ?? '';
        if (preg_match('/[<>\\\\]/', $plain) === 1) {
            throw new InvalidArgumentException('CSS tidak boleh memuat tanda < > atau garis miring terbalik.');
        }
        $lower = strtolower($plain);
        foreach (['@import', '@charset', '@font-face', '@namespace', '@document', '@supports', 'url(', 'image-set', 'src(', 'expression', 'javascript:', 'behavior', '-moz-binding', 'data:', 'attr('] as $banned) {
            if (str_contains($lower, $banned)) {
                throw new InvalidArgumentException('CSS memakai bagian yang tidak diizinkan: '.$banned);
            }
        }
        if (preg_match('/@(?!media\b)[a-z-]+/', $lower, $m) === 1) {
            throw new InvalidArgumentException('Aturan '.$m[0].' tidak diizinkan; hanya @media.');
        }
        if (preg_match('/position\s*:\s*(fixed|sticky)/', $lower) === 1) {
            throw new InvalidArgumentException('position fixed dan sticky tidak diizinkan.');
        }
        if (preg_match('/(?<![\w-])(form|input|details|summary|iframe|script|base|link|meta|html)(?![\w-])|madeby|order-|basket-|report|lapor|foot\b/', $lower, $m) === 1) {
            throw new InvalidArgumentException('Elemen atau kelas "'.$m[0].'" dikunci dan tidak boleh diubah lewat CSS.');
        }
        if (substr_count($plain, '{') !== substr_count($plain, '}')) {
            throw new InvalidArgumentException('Kurung kurawal CSS tidak seimbang.');
        }

        return $plain === '' ? '' : trim(preg_replace('/\s+/', ' ', $plain) ?? '');
    }
}
