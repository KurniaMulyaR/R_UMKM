<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Aturan komunitas pengguna: kategori, penyaringan spam dan data pribadi, penanda "pendapat anggota", poin, dan lencana.
 */
class Community
{
    /** @var array<string, string> */
    public const CATEGORIES = [
        'cara-pakai' => 'Cara pakai R Kasir', 'warung' => 'Warung & kelontong', 'fnb' => 'Makanan & minuman', 'elektronik' => 'Elektronik',
        'jasa' => 'Jasa & usaha kecil', 'stok-pembukuan' => 'Stok & pembukuan', 'marketing' => 'Marketing & sosmed', 'ngobrol' => 'Ruang ngobrol umum',
    ];

    public const KINDS = ['question' => 'Pertanyaan', 'discussion' => 'Diskusi', 'feature' => 'Usulan fitur'];

    public const FEATURE_STATES = ['reviewing' => 'Ditinjau', 'planned' => 'Direncanakan', 'building' => 'Dikerjakan', 'done' => 'Selesai', 'declined' => 'Tidak diambil'];

    public const ANNOUNCEMENT_KINDS = ['announcement' => 'Pengumuman', 'release' => 'Catatan rilis', 'known_bug' => 'Bug diketahui'];

    public const BUG_STATES = ['investigating' => 'Diselidiki', 'fixing' => 'Diperbaiki', 'fixed' => 'Sudah beres'];

    public const RESOURCE_KINDS = ['guide' => 'Panduan', 'video' => 'Video pendek', 'template' => 'Templat'];

    public const EVENT_KINDS = ['online' => 'Tanya jawab daring', 'meetup' => 'Kopdar kota'];

    public const ROOM_KINDS = ['city' => 'Komunitas kota', 'niche' => 'Komunitas niche'];

    public const POINTS_RESOURCE = 5;

    public const POINTS_BEST_ANSWER = 10;

    public const POINTS_HELPFUL = 1;

    public const BEST_FOR_BADGE = 3;

    private const SENSITIVE = '/\b(pajak|pph|ppn|npwp|hukum|gugat|pidana|fatwa|syariah|riba|halal|haram|zakat|akad)\b/i';

    /** Mengembalikan pesan penolakan bila teks melanggar aturan, atau null bila aman. */
    public static function screen(string $text): ?string
    {
        if (preg_match_all('#https?://|www\.#i', $text) > 2) {
            return 'Terlalu banyak tautan. Maksimal 2 tautan per tulisan.';
        }
        if (preg_match('/(?<!\d)(?:\d[ \-]?){16}(?!\d)/', $text) || preg_match('/(?<!\d)(?:\+?62|0)8\d[\d\s.\-]{7,12}\d/', $text) || preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $text)) {
            return 'Jangan membagikan nomor telepon, email, atau nomor identitas. Samarkan data pelanggan dan penjualan pribadi.';
        }
        if (preg_match('/(.)\1{14,}/u', $text)) {
            return 'Tulisan terdeteksi sebagai spam.';
        }

        return null;
    }

    /** Anggota ruang privat yang ruangnya aktif. Tulisan tanpa ruang selalu terbuka. */
    public static function canSee(?string $roomId, ?string $userId): bool
    {
        if ($roomId === null) {
            return true;
        }

        return $userId !== null && DB::table('community_room_members')->join('community_rooms', 'community_rooms.id', '=', 'community_room_members.room_id')
            ->where('community_rooms.id', $roomId)->where('community_rooms.status', 'active')->where('community_room_members.user_id', $userId)->exists();
    }

    /** Tautan video hanya https dari penyedia video umum; tidak menerima skema lain. */
    public static function videoUrlValid(string $url): bool
    {
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));

        return ($parts['scheme'] ?? '') === 'https' && in_array(preg_replace('/^(www|m)\./', '', $host), ['youtube.com', 'youtu.be', 'vimeo.com', 'tiktok.com', 'instagram.com'], true);
    }

    /** Topik pajak, hukum, dan syariah diberi penanda "pendapat anggota, bukan nasihat resmi". */
    public static function needsDisclaimer(string $text): bool
    {
        return (bool) preg_match(self::SENSITIVE, $text);
    }

    public static function points(string $userId): int
    {
        $best = DB::table('community_posts')->join('community_replies', 'community_replies.id', '=', 'community_posts.best_reply_id')
            ->where('community_replies.user_id', $userId)->where('community_replies.status', 'visible')->count();
        $helpful = (int) DB::table('community_replies')->where('user_id', $userId)->where('status', 'visible')->sum('helpful_count');

        $resources = DB::table('community_resources')->where('user_id', $userId)->where('status', 'approved')->count();

        return $best * self::POINTS_BEST_ANSWER + $helpful * self::POINTS_HELPFUL + $resources * self::POINTS_RESOURCE;
    }

    /** @return list<string> */
    public static function badges(string $userId): array
    {
        $bestIn = fn (string $category): int => DB::table('community_posts')->join('community_replies', 'community_replies.id', '=', 'community_posts.best_reply_id')
            ->where('community_replies.user_id', $userId)->where('community_replies.status', 'visible')->where('community_posts.category', $category)->count();
        $badges = [];
        if ($bestIn('cara-pakai') >= self::BEST_FOR_BADGE) {
            $badges[] = 'Pakar Kasir';
        }
        if ($bestIn('stok-pembukuan') >= self::BEST_FOR_BADGE) {
            $badges[] = 'Jago Stok';
        }
        if ($bestIn('marketing') >= self::BEST_FOR_BADGE) {
            $badges[] = 'Jago Marketing';
        }
        if (self::points($userId) >= 50) {
            $badges[] = 'Warga Senior';
        }

        return $badges;
    }
}
