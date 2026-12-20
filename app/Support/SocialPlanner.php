<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Pembuat konten media sosial mode "Bagikan manual": caption per platform dari data produk, batas karakter, dan tautan buka-penulis.
 */
class SocialPlanner
{
    /** @var array<string, array{label: string, limit: int, hashtags: int}> */
    public const PLATFORMS = [
        'instagram' => ['label' => 'Instagram', 'limit' => 2200, 'hashtags' => 15],
        'facebook' => ['label' => 'Facebook', 'limit' => 5000, 'hashtags' => 5],
        'threads' => ['label' => 'Threads', 'limit' => 500, 'hashtags' => 3],
        'tiktok' => ['label' => 'TikTok', 'limit' => 2200, 'hashtags' => 8],
    ];

    public const STATUSES = ['draft' => 'Draf', 'scheduled' => 'Terjadwal', 'done' => 'Selesai'];

    public const TEMPLATES = [
        'promo' => 'Promo',
        'baru' => 'Produk baru',
        'stok' => 'Stok tersedia',
        'testimoni' => 'Ajakan beli',
    ];

    public static function trackingCode(): string
    {
        return 'SOS-'.strtoupper(Str::random(5));
    }

    /**
     * @param  array{product: ?string, price: ?float, stock: ?float, store: string, template: string, voucher: ?string}  $input
     * @return array{caption: string, hashtags: string}
     */
    public static function compose(array $input): array
    {
        $subject = $input['product'] ?: 'produk pilihan kami';
        $price = $input['price'] ? 'Harga Rp '.number_format($input['price'], 0, ',', '.').'. ' : '';
        $stock = ($input['stock'] !== null && $input['stock'] > 0 && $input['stock'] <= 10) ? 'Stok tinggal '.(int) $input['stock'].'. ' : '';
        $promo = $input['voucher'] ? 'Pakai kode '.$input['voucher'].' untuk potongan harga. ' : '';
        $opening = match ($input['template']) {
            'baru' => 'Baru hadir di '.$input['store'].': '.$subject.'!',
            'stok' => $subject.' sudah tersedia lagi di '.$input['store'].'.',
            'testimoni' => 'Sudah coba '.$subject.' dari '.$input['store'].'? Banyak yang suka.',
            default => 'Promo '.$subject.' di '.$input['store'].'!',
        };
        $caption = trim($opening.' '.$price.$stock.$promo.'Pesan lewat WhatsApp atau langsung datang ke toko.');
        $tags = array_values(array_filter(array_unique([
            '#'.Str::studly(Str::ascii($input['store'])), '#'.Str::studly(Str::ascii($subject)), '#umkm', '#belanjalokal', '#promo',
            '#dukungumkm', '#tokoonline', '#belanjahemat', '#produklokal', '#umkmindonesia',
        ]), fn ($tag) => strlen($tag) > 2 && strlen($tag) <= 40));

        return ['caption' => $caption, 'hashtags' => implode(' ', array_slice($tags, 0, 10))];
    }

    /** Teks final untuk satu platform: caption, tautan, kode, dan hashtag sebanyak yang pantas, dipotong sesuai batas. */
    public static function textFor(string $platform, object $post): string
    {
        $rule = self::PLATFORMS[$platform];
        $tags = array_slice(preg_split('/\s+/', trim((string) $post->hashtags), -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, $rule['hashtags']);
        $link = $post->link_url ? "\n\n".$post->link_url : '';
        $tail = $tags ? "\n\n".implode(' ', $tags) : '';

        return Str::limit($post->caption.$link.$tail, $rule['limit'], '');
    }

    /** Tautan membuka penulis posting milik platform bila tersedia. */
    public static function composerUrl(string $platform, string $text, ?string $link): string
    {
        return match ($platform) {
            'facebook' => 'https://www.facebook.com/sharer/sharer.php?u='.rawurlencode($link ?: 'https://www.facebook.com/').'&quote='.rawurlencode($text),
            'threads' => 'https://www.threads.net/intent/post?text='.rawurlencode($text),
            'tiktok' => 'https://www.tiktok.com/upload',
            default => 'https://www.instagram.com/',
        };
    }
}
