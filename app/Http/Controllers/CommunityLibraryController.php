<?php

namespace App\Http\Controllers;

use App\Support\Community;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Perpustakaan sumber daya komunitas: panduan, video pendek, dan templat yang diperiksa moderator sebelum tampil. */
class CommunityLibraryController extends Controller
{
    public function index(Request $request): View
    {
        $kind = (string) $request->query('jenis', '');
        $category = (string) $request->query('kategori', '');
        $search = trim((string) $request->query('q', ''));
        $items = DB::table('community_resources')->where('status', 'approved')
            ->when(isset(Community::RESOURCE_KINDS[$kind]), fn ($q) => $q->where('kind', $kind))
            ->when(isset(Community::CATEGORIES[$category]), fn ($q) => $q->where('category', $category))
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w->where('title', 'like', '%'.addcslashes($search, '%_\\').'%')->orWhere('description', 'like', '%'.addcslashes($search, '%_\\').'%')))
            ->orderByDesc('use_count')->orderByDesc('reviewed_at')->paginate(18)->withQueryString();
        $mine = DB::table('community_resources')->where('user_id', auth()->id())->whereIn('status', ['pending', 'rejected'])->orderByDesc('created_at')->get();

        return view('community.library', [
            'items' => $items, 'mine' => $mine, 'kind' => $kind, 'category' => $category, 'search' => $search,
            'kinds' => Community::RESOURCE_KINDS, 'categories' => Community::CATEGORIES,
        ]);
    }

    public function create(): View
    {
        return view('community.library-create', ['kinds' => Community::RESOURCE_KINDS, 'categories' => Community::CATEGORIES]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'kind' => ['required', 'in:'.implode(',', array_keys(Community::RESOURCE_KINDS))], 'category' => ['required', 'in:'.implode(',', array_keys(Community::CATEGORIES))],
            'title' => ['required', 'string', 'min:8', 'max:160'], 'description' => ['required', 'string', 'min:10', 'max:400'],
            'body' => ['nullable', 'string', 'max:6000'], 'url' => ['nullable', 'string', 'max:300'], 'permission' => ['accepted'], 'adult' => ['accepted'],
        ], ['permission.accepted' => 'Centang izin pemakaian ulang oleh pengguna lain.', 'adult.accepted' => 'Centang pernyataan aturan komunitas dan usia dewasa.']);
        $body = trim((string) ($data['body'] ?? ''));
        $url = trim((string) ($data['url'] ?? ''));
        if ($data['kind'] === 'video') {
            if (! Community::videoUrlValid($url)) {
                throw ValidationException::withMessages(['url' => 'Isi tautan https dari YouTube, Vimeo, TikTok, atau Instagram.']);
            }
            $body = '';
        } else {
            $url = '';
            if (mb_strlen($body) < 30) {
                throw ValidationException::withMessages(['body' => 'Isi minimal 30 karakter.']);
            }
        }
        $problem = Community::screen($data['title']."\n".$data['description']."\n".$body);
        if ($problem === null && DB::table('community_resources')->where('user_id', auth()->id())->where('title', $data['title'])->where('created_at', '>=', now()->subDay())->exists()) {
            $problem = 'Sumber daya dengan judul yang sama sudah dikirim.';
        }
        if ($problem !== null) {
            throw ValidationException::withMessages(['body' => $problem]);
        }
        $tenant = $request->attributes->get('tenant');
        DB::table('community_resources')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'user_id' => auth()->id(), 'author_name' => Str::limit((string) auth()->user()->name, 80, ''), 'business_name' => $tenant->name,
            'kind' => $data['kind'], 'category' => $data['category'], 'title' => $data['title'], 'description' => $data['description'], 'body' => $body === '' ? null : $body, 'url' => $url === '' ? null : $url,
            'permission_granted' => true, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return redirect()->route('community.library')->with('success', 'Terkirim. Moderator akan memeriksa sebelum tampil di perpustakaan.');
    }

    public function show(string $id): View
    {
        $item = $this->visible($id);

        return view('community.library-show', ['item' => $item, 'kinds' => Community::RESOURCE_KINDS, 'categories' => Community::CATEGORIES]);
    }

    /** Templat diunduh sebagai teks biasa; hitungan pemakaian naik hanya untuk sumber daya yang sudah disetujui. */
    public function download(string $id): Response
    {
        $item = DB::table('community_resources')->where('id', $id)->where('status', 'approved')->whereIn('kind', ['template', 'guide'])->first();
        abort_unless($item && $item->body !== null, 404);
        DB::table('community_resources')->where('id', $id)->increment('use_count');

        return response($item->title."\n\n".$item->body."\n", 200, [
            'Content-Type' => 'text/plain; charset=UTF-8', 'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => 'attachment; filename="'.(Str::slug($item->title) ?: 'templat').'.txt"',
        ]);
    }

    public function destroy(string $id): RedirectResponse
    {
        $item = DB::table('community_resources')->where('id', $id)->first();
        abort_unless($item && $item->user_id === auth()->id(), 403);
        DB::table('community_resources')->where('id', $id)->delete();

        return redirect()->route('community.library')->with('success', 'Sumber daya dihapus.');
    }

    private function visible(string $id): object
    {
        $item = DB::table('community_resources')->where('id', $id)->first();
        abort_unless($item && ($item->status === 'approved' || $item->user_id === auth()->id()), 404);

        return $item;
    }
}
