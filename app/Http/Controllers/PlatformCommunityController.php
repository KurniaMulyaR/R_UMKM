<?php

namespace App\Http\Controllers;

use App\Support\Community;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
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
            'pendingResources' => DB::table('community_resources')->where('status', 'pending')->orderBy('created_at')->limit(50)->get(),
            'events' => DB::table('community_events')->where('starts_at', '>=', now()->subDays(7))->orderBy('starts_at')->limit(30)->get(),
            'rooms' => DB::table('community_rooms')->where('status', '!=', 'closed')->orderByRaw("case when status = 'pending' then 0 else 1 end")->orderBy('created_at')->limit(50)->get(),
            'moderators' => DB::table('community_moderators')->join('users', 'users.id', '=', 'community_moderators.user_id')->select('users.id', 'users.name')->orderBy('users.name')->get(),
            'moderatorCandidates' => self::moderatorCandidates(),
            'resourceKinds' => Community::RESOURCE_KINDS, 'eventKinds' => Community::EVENT_KINDS,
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
        if (! empty($data['feature_status']) && $data['feature_status'] !== $post->feature_status) {
            $text = 'Usulan "'.$post->title.'" kini berstatus '.(Community::FEATURE_STATES[$data['feature_status']] ?? $data['feature_status']).'.';
            $watchers = DB::table('community_post_votes')->where('post_id', $id)->pluck('user_id')->push($post->user_id)->filter()->unique();
            foreach ($watchers as $watcher) {
                Community::notify((string) $watcher, 'feature', $id, $text);
            }
        }

        return back()->with('success', 'Tulisan diperbarui.');
    }

    public function officialReply(Request $request, string $id): RedirectResponse
    {
        $data = $request->validate(['body' => ['required', 'string', 'max:3000']]);
        $post = DB::table('community_posts')->where('id', $id)->first();
        abort_unless($post, 404);
        Community::postOfficialReply($post, $data['body'], auth()->id());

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

    public function reviewResource(Request $request, string $id): RedirectResponse
    {
        $data = $request->validate(['action' => ['required', 'in:approve,reject'], 'note' => ['nullable', 'string', 'max:300']]);
        if ($data['action'] === 'reject' && trim((string) ($data['note'] ?? '')) === '') {
            throw ValidationException::withMessages(['note' => 'Tulis alasan penolakan supaya pengirim bisa memperbaiki.']);
        }
        $updated = DB::table('community_resources')->where('id', $id)->where('status', 'pending')->update([
            'status' => $data['action'] === 'approve' ? 'approved' : 'rejected', 'review_note' => $data['note'] ?? null,
            'reviewed_by_user_id' => auth()->id(), 'reviewed_at' => now(), 'updated_at' => now(),
        ]);
        abort_unless($updated > 0, 404);

        return back()->with('success', $data['action'] === 'approve' ? 'Sumber daya disetujui.' : 'Sumber daya ditolak.');
    }

    public function storeEvent(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'kind' => ['required', 'in:'.implode(',', array_keys(Community::EVENT_KINDS))], 'title' => ['required', 'string', 'max:160'], 'description' => ['required', 'string', 'max:2000'],
            'starts_at' => ['required', 'date', 'after:now'], 'city' => ['nullable', 'string', 'max:80'], 'venue' => ['nullable', 'string', 'max:200'],
            'link' => ['nullable', 'url:https', 'max:300'], 'capacity' => ['nullable', 'integer', 'min:1', 'max:5000'],
        ]);
        if ($data['kind'] === 'meetup' && trim((string) ($data['city'] ?? '')) === '') {
            throw ValidationException::withMessages(['city' => 'Kopdar kota wajib mengisi kota.']);
        }
        if ($data['kind'] === 'online' && trim((string) ($data['link'] ?? '')) === '') {
            throw ValidationException::withMessages(['link' => 'Sesi daring wajib mengisi tautan https.']);
        }
        DB::table('community_events')->insert([
            'id' => (string) Str::uuid(), 'kind' => $data['kind'], 'title' => $data['title'], 'description' => $data['description'], 'city' => $data['city'] ?? null, 'venue' => $data['venue'] ?? null,
            'link' => $data['link'] ?? null, 'starts_at' => Carbon::parse($data['starts_at']), 'capacity' => $data['capacity'] ?? null, 'created_by_user_id' => auth()->id(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return back()->with('success', 'Acara dijadwalkan.');
    }

    public function cancelEvent(string $id): RedirectResponse
    {
        abort_unless(DB::table('community_events')->where('id', $id)->where('status', 'scheduled')->update(['status' => 'cancelled', 'updated_at' => now()]) > 0, 404);

        return back()->with('success', 'Acara dibatalkan.');
    }

    public function reviewRoom(Request $request, string $id): RedirectResponse
    {
        $data = $request->validate(['action' => ['required', 'in:approve,reject,close'], 'note' => ['nullable', 'string', 'max:300']]);
        $room = DB::table('community_rooms')->where('id', $id)->first();
        abort_unless($room, 404);
        if ($data['action'] === 'reject' && trim((string) ($data['note'] ?? '')) === '') {
            throw ValidationException::withMessages(['note' => 'Tulis alasan penolakan.']);
        }
        $allowed = ['approve' => 'pending', 'reject' => 'pending', 'close' => 'active'];
        abort_unless($room->status === $allowed[$data['action']], 404);
        DB::table('community_rooms')->where('id', $id)->update(['status' => $data['action'] === 'approve' ? 'active' : 'closed', 'review_note' => $data['note'] ?? null, 'updated_at' => now()]);

        return back()->with('success', 'Ruang diperbarui.');
    }

    /** Pengguna dengan poin cukup untuk lencana Warga Senior dan belum menjadi moderator. */
    private static function moderatorCandidates()
    {
        $already = DB::table('community_moderators')->pluck('user_id');

        return DB::table('community_replies')->whereNotNull('user_id')->whereNotIn('user_id', $already)->groupBy('user_id')->orderByRaw('count(*) desc')->limit(60)->pluck('user_id')
            ->filter(fn ($userId) => Community::points((string) $userId) >= 50)->take(20)
            ->map(fn ($userId) => DB::table('users')->where('id', $userId)->first(['id', 'name']))->filter()->values();
    }

    public function grantModerator(Request $request): RedirectResponse
    {
        $data = $request->validate(['user_id' => ['required', 'uuid']]);
        abort_unless(DB::table('users')->where('id', $data['user_id'])->exists(), 404);
        if (Community::points($data['user_id']) < 50) {
            throw ValidationException::withMessages(['user_id' => 'Hanya pengguna dengan lencana Warga Senior (50 poin) yang bisa ditunjuk.']);
        }
        DB::table('community_moderators')->insertOrIgnore(['user_id' => $data['user_id'], 'granted_by_user_id' => auth()->id(), 'created_at' => now()]);
        Community::notify($data['user_id'], 'moderator', null, 'Kamu ditunjuk sebagai moderator komunitas. Tombol moderasi muncul di halaman tulisan.');

        return back()->with('success', 'Moderator ditunjuk.');
    }

    public function revokeModerator(string $userId): RedirectResponse
    {
        DB::table('community_moderators')->where('user_id', $userId)->delete();

        return back()->with('success', 'Penunjukan moderator dicabut.');
    }
}
