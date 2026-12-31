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

    /** 'staff' bagi admin panel dengan izin tulis komunitas, 'senior' bagi pengguna senior yang ditunjuk, selain itu null. */
    public static function moderatorLevel(?string $userId): ?string
    {
        if ($userId === null) {
            return null;
        }
        $user = DB::table('users')->where('id', $userId)->first(['is_platform_admin', 'platform_role']);
        if ($user && $user->is_platform_admin && PlatformRoles::allows(PlatformRoles::roleOf($user), 'community', true)) {
            return 'staff';
        }

        return DB::table('community_moderators')->where('user_id', $userId)->exists() ? 'senior' : null;
    }

    /** Moderator boleh menindak tulisan terbuka; ruang privat hanya bagi anggotanya, atau tim R Tech bila tulisannya dilaporkan. */
    public static function canModerate(object $post, ?string $userId): bool
    {
        $level = self::moderatorLevel($userId);
        if ($level === null) {
            return false;
        }
        if ($post->room_id === null || self::canSee($post->room_id, $userId)) {
            return true;
        }
        if ($level !== 'staff') {
            return false;
        }
        $replyIds = DB::table('community_replies')->where('post_id', $post->id)->pluck('id');

        return DB::table('community_reports')->where(fn ($q) => $q->where(fn ($w) => $w->where('subject_type', 'post')->where('subject_id', $post->id))
            ->orWhere(fn ($w) => $w->where('subject_type', 'reply')->whereIn('subject_id', $replyIds)))->exists();
    }

    public static function notify(?string $userId, string $type, ?string $postId, string $text): void
    {
        if ($userId === null) {
            return;
        }
        $id = (string) \Illuminate\Support\Str::uuid();
        $text = \Illuminate\Support\Str::limit($text, 190, '…');
        DB::table('community_notifications')->insert(['id' => $id, 'user_id' => $userId, 'type' => $type, 'post_id' => $postId, 'text' => $text, 'created_at' => now()]);
        self::emailIfOptedIn($id, $userId, $postId, $text);
    }

    /** Email hanya untuk pengguna yang memilih ikut, paling banyak 5 per jam; gagal kirim tidak boleh mengganggu aksi pengguna. */
    private static function emailIfOptedIn(string $notificationId, string $userId, ?string $postId, string $text): void
    {
        $user = DB::table('users')->where('id', $userId)->first(['email', 'community_email_optin']);
        if (! $user || ! $user->community_email_optin || ! $user->email) {
            return;
        }
        $recent = DB::table('community_notifications')->where('user_id', $userId)->where('emailed_at', '>=', now()->subHour())->count();
        if ($recent >= 5) {
            return;
        }
        try {
            \Illuminate\Support\Facades\Mail::to($user->email)->send(new \App\Mail\CommunityNotificationMail($text, $postId ? route('community.show', $postId) : route('community.notifications'), route('community.notifications')));
            DB::table('community_notifications')->where('id', $notificationId)->update(['emailed_at' => now()]);
        } catch (\Throwable $exception) {
            \Illuminate\Support\Facades\Log::warning('Email notifikasi komunitas gagal: '.$exception->getMessage());
        }
    }

    /** Balasan resmi tim: disimpan, penulis tulisan diberi notifikasi dan pemilik tokonya dikabari lewat WhatsApp. */
    public static function postOfficialReply(object $post, string $body, ?string $userId): void
    {
        DB::transaction(function () use ($post, $body, $userId): void {
            DB::table('community_replies')->insert([
                'id' => (string) \Illuminate\Support\Str::uuid(), 'post_id' => $post->id, 'tenant_id' => $post->tenant_id, 'user_id' => $userId, 'author_name' => 'Tim R Kasir', 'business_name' => 'R Tech',
                'body' => $body, 'is_official' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('community_posts')->where('id', $post->id)->update(['reply_count' => DB::raw('reply_count + 1'), 'last_activity_at' => now()]);
        });
        $text = 'Tim R Kasir membalas tulisanmu: '.$post->title;
        self::notify($post->user_id, 'official', $post->id, $text);
        $setting = DB::table('whatsapp_settings')->where('tenant_id', $post->tenant_id)->first();
        if ($setting) {
            InboxNotifier::communityActivity($setting, $text);
        }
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
