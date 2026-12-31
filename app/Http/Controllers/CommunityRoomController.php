<?php

namespace App\Http\Controllers;

use App\Support\Community;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Ruang privat komunitas per kota atau niche: diminta pengguna, disetujui moderator, dimasuki dengan kode undangan. */
class CommunityRoomController extends Controller
{
    private const MAX_ROOMS_PER_USER = 3;

    public function index(): View
    {
        $rooms = DB::table('community_rooms')->join('community_room_members', 'community_room_members.room_id', '=', 'community_rooms.id')
            ->where('community_room_members.user_id', auth()->id())->where('community_rooms.status', '!=', 'closed')
            ->select('community_rooms.*', 'community_room_members.role')->orderBy('community_rooms.name')->get();

        return view('community.rooms', ['rooms' => $rooms, 'kinds' => Community::ROOM_KINDS]);
    }

    public function request(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'kind' => ['required', 'in:'.implode(',', array_keys(Community::ROOM_KINDS))], 'name' => ['required', 'string', 'min:5', 'max:80'],
            'label' => ['required', 'string', 'min:2', 'max:80'], 'description' => ['required', 'string', 'min:10', 'max:300'], 'adult' => ['accepted'],
        ], ['adult.accepted' => 'Centang pernyataan aturan komunitas dan usia dewasa.']);
        $problem = Community::screen($data['name']."\n".$data['description']);
        if ($problem !== null) {
            throw ValidationException::withMessages(['description' => $problem]);
        }
        $owned = DB::table('community_room_members')->join('community_rooms', 'community_rooms.id', '=', 'community_room_members.room_id')
            ->where('community_room_members.user_id', auth()->id())->where('community_room_members.role', 'owner')->where('community_rooms.status', '!=', 'closed')->count();
        if ($owned >= self::MAX_ROOMS_PER_USER) {
            throw ValidationException::withMessages(['name' => 'Maksimal '.self::MAX_ROOMS_PER_USER.' ruang aktif atau menunggu per pengguna.']);
        }
        $tenant = $request->attributes->get('tenant');
        $id = (string) Str::uuid();
        DB::transaction(function () use ($id, $data, $tenant): void {
            DB::table('community_rooms')->insert([
                'id' => $id, 'name' => $data['name'], 'description' => $data['description'], 'kind' => $data['kind'], 'label' => $data['label'], 'status' => 'pending',
                'invite_code' => self::newCode(), 'created_by_user_id' => auth()->id(), 'created_by_tenant_id' => $tenant->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('community_room_members')->insert(['room_id' => $id, 'user_id' => auth()->id(), 'tenant_id' => $tenant->id, 'role' => 'owner', 'created_at' => now()]);
        });

        return redirect()->route('community.rooms')->with('success', 'Permintaan ruang terkirim. Ruang aktif setelah disetujui moderator.');
    }

    public function join(Request $request): RedirectResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:12']]);
        $room = DB::table('community_rooms')->where('invite_code', strtoupper(trim($data['code'])))->where('status', 'active')->first();
        if (! $room) {
            throw ValidationException::withMessages(['code' => 'Kode undangan tidak ditemukan atau ruang belum aktif.']);
        }
        DB::table('community_room_members')->insertOrIgnore(['room_id' => $room->id, 'user_id' => auth()->id(), 'tenant_id' => $request->attributes->get('tenant')->id, 'role' => 'member', 'created_at' => now()]);

        return redirect()->route('community.rooms.show', $room->id)->with('success', 'Kamu bergabung di ruang '.$room->name.'.');
    }

    public function show(string $id): View
    {
        $room = DB::table('community_rooms')->where('id', $id)->first();
        abort_unless($room && Community::canSee($id, auth()->id()), 404);
        $posts = DB::table('community_posts')->where('room_id', $id)->where('status', '!=', 'hidden')->orderByDesc('is_pinned')->orderByDesc('last_activity_at')->paginate(20);
        $members = DB::table('community_room_members')->join('users', 'users.id', '=', 'community_room_members.user_id')->where('room_id', $id)
            ->select('users.id', 'users.name', 'community_room_members.role')->orderBy('community_room_members.created_at')->get();
        $isOwner = $members->contains(fn ($m) => $m->id === auth()->id() && $m->role === 'owner');

        return view('community.room', ['room' => $room, 'posts' => $posts, 'members' => $members, 'isOwner' => $isOwner, 'kinds' => Community::ROOM_KINDS, 'categories' => Community::CATEGORIES]);
    }

    public function regenerate(string $id): RedirectResponse
    {
        $this->ownedRoom($id);
        DB::table('community_rooms')->where('id', $id)->update(['invite_code' => self::newCode(), 'updated_at' => now()]);

        return back()->with('success', 'Kode undangan diganti. Kode lama tidak berlaku lagi.');
    }

    public function removeMember(string $id, string $userId): RedirectResponse
    {
        $this->ownedRoom($id);
        if ($userId === auth()->id()) {
            throw ValidationException::withMessages(['member' => 'Pemilik tidak bisa mengeluarkan diri sendiri. Gunakan tombol keluar.']);
        }
        DB::table('community_room_members')->where('room_id', $id)->where('user_id', $userId)->where('role', 'member')->delete();

        return back()->with('success', 'Anggota dikeluarkan.');
    }

    public function leave(string $id): RedirectResponse
    {
        $member = DB::table('community_room_members')->where('room_id', $id)->where('user_id', auth()->id())->first();
        abort_unless($member, 404);
        if ($member->role === 'owner') {
            throw ValidationException::withMessages(['member' => 'Pemilik tidak bisa keluar. Minta moderator menutup ruang bila tidak dipakai lagi.']);
        }
        DB::table('community_room_members')->where('room_id', $id)->where('user_id', auth()->id())->delete();

        return redirect()->route('community.rooms')->with('success', 'Kamu keluar dari ruang.');
    }

    private function ownedRoom(string $id): object
    {
        $room = DB::table('community_rooms')->where('id', $id)->where('status', 'active')->first();
        abort_unless($room && DB::table('community_room_members')->where('room_id', $id)->where('user_id', auth()->id())->where('role', 'owner')->exists(), 404);

        return $room;
    }

    private static function newCode(): string
    {
        do {
            $code = strtoupper(Str::random(10));
        } while (DB::table('community_rooms')->where('invite_code', $code)->exists());

        return $code;
    }
}
