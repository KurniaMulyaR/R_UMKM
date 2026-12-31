<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class CommunityModerationNotifyTest extends TestCase
{
    use RefreshDatabase;

    private function prepare(): void
    {
        Storage::fake('local');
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

    private function staff(): void
    {
        DB::table('users')->where('phone', '081234567890')->update(['is_platform_admin' => true]);
        $this->loginAs('081234567890', 'rahasia123');
    }

    private function userId(string $phone): string
    {
        return (string) DB::table('users')->where('phone', $phone)->value('id');
    }

    /** @param  array<string, mixed>  $extra */
    private function ask(string $title = 'Bagaimana cara retur barang?', string $kind = 'question', array $extra = []): string
    {
        $this->post(route('community.store'), array_merge(['category' => 'cara-pakai', 'kind' => $kind, 'title' => $title, 'body' => 'Mohon petunjuk caranya untuk: '.$title, 'adult' => 1], $extra))->assertSessionHasNoErrors();

        return (string) DB::table('community_posts')->where('title', $title)->value('id');
    }

    private function makeSenior(string $phone): void
    {
        $author = $this->userId('081234567892');
        $postId = (string) Str::uuid();
        $tenantId = (string) DB::table('tenants')->value('id');
        DB::table('community_posts')->insert(['id' => $postId, 'tenant_id' => $tenantId, 'user_id' => $author, 'author_name' => 'A', 'category' => 'ngobrol', 'kind' => 'discussion', 'title' => 'Seed untuk poin', 'body' => 'seed body text',
            'last_activity_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('community_replies')->insert(['id' => (string) Str::uuid(), 'post_id' => $postId, 'tenant_id' => $tenantId, 'user_id' => $this->userId($phone), 'author_name' => 'B', 'body' => 'balasan seed',
            'helpful_count' => 60, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_senior_moderator_needs_points_and_has_limited_powers(): void
    {
        $this->prepare();
        $this->one();
        $id = $this->ask();
        $this->staff();
        $two = $this->userId('081234567893');
        $this->post(route('platform.community.moderators.store'), ['user_id' => $two])->assertSessionHasErrors('user_id');
        $this->makeSenior('081234567893');
        $this->get(route('platform.community'))->assertOk()->assertSee('Kasir Dua');
        $this->post(route('platform.community.moderators.store'), ['user_id' => $two])->assertSessionHasNoErrors();
        $this->assertSame(1, DB::table('community_notifications')->where('user_id', $two)->where('type', 'moderator')->count());

        $this->two();
        $this->get(route('community.show', $id))->assertOk()->assertSee('Moderasi (pengguna senior)')->assertDontSee('Sematkan')->assertDontSee('Kirim balasan resmi');
        $this->post(route('community.mod.post', $id), ['action' => 'pin'])->assertForbidden();
        $this->post(route('community.mod.official', $id), ['body' => 'Balasan resmi palsu.'])->assertForbidden();
        $this->post(route('community.mod.post', $id), ['action' => 'lock'])->assertSessionHasNoErrors();
        $this->assertSame('locked', DB::table('community_posts')->where('id', $id)->value('status'));
        $this->post(route('community.mod.post', $id), ['action' => 'unlock']);
        $this->post(route('community.mod.post', $id), ['action' => 'hide'])->assertSessionHasNoErrors();
        $this->get(route('community.show', $id))->assertOk()->assertSee('Disembunyikan')->assertSee('Pulihkan');
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'community.post_hide')->count());

        $this->one();
        $this->get(route('community.show', $id))->assertNotFound();
        $this->post(route('community.mod.post', $id), ['action' => 'restore'])->assertNotFound();
        $this->two();
        $this->post(route('community.mod.post', $id), ['action' => 'restore'])->assertSessionHasNoErrors();
        $this->one();
        $this->get(route('community.show', $id))->assertOk();

        $this->staff();
        $this->delete(route('platform.community.moderators.destroy', $two))->assertSessionHasNoErrors();
        $this->two();
        $this->post(route('community.mod.post', $id), ['action' => 'hide'])->assertNotFound();
    }

    public function test_staff_pin_official_reply_and_reply_hiding(): void
    {
        $this->prepare();
        $this->one();
        $first = $this->ask('Pertanyaan pertama soal kasir');
        $second = $this->ask('Pertanyaan kedua soal kasir');
        $this->two();
        $this->post(route('community.reply', $first), ['body' => 'Balasan dari anggota lain.'])->assertSessionHasNoErrors();
        $replyId = (string) DB::table('community_replies')->value('id');
        $this->post(route('community.mod.post', $first), ['action' => 'hide'])->assertNotFound();

        $this->staff();
        $this->post(route('community.mod.post', $first), ['action' => 'pin'])->assertSessionHasNoErrors();
        $this->get(route('community.show', $first))->assertOk()->assertSee('Disematkan')->assertSee('Kirim balasan resmi');
        $this->post(route('community.mod.official', $first), ['body' => 'Silakan pakai menu Retur di halaman penjualan.'])->assertSessionHasNoErrors();
        $this->assertSame(1, DB::table('community_replies')->where('is_official', true)->count());
        $this->assertSame(2, (int) DB::table('community_posts')->where('id', $first)->value('reply_count'));
        $this->post(route('community.mod.reply', $replyId), ['action' => 'hide'])->assertSessionHasNoErrors();
        $this->assertSame(1, (int) DB::table('community_posts')->where('id', $first)->value('reply_count'));
        $this->post(route('community.mod.reply', $replyId), ['action' => 'hide'])->assertSessionHasNoErrors();
        $this->assertSame(1, (int) DB::table('community_posts')->where('id', $first)->value('reply_count'));
        $this->get(route('community.show', $first))->assertOk()->assertSee('Balasan ini disembunyikan')->assertSee('Pulihkan balasan');

        $this->one();
        $this->get(route('community.show', $first))->assertOk()->assertDontSee('Balasan dari anggota lain.')->assertSee('Silakan pakai menu Retur');
        $this->get(route('community.index'))->assertOk()->assertSeeInOrder(['Pertanyaan pertama soal kasir', 'Pertanyaan kedua soal kasir']);
        $this->assertSame(1, DB::table('community_notifications')->where('user_id', $this->userId('081234567892'))->where('type', 'official')->count());
    }

    public function test_room_posts_are_moderated_only_by_members_or_staff_after_a_report(): void
    {
        $this->prepare();
        $this->one();
        $this->post(route('community.rooms.request'), ['kind' => 'city', 'name' => 'Pedagang Bekasi', 'label' => 'Bekasi', 'description' => 'Ruang pengguna R Kasir di Bekasi.', 'adult' => 1])->assertSessionHasNoErrors();
        $room = (string) DB::table('community_rooms')->value('id');
        DB::table('community_rooms')->where('id', $room)->update(['status' => 'active']);
        $id = $this->ask('Tulisan di dalam ruang privat', 'discussion', ['room_id' => $room]);
        $this->makeSenior('081234567893');
        DB::table('community_moderators')->insert(['user_id' => $this->userId('081234567893'), 'created_at' => now()]);

        $this->two();
        $this->post(route('community.mod.post', $id), ['action' => 'hide'])->assertNotFound();
        $this->staff();
        $this->get(route('community.show', $id))->assertNotFound();
        $this->post(route('community.mod.post', $id), ['action' => 'hide'])->assertNotFound();

        DB::table('community_reports')->insert(['id' => (string) Str::uuid(), 'subject_type' => 'post', 'subject_id' => $id, 'reporter_user_id' => $this->userId('081234567892'), 'reason' => 'Tidak pantas',
            'created_at' => now(), 'updated_at' => now()]);
        $this->get(route('community.show', $id))->assertOk()->assertSee('Moderasi (tim R Tech)');
        $this->post(route('community.mod.post', $id), ['action' => 'hide'])->assertSessionHasNoErrors();
        $this->assertSame('hidden', DB::table('community_posts')->where('id', $id)->value('status'));
    }

    public function test_notifications_for_replies_best_answers_and_feature_status(): void
    {
        $this->prepare();
        $this->one();
        $question = $this->ask();
        $feature = $this->ask('Usulan fitur cetak ulang struk', 'feature');
        $this->post(route('community.reply', $question), ['body' => 'Balasan dari penanya sendiri.'])->assertSessionHasNoErrors();
        $this->assertSame(0, DB::table('community_notifications')->count());

        $this->two();
        $this->post(route('community.reply', $question), ['body' => 'Pakai menu Retur di halaman penjualan.'])->assertSessionHasNoErrors();
        $this->post(route('community.vote', $feature))->assertSessionHasNoErrors();
        $answerId = (string) DB::table('community_replies')->where('user_id', $this->userId('081234567893'))->value('id');

        $this->one();
        $this->get(route('community.index'))->assertOk()->assertSee('Notifikasi');
        $this->post(route('community.best', [$question, $answerId]))->assertSessionHasNoErrors();
        $this->get(route('community.notifications'))->assertOk()->assertSee('membalas tulisanmu');
        $this->assertSame(0, DB::table('community_notifications')->where('user_id', $this->userId('081234567892'))->whereNull('read_at')->count());

        $this->two();
        $this->get(route('community.notifications'))->assertOk()->assertSee('dipilih sebagai jawaban terbaik');

        $this->staff();
        $this->patch(route('platform.community.post', $feature), ['feature_status' => 'planned'])->assertSessionHasNoErrors();
        $this->patch(route('platform.community.post', $feature), ['feature_status' => 'planned'])->assertSessionHasNoErrors();
        $this->two();
        $this->get(route('community.notifications'))->assertOk()->assertSee('berstatus Direncanakan');
        $this->assertSame(1, DB::table('community_notifications')->where('user_id', $this->userId('081234567893'))->where('type', 'feature')->count());
        $this->one();
        $this->assertSame(1, DB::table('community_notifications')->where('user_id', $this->userId('081234567892'))->where('type', 'feature')->count());
    }

    public function test_images_need_redaction_pledge_and_follow_post_visibility(): void
    {
        $this->prepare();
        $this->one();
        $payload = ['category' => 'cara-pakai', 'kind' => 'question', 'title' => 'Struk saya tidak tercetak', 'body' => 'Ini tangkapan layar masalahnya.', 'adult' => 1];
        $this->post(route('community.store'), $payload + ['images' => [UploadedFile::fake()->image('a.png')]])->assertSessionHasErrors('redacted');
        $this->post(route('community.store'), $payload + ['redacted' => 1, 'images' => [UploadedFile::fake()->create('x.pdf', 10, 'application/pdf')]])->assertSessionHasErrors('images.0');
        $four = array_map(fn ($n) => UploadedFile::fake()->image("{$n}.png"), [1, 2, 3, 4]);
        $this->post(route('community.store'), $payload + ['redacted' => 1, 'images' => $four])->assertSessionHasErrors('images');
        $this->assertSame(0, DB::table('community_posts')->count());

        $this->post(route('community.store'), $payload + ['redacted' => 1, 'images' => [UploadedFile::fake()->image('a.png', 600, 400)]])->assertSessionHasNoErrors();
        $postId = (string) DB::table('community_posts')->value('id');
        $imageId = (string) DB::table('community_images')->value('id');
        $path = (string) DB::table('community_images')->value('path');
        Storage::disk('local')->assertExists($path);
        $this->get(route('community.show', $postId))->assertOk()->assertSee(route('community.image', $imageId), false);

        $this->two();
        $this->get(route('community.image', $imageId))->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->get(route('community.image', (string) Str::uuid()))->assertNotFound();
        $this->one();
        $this->delete(route('community.destroy', $postId));
        $this->two();
        $this->get(route('community.image', $imageId))->assertNotFound();
        $this->staff();
        $this->get(route('community.image', $imageId))->assertOk();
    }

    public function test_room_images_are_hidden_from_non_members(): void
    {
        $this->prepare();
        $this->one();
        $this->post(route('community.rooms.request'), ['kind' => 'city', 'name' => 'Pedagang Bekasi', 'label' => 'Bekasi', 'description' => 'Ruang pengguna R Kasir di Bekasi.', 'adult' => 1])->assertSessionHasNoErrors();
        $room = (string) DB::table('community_rooms')->value('id');
        DB::table('community_rooms')->where('id', $room)->update(['status' => 'active']);
        $this->post(route('community.store'), ['room_id' => $room, 'category' => 'ngobrol', 'kind' => 'discussion', 'title' => 'Gambar di ruang privat', 'body' => 'Tangkapan layar internal ruang.', 'adult' => 1, 'redacted' => 1,
            'images' => [UploadedFile::fake()->image('a.png')]])->assertSessionHasNoErrors();
        $imageId = (string) DB::table('community_images')->value('id');
        $this->get(route('community.image', $imageId))->assertOk();
        $this->two();
        $this->get(route('community.image', $imageId))->assertNotFound();
    }
}
