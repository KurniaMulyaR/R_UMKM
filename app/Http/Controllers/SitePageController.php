<?php

namespace App\Http\Controllers;

use App\Support\SitePages;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class SitePageController extends Controller
{
    public function index(Request $request): View
    {
        $tenant = $request->attributes->get('tenant');
        $edit = (string) $request->query('edit', '');

        return view('site.pages', [
            'pages' => DB::table('site_pages')->where('tenant_id', $tenant->id)->orderByDesc('updated_at')->get(),
            'editing' => $edit !== '' ? DB::table('site_pages')->where('tenant_id', $tenant->id)->where('id', $edit)->first() : null,
            'tenant' => $tenant,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        if (DB::table('site_pages')->where('tenant_id', $tenant->id)->count() >= SitePages::MAX_PAGES) {
            throw ValidationException::withMessages(['title' => 'Maksimal '.SitePages::MAX_PAGES.' halaman dan artikel.']);
        }
        $data = $this->validated($request, $tenant->id, null);
        DB::table('site_pages')->insert($data + ['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'created_at' => now(), 'updated_at' => now()]);

        return redirect()->route('site.pages')->with('success', 'Tersimpan. Halaman yang dipublikasikan langsung tampil di toko.');
    }

    public function update(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $page = DB::table('site_pages')->where('tenant_id', $tenant->id)->where('id', $id)->first();
        abort_unless($page !== null, 404);
        $data = $this->validated($request, $tenant->id, $id);
        if ($page->published_at !== null && $data['is_published']) {
            $data['published_at'] = $page->published_at;
        }
        DB::table('site_pages')->where('id', $id)->update($data + ['updated_at' => now()]);

        return redirect()->route('site.pages')->with('success', 'Perubahan disimpan.');
    }

    public function destroy(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        abort_unless(DB::table('site_pages')->where('tenant_id', $tenant->id)->where('id', $id)->delete() === 1, 404);

        return redirect()->route('site.pages')->with('success', 'Dihapus.');
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, string $tenantId, ?string $ignoreId): array
    {
        $request->merge(['slug' => Str::slug((string) ($request->input('slug') ?: $request->input('title')))]);
        $data = $request->validate([
            'type' => ['required', 'in:page,post'], 'title' => ['required', 'string', 'max:150'],
            'slug' => ['required', 'string', 'min:3', 'max:80', Rule::unique('site_pages', 'slug')->where('tenant_id', $tenantId)->ignore($ignoreId)],
            'excerpt' => ['nullable', 'string', 'max:200'], 'body' => ['required', 'string', 'max:20000'],
        ]);
        $published = $request->boolean('is_published');

        return ['type' => $data['type'], 'title' => trim(strip_tags($data['title'])), 'slug' => $data['slug'], 'excerpt' => isset($data['excerpt']) ? trim(strip_tags($data['excerpt'])) : null,
            'body' => $data['body'], 'is_published' => $published, 'published_at' => $published ? now() : null];
    }
}
