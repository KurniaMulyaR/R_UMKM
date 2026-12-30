<?php

namespace App\Http\Controllers;

use App\Support\Community;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Kalender acara komunitas: tanya jawab daring dan kopdar kota. Tautan sesi daring hanya tampil bagi yang sudah mendaftar. */
class CommunityEventController extends Controller
{
    public function index(): View
    {
        $events = DB::table('community_events')->where('status', 'scheduled')->where('starts_at', '>=', now()->subHours(3))->orderBy('starts_at')->limit(40)->get();
        $counts = DB::table('community_event_rsvps')->whereIn('event_id', $events->pluck('id'))->selectRaw('event_id, count(*) as total')->groupBy('event_id')->pluck('total', 'event_id');
        $mine = DB::table('community_event_rsvps')->where('user_id', auth()->id())->whereIn('event_id', $events->pluck('id'))->pluck('event_id')->all();

        return view('community.events', ['events' => $events, 'counts' => $counts, 'mine' => $mine, 'kinds' => Community::EVENT_KINDS]);
    }

    public function toggle(Request $request, string $id): RedirectResponse
    {
        $event = DB::table('community_events')->where('id', $id)->where('status', 'scheduled')->first();
        abort_unless($event, 404);
        $userId = (string) auth()->id();
        $joined = DB::table('community_event_rsvps')->where('event_id', $id)->where('user_id', $userId)->exists();
        if ($joined) {
            DB::table('community_event_rsvps')->where('event_id', $id)->where('user_id', $userId)->delete();

            return back()->with('success', 'Pendaftaran dibatalkan.');
        }
        if (now()->greaterThan($event->starts_at)) {
            throw ValidationException::withMessages(['event' => 'Acara sudah dimulai.']);
        }
        DB::transaction(function () use ($event, $userId, $request): void {
            $taken = DB::table('community_event_rsvps')->where('event_id', $event->id)->lockForUpdate()->count();
            if ($event->capacity !== null && $taken >= $event->capacity) {
                throw ValidationException::withMessages(['event' => 'Kuota acara sudah penuh.']);
            }
            DB::table('community_event_rsvps')->insertOrIgnore(['event_id' => $event->id, 'user_id' => $userId, 'tenant_id' => $request->attributes->get('tenant')->id, 'created_at' => now()]);
        });

        return back()->with('success', 'Kamu terdaftar. Pengingat dikirim sehari sebelum acara.');
    }
}
