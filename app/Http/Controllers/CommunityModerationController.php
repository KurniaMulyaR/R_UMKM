<?php

namespace App\Http\Controllers;

use App\Support\Community;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Tombol moderasi di halaman tulisan. Tim R Tech boleh semuanya; pengguna senior hanya menyembunyikan, memulihkan, dan mengunci. */
class CommunityModerationController extends Controller
{
    private const SENIOR_ACTIONS = ['hide', 'restore', 'lock', 'unlock'];

    public function post(Request $request, string $id): RedirectResponse
    {
        $data = $request->validate(['action' => ['required', 'in:hide,restore,lock,unlock,pin,unpin']]);
        $post = DB::table('community_posts')->where('id', $id)->first();
        abort_unless($post && Community::canModerate($post, auth()->id()), 404);
        $level = Community::moderatorLevel(auth()->id());
        abort_unless($level === 'staff' || in_array($data['action'], self::SENIOR_ACTIONS, true), 403);
        $update = match ($data['action']) {
            'hide' => ['status' => 'hidden'], 'restore', 'unlock' => ['status' => 'open'], 'lock' => ['status' => 'locked'], 'pin' => ['is_pinned' => true], 'unpin' => ['is_pinned' => false],
        };
        DB::table('community_posts')->where('id', $id)->update($update + ['updated_at' => now()]);
        $this->log($request, $post->tenant_id, 'community.post_'.$data['action'], 'community_post', $id);

        return back()->with('success', 'Tulisan diperbarui.');
    }

    public function reply(Request $request, string $replyId): RedirectResponse
    {
        $data = $request->validate(['action' => ['required', 'in:hide,restore']]);
        $reply = DB::table('community_replies')->where('id', $replyId)->first();
        $post = $reply ? DB::table('community_posts')->where('id', $reply->post_id)->first() : null;
        abort_unless($post && Community::canModerate($post, auth()->id()), 404);
        $target = $data['action'] === 'hide' ? 'hidden' : 'visible';
        if ($reply->status !== $target) {
            DB::transaction(function () use ($reply, $post, $target, $data): void {
                DB::table('community_replies')->where('id', $reply->id)->update(['status' => $target, 'updated_at' => now()]);
                DB::table('community_posts')->where('id', $post->id)->update(['reply_count' => DB::raw($data['action'] === 'hide' ? 'case when reply_count > 0 then reply_count - 1 else 0 end' : 'reply_count + 1')]);
            });
        }
        $this->log($request, $post->tenant_id, 'community.reply_'.$data['action'], 'community_reply', $replyId);

        return back()->with('success', 'Balasan diperbarui.');
    }

    public function official(Request $request, string $id): RedirectResponse
    {
        abort_unless(Community::moderatorLevel(auth()->id()) === 'staff', 403);
        $data = $request->validate(['body' => ['required', 'string', 'min:3', 'max:3000']]);
        $post = DB::table('community_posts')->where('id', $id)->first();
        abort_unless($post && $post->status !== 'hidden' && Community::canModerate($post, auth()->id()), 404);
        Community::postOfficialReply($post, $data['body'], auth()->id());
        $this->log($request, $post->tenant_id, 'community.official_reply', 'community_post', $id);

        return back()->with('success', 'Balasan resmi terkirim.');
    }

    private function log(Request $request, string $tenantId, string $action, string $subjectType, string $subjectId): void
    {
        DB::table('audit_logs')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'actor_user_id' => auth()->id(), 'action' => $action, 'subject_type' => $subjectType, 'subject_id' => $subjectId,
            'before' => null, 'after' => json_encode(['level' => Community::moderatorLevel(auth()->id())]), 'ip_address' => $request->ip(), 'occurred_at' => now()]);
    }
}
