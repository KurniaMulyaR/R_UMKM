<?php

namespace App\Support;

/**
 * Pencocokan nama di nota pemasok dengan produk dan pemasok milik toko. Murni teks: tidak ada yang dipilih tanpa
 * ditampilkan ke pengguna, dan angka ukuran yang berbeda (500ml vs 1500ml) sengaja menurunkan skor.
 */
class ProductMatcher
{
    private const SUPPLIER_NOISE = ['pt', 'cv', 'ud', 'pd', 'toko', 'tb', 'tk', 'agen', 'grosir', 'distributor', 'dist', 'cabang'];

    public static function normalize(string $text): string
    {
        $text = mb_strtolower($text);
        $text = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text) ?? '';
        $text = preg_replace('/(\d)\s+(ml|l|ltr|g|gr|gram|kg|pcs|cm|mm|m)\b/u', '$1$2', $text) ?? '';

        return trim(preg_replace('/\s+/', ' ', $text) ?? '');
    }

    /** Skor 0 sampai 1. */
    public static function similarity(string $a, string $b): float
    {
        $na = self::normalize($a);
        $nb = self::normalize($b);
        if ($na === '' || $nb === '') {
            return 0.0;
        }
        if ($na === $nb) {
            return 1.0;
        }
        $ta = array_values(array_unique(explode(' ', $na)));
        $tb = array_values(array_unique(explode(' ', $nb)));
        $common = count(array_intersect($ta, $tb));
        $jaccard = $common / max(1, count(array_unique(array_merge($ta, $tb))));
        $containment = $common / max(1, min(count($ta), count($tb)));
        similar_text($na, $nb, $percent);
        $score = max($jaccard, $containment * 0.85, $percent / 100);
        if (str_contains($nb, $na) || str_contains($na, $nb)) {
            $score = max($score, 0.8);
        }
        $numbersA = array_values(array_filter($ta, fn (string $token) => preg_match('/\d/', $token) === 1));
        $numbersB = array_values(array_filter($tb, fn (string $token) => preg_match('/\d/', $token) === 1));
        sort($numbersA);
        sort($numbersB);
        if ($numbersA !== [] && $numbersB !== [] && $numbersA !== $numbersB) {
            $score = min($score, 0.55);
        }

        return round($score, 3);
    }

    /**
     * @param  iterable<object{id: string, name: string}>  $suppliers
     * @return array{id: string, name: string, score: float}|null
     */
    public static function matchSupplier(iterable $suppliers, string $name): ?array
    {
        $strip = fn (string $text): string => implode(' ', array_values(array_diff(explode(' ', self::normalize($text)), self::SUPPLIER_NOISE)));
        $needle = $strip($name);
        if ($needle === '') {
            return null;
        }
        $best = null;
        foreach ($suppliers as $supplier) {
            $score = self::similarity($needle, $strip((string) $supplier->name));
            if ($best === null || $score > $best['score']) {
                $best = ['id' => (string) $supplier->id, 'name' => (string) $supplier->name, 'score' => $score];
            }
        }

        return $best !== null && $best['score'] >= 0.7 ? $best : null;
    }

    /**
     * @param  list<array{id: string, label: string, sku: ?string}>  $catalog
     * @param  array<string, string>  $aliases  alias ternormalisasi => id varian (pilihan sebelumnya untuk pemasok ini)
     * @return list<array{id: string, label: string, score: float}>
     */
    public static function matchProducts(array $catalog, string $name, array $aliases = [], int $limit = 5): array
    {
        $normalized = self::normalize($name);
        $scored = [];
        foreach ($catalog as $row) {
            $score = self::similarity($name, $row['label']);
            if (($aliases[$normalized] ?? null) === $row['id'] || ($row['sku'] !== null && $row['sku'] !== '' && self::normalize($row['sku']) === $normalized)) {
                $score = 1.0;
            }
            if ($score >= 0.4) {
                $scored[] = ['id' => $row['id'], 'label' => $row['label'], 'score' => $score];
            }
        }
        usort($scored, fn (array $a, array $b) => [$b['score'], $a['label']] <=> [$a['score'], $b['label']]);

        return array_slice($scored, 0, $limit);
    }

    /**
     * Pilih otomatis hanya bila kandidat teratas jelas unggul.
     *
     * @param  list<array{id: string, label: string, score: float}>  $candidates
     */
    public static function autoPick(array $candidates): ?string
    {
        if ($candidates === []) {
            return null;
        }
        $top = $candidates[0];
        $second = $candidates[1]['score'] ?? 0.0;

        return $top['score'] >= 0.78 && ($top['score'] >= 1.0 || $top['score'] - $second >= 0.08) ? $top['id'] : null;
    }
}
