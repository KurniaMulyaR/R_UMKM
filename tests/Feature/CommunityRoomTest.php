<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class CommunityRoomTest extends TestCase
{
    use RefreshDatabase;

    private function prepare(): void
    {
        $this->post('/setup', [
            'owner_name' => 'Pemilik Uji', 'business_name' => 'Warung Uji', 'business_type' => 'grocery',
            'phone' => '081234567890', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ])->assertRedirect(route('dashboard'));
        foreach (['081234567892' => 'Kasir Satu', '081234567893' => 'Kasir Dua'] as $phone => $name) {
            $this->post(route('staff.store'), ['name' => $name, 'phone' => $phone, 'role' => 'cashier', 'password' => 'kasir12345', 'password_confirmation' => 'kasir12345'])->assertSessionHasNoErrors();
        }
    }

    private function loginAs(string $identity, string $password): void
    {
        $this->post('/logout');
        $this->post('/login', ['identity' => $identity, 'password' => $password])->assertRedirect(route('dashboard'));
    }

    private function one(): void
    {
        $this->loginAs('081234567892', 'kasir12345');
    }

    private function two(): void
    {
        $this->loginAs('081234567893', 'kasir12345');
    }

    private function owner(): void
    {
        $this->loginAs('081234567890', 'rahasia123');
    }

    private function admin(): void
    {
        DB::table('users')->where('phone', '081234567890')->update(['is_platform_admin' => true]);
        $this->owner();
    }

    /** Kasir Satu meminta ruang, admin menyetujui, kembali sebagai Kasir Satu. */
    private function activeRoom(): string
    {
        $this->one();
        $this->post(route('community.rooms.request'), ['kind' => 'city', 'name' => 'Pedagang Bekasi', 'label' => 'Bekasi', 'description' => 'Ruang pengguna R Kasir di Bekasi.', 'adult' => 1])->assertSessionHasNoErrors();
        $id = (string) DB::table('community_rooms')->value('id');
        $this->admin();
        $this->post(route('platform.community.rooms.review', $id), ['action' => 'approve'])->assertSessionHasNoErrors();
        $this->one();

        return $id;
    }

    public function test_room_needs_approval_and_code_works_only_when_active(): void
    {
        $this->prepare();
        $this->one();
        $this->post(route('community.rooms.request'), ['kind' => 'city', 'name' => 'Pedagang Bekasi', 'label' => 'Bekasi', 'description' => 'Ruang pengguna R Kasir di Bekasi.'])->assertSessionHasErrors('adult');
        $this->post(route('community.rooms.request'), ['kind' => 'city', 'name' => 'Pedagang Bekasi', 'label' => 'Bekasi', 'description' => 'Hubungi 081234567899 untuk gabung ya.', 'adult' => 1])->assertSessionHasErrors('description');
        $this->post(route('community.rooms.request'), ['kind' => 'city', 'name' => 'Pedagang Bekasi', 'label' => 'Bekasi', 'description' => 'Ruang pengguna R Kasir di Bekasi.', 'adult' => 1])->assertSessionHasNoErrors();
        $room = DB::table('community_rooms')->first();
        $this->assertSame('pending', $room->status);
        $this->get(route('community.rooms'))->assertOk()->assertSee('Menunggu persetujuan moderator');
        $this->get(route('community.rooms.show', $room->id))->assertNotFound();

        $this->two();
        $this->post(route('community.rooms.join'), ['code' => $room->invite_code])->assertSessionHasErrors('code');

        $this->admin();
        $this->get(route('platform.community'))->assertOk()->assertSee('Pedagang Bekasi');
        $this->post(route('platform.community.rooms.review', $room->id), ['action' => 'reject'])->assertSessionHasErrors('note');
        $this->post(route('platform.community.rooms.review', $room->id), ['action' => 'approve'])->assertSessionHasNoErrors();
        $this->post(route('platform.community.rooms.review', $room->id), ['action' => 'approve'])->assertNotFound();

        $this->two();
        $this->post(route('community.rooms.join'), ['code' => 'SALAHSALAH'])->assertSessionHasErrors('code');
        $this->post(route('community.rooms.join'), ['code' => strtolower($room->invite_code)])->assertRedirect(route('community.rooms.show', $room->id));
        $this->get(route('community.rooms.show', $room->id))->assertOk()->assertSee('Pedagang Bekasi');
    }

    public function test_room_posts_are_invisible_to_non_members_everywhere(): void
    {
        $this->prepare();
        $room = $this->activeRoom();
        $this->post(route('community.store'), ['room_id' => $room, 'category' => 'ngobrol', 'kind' => 'feature', 'title' => 'Usulan khusus anggota ruang', 'body' => 'Isi usulan yang hanya untuk anggota.', 'adult' => 1])->assertSessionHasNoErrors();
        $postId = (string) DB::table('community_posts')->value('id');
        $this->assertSame($room, DB::table('community_posts')->where('id', $postId)->value('room_id'));
        $this->get(route('community.rooms.show', $room))->assertOk()->assertSee('Usulan khusus anggota ruang');
        $this->get(route('community.index'))->assertOk()->assertDontSee('Usulan khusus anggota ruang');

        $this->two();
        $this->get(route('community.index'))->assertOk()->assertDontSee('Usulan khusus anggota ruang');
        $this->get(route('community.show', $postId))->assertNotFound();
        $this->post(route('community.reply', $postId), ['body' => 'Saya ikut membalas.'])->assertNotFound();
        $this->post(route('community.vote', $postId))->assertNotFound();
        $this->post(route('community.report', ['post', $postId]), ['reason' => 'Tidak pantas'])->assertNotFound();
        $this->post(route('community.store'), ['room_id' => $room, 'category' => 'ngobrol', 'kind' => 'discussion', 'title' => 'Menyusup ke ruang orang', 'body' => 'Isi tulisan yang menyusup.', 'adult' => 1])->assertForbidden();
        $this->get(route('community.rooms.show', $room))->assertNotFound();
        $this->get(route('community.create', ['ruang' => $room]))->assertOk()->assertDontSee('Ruang privat:');
        $this->assertSame(0, DB::table('community_replies')->count());

        $this->post(route('community.rooms.join'), ['code' => (string) DB::table('community_rooms')->value('invite_code')])->assertSessionHasNoErrors();
        $this->get(route('community.show', $postId))->assertOk()->assertSee('Usulan khusus anggota ruang');
        $this->post(route('community.reply', $postId), ['body' => 'Saya ikut membalas.'])->assertSessionHasNoErrors();
        $this->post(route('community.vote', $postId))->assertSessionHasNoErrors();
        $this->assertSame(1, DB::table('community_replies')->count());
    }

    public function test_owner_manages_code_and_members_and_closed_rooms_lock_everyone_out(): void
    {
        $this->prepare();
        $room = $this->activeRoom();
        $code = (string) DB::table('community_rooms')->value('invite_code');
        $this->two();
        $this->post(route('community.rooms.join'), ['code' => $code])->assertSessionHasNoErrors();
        $twoId = (string) DB::table('users')->where('phone', '081234567893')->value('id');
        $this->post(route('community.rooms.regenerate', $room))->assertNotFound();
        $this->delete(route('community.rooms.remove', [$room, $twoId]))->assertNotFound();

        $this->one();
        $this->get(route('community.rooms.show', $room))->assertOk()->assertSee($code);
        $this->post(route('community.rooms.regenerate', $room))->assertSessionHasNoErrors();
        $this->assertNotSame($code, DB::table('community_rooms')->value('invite_code'));
        $this->owner();
        $this->post(route('community.rooms.join'), ['code' => $code])->assertSessionHasErrors('code');
        $this->one();
        $this->post(route('community.rooms.leave', $room))->assertSessionHasErrors('member');
        $this->delete(route('community.rooms.remove', [$room, (string) DB::table('users')->where('phone', '081234567892')->value('id')]))->assertSessionHasErrors('member');
        $this->delete(route('community.rooms.remove', [$room, $twoId]))->assertSessionHasNoErrors();
        $this->two();
        $this->get(route('community.rooms.show', $room))->assertNotFound();
        $this->post(route('community.rooms.join'), ['code' => (string) DB::table('community_rooms')->value('invite_code')])->assertSessionHasNoErrors();
        $this->post(route('community.rooms.leave', $room))->assertRedirect(route('community.rooms'));
        $this->post(route('community.rooms.leave', $room))->assertNotFound();

        $this->one();
        $this->post(route('community.store'), ['room_id' => $room, 'category' => 'ngobrol', 'kind' => 'discussion', 'title' => 'Tulisan sebelum ruang ditutup', 'body' => 'Isi tulisan sebelum ruang ditutup.', 'adult' => 1])->assertSessionHasNoErrors();
        $postId = (string) DB::table('community_posts')->value('id');
        $this->admin();
        $this->post(route('platform.community.rooms.review', $room), ['action' => 'close'])->assertSessionHasNoErrors();
        $this->one();
        $this->get(route('community.show', $postId))->assertNotFound();
        $this->get(route('community.rooms.show', $room))->assertNotFound();
        $this->post(route('community.rooms.join'), ['code' => (string) DB::table('community_rooms')->value('invite_code')])->assertSessionHasErrors('code');
    }

    public function test_room_requests_are_limited_per_user_and_unknown_ids_404(): void
    {
        $this->prepare();
        $this->one();
        foreach (['Ruang satu', 'Ruang dua', 'Ruang tiga'] as $name) {
            $this->post(route('community.rooms.request'), ['kind' => 'niche', 'name' => $name, 'label' => 'Warung', 'description' => 'Ruang untuk pemilik warung kelontong.', 'adult' => 1])->assertSessionHasNoErrors();
        }
        $this->post(route('community.rooms.request'), ['kind' => 'niche', 'name' => 'Ruang empat', 'label' => 'Warung', 'description' => 'Ruang untuk pemilik warung kelontong.', 'adult' => 1])->assertSessionHasErrors('name');
        $this->get(route('community.rooms.show', (string) Str::uuid()))->assertNotFound();
        $this->post(route('platform.community.rooms.review', (string) Str::uuid()), ['action' => 'approve'])->assertForbidden();
    }
}
