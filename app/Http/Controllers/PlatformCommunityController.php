<?php

namespace App\Http\Controllers;

use App\Support\Community;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

/** Moderasi komunitas dan pengumuman resmi oleh pengelola platform. */
class PlatformCommunityController extends Controller
{
    public function index(): View
    {
        $reports = DB::table('community_reports')->where('status', 'open')->orderBy('created_at')->get()->map(function ($report) {
            $row = DB::table($report->subject_type === 'post' ? 'community_posts' : 'community_replies')->where('id', $report->subject_id)->first();
            $report->excerpt = $row ? Str::limit((string) ($row->title ?? $row->body), 160) : '(sudah dihapus)';
            $report->subject_status = $row->status ?? 'hilang';
            $report->post_id = $report->subject_type === 'post' ? $report->subject_id : ($row->post_id ?? null);

            return $report;
        });

        return view('platform.community', [
            'reports' => $reports, 'announcements' => DB::table('community_announcements')->orderByDesc('created_at')->limit(30)->get(),
            'features' => DB::table('community_posts')->where('kind', 'feature')->where('status', '!=', 'hidden')->orderByDesc('vote_count')->limit(30)->get(),
            'kinds' => Community::ANNOUNCEMENT_KINDS, 'bugStates' => Community::BUG_STATES, 'featureStates' => Community::FEATURE_STATES,
        ]);
    }

    public function handleReport(Request $request, string $id): RedirectResponse
    {
        $data = $request->validate(['action' => ['required', 'in:hide,dismiss,restore']]);
        $report = DB::table('community_reports')->where('id', $id)->first();
        abort_unless($report, 404);
        $table = $report->subject_type === 'post' ? 'community_posts' : 'community_replies';
        DB::transaction(function () use ($report, $data, $table): void {
            if ($data['action'] === 'hide') {
                DB::table($table)->where('id', $report->subject_id)->update(['status' => 'hidden', 'updated_at' => now()]);
            } elseif ($data['action'] === 'restore' || $data['action'] === 'dismiss') {
                DB::table($table)->where('id', $report->subject_id)->where('status', 'hidden')->update(['status' => $report->subject_type === 'post' ? 'open' : 'visible', 'updated_at' => now()]);
            }
            DB::table('community_reports')->where('subject_type', $report->subject_type)->where('subject_id', $report->subject_id)->where('status', 'open')
                ->update(['status' => $data['action'] === 'hide' ? 'actioned' : 'dismissed', 'handled_by_user_id' => auth()->id(), 'handled_at' => now(), 'updated_at' => now()]);
        });

        return back()->with('success', 'Laporan ditangani.');
    }

    public function updatePost(Request $request, string $id): RedirectResponse
    {
        $data = $request->validate(['is_pinned' => ['nullable', 'boolean'], 'status' => ['nullable', 'in:open,locked,hidden'], 'feature_status' => ['nullable', 'in:'.implode(',', array_keys(Community::FEATURE_STATES))]]);
        $post = DB::table('community_posts')->where('id', $id)->first();
        abort_unless($post, 404);
        $update = ['updated_at' => now()];
        foreach (['status', 'feature_status'] as $field) {
            if (! empty($data[$field])) {
                $update[$field] = $data[$field];
            }
        }
        if ($request->has('is_pinned')) {
            $update['is_pinned'] = $request->boolean('is_pinned');
        }
        DB::table('community_posts')->where('id', $id)->update($update);

        return back()->with('success', 'Tulisan diperbarui.');
    }

    public function officialReply(Request $request, string $id): RedirectResponse
    {
        $data = $request->validate(['body' => ['required', 'string', 'max:3000']]);
        $post = DB::table('community_posts')->where('id', $id)->first();
        abort_unless($post, 404);
        DB::transaction(function () use ($post, $data): void {
            DB::table('community_replies')->insert([
                'id' => (string) Str::uuid(), 'post_id' => $post->id, 'tenant_id' => $post->tenant_id, 'user_id' => auth()->id(), 'author_name' => 'Tim R Kasir', 'business_name' => 'R Tech',
                'body' => $data['body'], 'is_official' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('community_posts')->where('id', $post->id)->update(['reply_count' => DB::raw('reply_count + 1'), 'last_activity_at' => now()]);
        });

        return back()->with('success', 'Balasan resmi terkirim.');
    }

    public function storeAnnouncement(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'kind' => ['required', 'in:'.implode(',', array_keys(Community::ANNOUNCEMENT_KINDS))], 'title' => ['required', 'string', 'max:160'], 'body' => ['required', 'string', 'max:4000'],
            'state' => ['nullable', 'in:'.implode(',', array_keys(Community::BUG_STATES))],
        ]);
        DB::table('community_announcements')->insert([
            'id' => (string) Str::uuid(), 'kind' => $data['kind'], 'title' => $data['title'], 'body' => $data['body'], 'state' => $data['kind'] === 'known_bug' ? ($data['state'] ?? 'investigating') : null,
            'is_published' => true, 'published_at' => now(), 'created_by_user_id' => auth()->id(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return back()->with('success', 'Diterbitkan di komunitas.');
    }

    public function updateAnnouncement(Request $request, string $id): RedirectResponse
    {
        $data = $request->validate(['is_published' => ['nullable', 'boolean'], 'state' => ['nullable', 'in:'.implode(',', array_keys(Community::BUG_STATES))]]);
        $update = ['updated_at' => now()];
        if ($request->has('is_published')) {
            $update['is_published'] = $request->boolean('is_published');
        }
        if (! empty($data['state'])) {
            $update['state'] = $data['state'];
        }
        abort_unless(DB::table('community_announcements')->where('id', $id)->update($update) > 0, 404);

        return back()->with('success', 'Diperbarui.');
    }
}
