<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Perencana iklan Meta mode "bantu siapkan": preset per jenis usaha, perkiraan hasil, materi iklan, dan saran sederhana.
 * Iklan sendiri dibuat dan dibayar pemilik langsung di Meta Ads Manager.
 */
class AdPlanner
{
    public const OBJECTIVES = ['whatsapp' => 'Lebih banyak chat WhatsApp', 'visit' => 'Kunjungan ke toko', 'sales' => 'Penjualan'];

    public const STATUSES = ['draft' => 'Draf', 'ready' => 'Siap tayang', 'running' => 'Tayang', 'paused' => 'Dijeda', 'stopped' => 'Dihentikan'];

    public const ADS_MANAGER_URL = 'https://adsmanager.facebook.com/adsmanager/manage/campaigns';

    /** Asumsi kasar untuk perkiraan; bukan janji Meta dan bergantung pada area, materi, dan musim. */
    public const ASSUMED_CPM = 20000;

    public const ASSUMED_CTR = 0.01;

    public const ASSUMED_RESULT_RATE = 0.10;

    /** @return array<string, array{label: string, objective: string, daily_budget: int, age_min: int, age_max: int, interests: string, radius: string}> */
    public static function presets(): array
    {
        return [
            'warung' => ['label' => 'Warung / kelontong', 'objective' => 'whatsapp', 'daily_budget' => 25000, 'age_min' => 22, 'age_max' => 55, 'interests' => 'Belanja kebutuhan rumah tangga, Ibu rumah tangga', 'radius' => 'Radius 3 km dari toko'],
            'makanan' => ['label' => 'Makanan & minuman', 'objective' => 'whatsapp', 'daily_budget' => 30000, 'age_min' => 18, 'age_max' => 45, 'interests' => 'Kuliner, Pesan antar makanan, Kafe', 'radius' => 'Radius 5 km dari toko'],
            'elektronik' => ['label' => 'Elektronik & HP', 'objective' => 'sales', 'daily_budget' => 50000, 'age_min' => 18, 'age_max' => 45, 'interests' => 'Gadget, Elektronik, Belanja online', 'radius' => 'Radius 10 km dari toko'],
            'umum' => ['label' => 'Toko umum', 'objective' => 'visit', 'daily_budget' => 25000, 'age_min' => 18, 'age_max' => 55, 'interests' => '', 'radius' => 'Radius 5 km dari toko'],
        ];
    }

    public static function presetKeyFor(?string $businessType): string
    {
        return match ($businessType) {
            'grocery' => 'warung', 'food', 'catering' => 'makanan', 'electronics', 'phone' => 'elektronik',
            default => 'umum',
        };
    }

    /** @return array{days: int, total: float, reach: array{0: int, 1: int}, results: array{0: int, 1: int}} */
    public static function estimate(float $dailyBudget, int $days, string $objective): array
    {
        $total = $dailyBudget * $days;
        $impressions = $total / self::ASSUMED_CPM * 1000;
        $reach = $impressions / 2;
        $results = $objective === 'visit' ? $impressions * self::ASSUMED_CTR * 0.5 : $impressions * self::ASSUMED_CTR * self::ASSUMED_RESULT_RATE;

        return ['days' => $days, 'total' => $total, 'reach' => [(int) round($reach * 0.5), (int) round($reach * 1.5)], 'results' => [(int) round($results * 0.5), (int) round($results * 1.5)]];
    }

    public static function trackingCode(): string
    {
        return 'IKL-'.strtoupper(Str::random(5));
    }

    public static function whatsappLink(?string $phone, string $text): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone) ?? '';
        if ($digits === '') {
            return null;
        }
        if (str_starts_with($digits, '0')) {
            $digits = '62'.substr($digits, 1);
        }

        return 'https://wa.me/'.$digits.'?text='.rawurlencode($text);
    }

    /** @return array{headline: string, text: string} */
    public static function creative(string $storeName, ?string $productName, ?float $price, string $objective, ?string $voucher): array
    {
        $subject = $productName ?: 'produk pilihan kami';
        $priceText = $price ? ' mulai Rp '.number_format($price, 0, ',', '.') : '';
        $cta = match ($objective) {
            'whatsapp' => 'Chat kami sekarang lewat WhatsApp untuk pesan atau tanya stok.',
            'visit' => 'Mampir langsung ke toko kami, stok tersedia.',
            default => 'Pesan sekarang selagi stok masih ada.',
        };
        $promo = $voucher ? ' Pakai kode '.$voucher.' untuk potongan harga.' : '';

        return ['headline' => Str::limit($subject.$priceText, 80, ''), 'text' => $storeName.' menyediakan '.$subject.$priceText.'. '.$cta.$promo];
    }

    /**
     * Saran berbasis aturan sederhana (bukan AI) dari biaya dan hasil sejauh ini.
     */
    public static function advice(float $spend, float $attributedSales, int $chats, int $daysRunning): string
    {
        if ($spend <= 0) {
            return 'Belum ada data biaya. Isi biaya harian dari Ads Manager agar iklan bisa dinilai.';
        }
        $roas = $attributedSales / $spend;
        if ($daysRunning >= 3 && $attributedSales <= 0 && $chats === 0) {
            return 'Belum ada chat atau penjualan terlacak setelah '.$daysRunning.' hari. Pertimbangkan menghentikan iklan atau mengganti foto dan teks.';
        }
        if ($roas >= 3) {
            return 'Hasil baik: setiap Rp 1 biaya iklan menghasilkan Rp '.number_format($roas, 1, ',', '.').' penjualan. Pertimbangkan menaikkan anggaran bertahap sekitar 20%.';
        }
        if ($roas < 1 && $attributedSales > 0) {
            return 'Penjualan terlacak masih di bawah biaya iklan. Perbaiki materi atau persempit target sebelum menambah anggaran.';
        }

        return 'Iklan berjalan wajar. Pantau beberapa hari lagi sebelum mengubah anggaran.';
    }
}
