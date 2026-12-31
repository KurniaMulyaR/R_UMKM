<?php

namespace App\Http\Controllers;

use App\Support\Community;
use App\Support\SiteImages;
use Illuminate\Support\Facades\Storage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class CommunityController extends Controller
{
    private const AUTO_HIDE_REPORTS = 3;

    public function index(Request $request): View
    {
        $category = (string) $request->query('kategori', '');
        $kind = (string) $request->query('jenis', '');
        $search = trim((string) $request->query('q', ''));
        $posts = DB::table('community_posts')->where('status', '!=', 'hidden')->whereNull('room_id')
            ->when(isset(Community::CATEGORIES[$category]), fn ($q) => $q->where('category', $category))
            ->when(isset(Community::KINDS[$kind]), fn ($q) => $q->where('kind', $kind))
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w->where('title', 'like', '%'.addcslashes($search, '%_\\').'%')->orWhere('body', 'like', '%'.addcslashes($search, '%_\\').'%')))
            ->orderByDesc('is_pinned')->orderByDesc('last_activity_at')->paginate(20)->withQueryString();
        $announcements = DB::table('community_announcements')->where('is_published', true)->where('kind', 'announcement')->orderByDesc('published_at')->limit(3)->get();

        return view('community.index', [
            'posts' => $posts, 'announcements' => $announcements, 'category' => $category, 'kind' => $kind, 'search' => $search,
            'categories' => Community::CATEGORIES, 'kinds' => Community::KINDS, 'featureStates' => Community::FEATURE_STATES,
            'myPoints' => Community::points((string) auth()->id()), 'myBadges' => Community::badges((string) auth()->id()),
        ]);
    }

    public function board(Request $request): View
    {
        $items = DB::table('community_announcements')->where('is_published', true)->orderByDesc('published_at')->get()->groupBy('kind');

        return view('community.board', ['items' => $items, 'kinds' => Community::ANNOUNCEMENT_KINDS, 'bugStates' => Community::BUG_STATES]);
    }

    public function show(Request $request, string $id): View
    {
        $post = DB::table('community_posts')->where('id', $id)->first();
        $mod = $post !== null && Community::canModerate($post, auth()->id());
        abort_unless($post && ($mod || ($post->status !== 'hidden' && Community::canSee($post->room_id, auth()->id()))), 404);
        $replies = DB::table('community_replies')->where('post_id', $id)->when(! $mod, fn ($q) => $q->where('status', 'visible'))->orderBy('created_at')->get()->sortBy(fn ($r) => $r->id === $post->best_reply_id ? 0 : 1)->values();
        $allImages = DB::table('community_images')->where('post_id', $id)->get(['id', 'reply_id']);
        $images = $allImages->whereNull('reply_id')->pluck('id');
        $replyImages = $allImages->whereNotNull('reply_id')->groupBy('reply_id')->map(fn ($rows) => $rows->pluck('id'));
        $userIds = $replies->pluck('user_id')->push($post->user_id)->filter()->unique();
        $badges = $userIds->mapWithKeys(fn ($uid) => [$uid => Community::badges((string) $uid)])->all();
        $helpedByMe = DB::table('community_helpful')->where('user_id', auth()->id())->whereIn('reply_id', $replies->pluck('id'))->pluck('reply_id')->all();
        $votedByMe = DB::table('community_post_votes')->where('post_id', $id)->where('user_id', auth()->id())->exists();

        return view('community.show', [
            'post' => $post, 'replies' => $replies, 'images' => $images, 'replyImages' => $replyImages, 'modLevel' => $mod ? Community::moderatorLevel(auth()->id()) : null, 'badges' => $badges, 'helpedByMe' => $helpedByMe, 'votedByMe' => $votedByMe,
            'categories' => Community::CATEGORIES, 'kinds' => Community::KINDS, 'featureStates' => Community::FEATURE_STATES,
        ]);
    }

    public function create(Request $request): View
    {
        $room = (string) $request->query('ruang', '');
        $room = $room !== '' && Community::canSee($room, auth()->id()) ? DB::table('community_rooms')->where('id', $room)->first() : null;

        return view('community.create', ['categories' => Community::CATEGORIES, 'kinds' => Community::KINDS, 'room' => $room]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'category' => ['required', 'in:'.implode(',', array_keys(Community::CATEGORIES))], 'kind' => ['required', 'in:'.implode(',', array_keys(Community::KINDS))],
            'title' => ['required', 'string', 'min:8', 'max:160'], 'body' => ['required', 'string', 'min:10', 'max:4000'], 'adult' => ['accepted'], 'room_id' => ['nullable', 'uuid'],
            'images' => ['nullable', 'array', 'max:3'], 'images.*' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:3072'], 'redacted' => ['nullable', 'boolean'],
        ], ['adult.accepted' => 'Centang pernyataan aturan komunitas dan usia dewasa.']);
        $files = array_values(array_filter((array) $request->file('images', [])));
        if ($files !== [] && ! $request->boolean('redacted')) {
            throw ValidationException::withMessages(['redacted' => 'Samarkan dulu data pelanggan, nomor telepon, dan angka penjualan pribadi di gambar, lalu centang pernyataannya.']);
        }
        $roomId = $data['room_id'] ?? null;
        abort_unless(Community::canSee($roomId, auth()->id()), 403, 'Kamu bukan anggota ruang ini.');
        $this->guard($data['title']."\n".$data['body'], 'community_posts', 'body', $data['body']);
        $tenant = $request->attributes->get('tenant');
        $id = (string) Str::uuid();
        DB::table('community_posts')->insert([
            'id' => $id, 'tenant_id' => $tenant->id, 'room_id' => $roomId, 'user_id' => auth()->id(), 'author_name' => Str::limit((string) auth()->user()->name, 80, ''), 'business_name' => $tenant->name,
            'category' => $data['category'], 'kind' => $data['kind'], 'title' => $data['title'], 'body' => $data['body'], 'feature_status' => $data['kind'] === 'feature' ? 'reviewing' : null,
            'has_disclaimer' => Community::needsDisclaimer($data['title']."\n".$data['body']), 'last_activity_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        foreach ($files as $file) {
            DB::table('community_images')->insert(['id' => (string) Str::uuid(), 'post_id' => $id, 'tenant_id' => $tenant->id, 'path' => SiteImages::store($tenant->id, $file, 'komunitas', 1200), 'created_at' => now()]);
        }

        return redirect()->route('community.show', $id)->with('success', 'Tulisan terkirim.');
    }

    public function reply(Request $request, string $id): RedirectResponse
    {
        $post = DB::table('community_posts')->where('id', $id)->where('status', 'open')->first();
        abort_unless($post && Community::canSee($post->room_id, auth()->id()), 404);
        $data = $request->validate(['body' => ['required', 'string', 'min:3', 'max:3000'], 'images' => ['nullable', 'array', 'max:2'], 'images.*' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:3072'], 'redacted' => ['nullable', 'boolean']]);
        $files = array_values(array_filter((array) $request->file('images', [])));
        if ($files !== [] && ! $request->boolean('redacted')) {
            throw ValidationException::withMessages(['redacted' => 'Samarkan dulu data pelanggan, nomor telepon, dan angka penjualan pribadi di gambar, lalu centang pernyataannya.']);
        }
        $this->guard($data['body'], 'community_replies', 'body', $data['body']);
        $tenant = $request->attributes->get('tenant');
        $replyId = (string) Str::uuid();
        DB::transaction(function () use ($post, $tenant, $data, $replyId): void {
            DB::table('community_replies')->insert([
                'id' => $replyId, 'post_id' => $post->id, 'tenant_id' => $tenant->id, 'user_id' => auth()->id(), 'author_name' => Str::limit((string) auth()->user()->name, 80, ''),
                'business_name' => $tenant->name, 'body' => $data['body'], 'has_disclaimer' => Community::needsDisclaimer($data['body']), 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('community_posts')->where('id', $post->id)->update(['reply_count' => DB::raw('reply_count + 1'), 'last_activity_at' => now()]);
        });

        foreach ($files as $file) {
            DB::table('community_images')->insert(['id' => (string) Str::uuid(), 'post_id' => $post->id, 'reply_id' => $replyId, 'tenant_id' => $tenant->id, 'path' => SiteImages::store($tenant->id, $file, 'komunitas', 1200), 'created_at' => now()]);
        }
        if ($post->user_id !== auth()->id()) {
            Community::notify($post->user_id, 'reply', $post->id, Str::limit((string) auth()->user()->name, 40, '').' membalas tulisanmu: '.$post->title);
        }

        return back()->with('success', 'Balasan terkirim.');
    }

    /** Penanya menandai jawaban terbaik; tidak boleh jawaban sendiri. */
    public function best(Request $request, string $id, string $replyId): RedirectResponse
    {
        $post = DB::table('community_posts')->where('id', $id)->where('kind', 'question')->first();
        abort_unless($post && Community::canSee($post->room_id, auth()->id()), 404);
        abort_unless($post->user_id === auth()->id(), 403, 'Hanya penanya yang bisa menandai jawaban terbaik.');
        $reply = DB::table('community_replies')->where('id', $replyId)->where('post_id', $id)->where('status', 'visible')->first();
        abort_unless($reply, 404);
        if ($reply->user_id === auth()->id()) {
            throw ValidationException::withMessages(['reply' => 'Jawaban sendiri tidak bisa ditandai terbaik.']);
        }
        DB::table('community_posts')->where('id', $id)->update(['best_reply_id' => $post->best_reply_id === $replyId ? null : $replyId, 'updated_at' => now()]);
        if ($post->best_reply_id !== $replyId) {
            Community::notify($reply->user_id, 'best', $id, 'Jawabanmu dipilih sebagai jawaban terbaik: '.$post->title);
        }

        return back()->with('success', $post->best_reply_id === $replyId ? 'Tanda jawaban terbaik dicabut.' : 'Jawaban ditandai terbaik.');
    }

    public function helpful(Request $request, string $replyId): RedirectResponse
    {
        $reply = DB::table('community_replies')->where('id', $replyId)->where('status', 'visible')->first();
        abort_unless($reply && Community::canSee(DB::table('community_posts')->where('id', $reply->post_id)->value('room_id'), auth()->id()), 404);
        if ($reply->user_id === auth()->id()) {
            throw ValidationException::withMessages(['reply' => 'Jawaban sendiri tidak bisa diberi tanda membantu.']);
        }
        DB::transaction(function () use ($reply): void {
            $inserted = DB::table('community_helpful')->insertOrIgnore(['reply_id' => $reply->id, 'user_id' => auth()->id(), 'created_at' => now()]);
            if ($inserted) {
                DB::table('community_replies')->where('id', $reply->id)->increment('helpful_count');
            } else {
                DB::table('community_helpful')->where('reply_id', $reply->id)->where('user_id', auth()->id())->delete();
                DB::table('community_replies')->where('id', $reply->id)->where('helpful_count', '>', 0)->decrement('helpful_count');
            }
        });

        return back();
    }

    public function vote(Request $request, string $id): RedirectResponse
    {
        $post = DB::table('community_posts')->where('id', $id)->where('kind', 'feature')->where('status', '!=', 'hidden')->first();
        abort_unless($post && Community::canSee($post->room_id, auth()->id()), 404);
        DB::transaction(function () use ($post): void {
            if (DB::table('community_post_votes')->insertOrIgnore(['post_id' => $post->id, 'user_id' => auth()->id(), 'created_at' => now()])) {
                DB::table('community_posts')->where('id', $post->id)->increment('vote_count');
            } else {
                DB::table('community_post_votes')->where('post_id', $post->id)->where('user_id', auth()->id())->delete();
                DB::table('community_posts')->where('id', $post->id)->where('vote_count', '>', 0)->decrement('vote_count');
            }
        });

        return back();
    }

    public function report(Request $request, string $type, string $id): RedirectResponse
    {
        abort_unless(in_array($type, ['post', 'reply'], true), 404);
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:300']]);
        $target = DB::table($type === 'post' ? 'community_posts' : 'community_replies')->where('id', $id)->first();
        abort_unless($target, 404);
        $roomId = $type === 'post' ? $target->room_id : DB::table('community_posts')->where('id', $target->post_id)->value('room_id');
        abort_unless(Community::canSee($roomId, auth()->id()), 404);
        DB::table('community_reports')->insertOrIgnore([
            'id' => (string) Str::uuid(), 'subject_type' => $type, 'subject_id' => $id, 'reporter_user_id' => auth()->id(), 'reason' => $data['reason'], 'created_at' => now(), 'updated_at' => now(),
        ]);
        $reporters = DB::table('community_reports')->where('subject_type', $type)->where('subject_id', $id)->where('status', 'open')->count();
        if ($reporters >= self::AUTO_HIDE_REPORTS) {
            DB::table($type === 'post' ? 'community_posts' : 'community_replies')->where('id', $id)->update(['status' => 'hidden', 'updated_at' => now()]);
        }

        return back()->with('success', 'Laporan diterima. Moderator akan memeriksa.');
    }

    public function destroy(Request $request, string $id): RedirectResponse
    {
        $post = DB::table('community_posts')->where('id', $id)->first();
        abort_unless($post && $post->user_id === auth()->id(), 403);
        DB::table('community_posts')->where('id', $id)->update(['status' => 'hidden', 'updated_at' => now()]);

        return redirect()->route('community.index')->with('success', 'Tulisan dihapus.');
    }

    /** Gambar tulisan hanya tampil bila tulisannya terlihat bagi yang meminta (anggota ruang untuk ruang privat). */
    public function image(string $id)
    {
        $image = DB::table('community_images')->where('id', $id)->first();
        $post = $image ? DB::table('community_posts')->where('id', $image->post_id)->first() : null;
        abort_unless($post && (Community::canModerate($post, auth()->id()) || ($post->status !== 'hidden' && Community::canSee($post->room_id, auth()->id()))), 404);
        if ($image->reply_id !== null && ! Community::canModerate($post, auth()->id())) {
            abort_unless(DB::table('community_replies')->where('id', $image->reply_id)->where('status', 'visible')->exists(), 404);
        }
        abort_unless(Storage::disk('local')->exists($image->path), 404);

        return Storage::disk('local')->response($image->path, null, ['X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, max-age=3600']);
    }

    private function guard(string $text, string $table, string $column, string $body): void
    {
        $problem = Community::screen($text);
        if ($problem === null && DB::table($table)->where('user_id', auth()->id())->where($column, $body)->where('created_at', '>=', now()->subMinutes(10))->exists()) {
            $problem = 'Tulisan yang sama sudah dikirim barusan.';
        }
        if ($problem !== null) {
            throw ValidationException::withMessages(['body' => $problem]);
        }
    }
}
