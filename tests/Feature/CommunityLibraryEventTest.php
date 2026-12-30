<?php

namespace Tests\Feature;

use App\Support\Community;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class CommunityLibraryEventTest extends TestCase
{
    use RefreshDatabase;

    private function prepare(): void
    {
        $this->post('/setup', [
            'owner_name' => 'Pemilik Uji', 'business_name' => 'Warung Uji', 'business_type' => 'grocery',
            'phone' => '081234567890', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ])->assertRedirect(route('dashboard'));
        $this->post(route('staff.store'), ['name' => 'Kasir Satu', 'phone' => '081234567892', 'role' => 'cashier', 'password' => 'kasir12345', 'password_confirmation' => 'kasir12345'])->assertSessionHasNoErrors();
    }

    private function loginAs(string $identity, string $password): void
    {
        $this->post('/logout');
        $this->post('/login', ['identity' => $identity, 'password' => $password])->assertRedirect(route('dashboard'));
    }

    private function cashier(): void
    {
        $this->loginAs('081234567892', 'kasir12345');
    }

    private function admin(): void
    {
        DB::table('users')->where('phone', '081234567890')->update(['is_platform_admin' => true]);
        $this->loginAs('081234567890', 'rahasia123');
    }

    /** @return array<string, mixed> */
    private function template(array $over = []): array
    {
        return array_merge(['kind' => 'template', 'category' => 'warung', 'title' => 'Daftar harga contoh warung', 'description' => 'Contoh susunan daftar harga warung kelontong.',
            'body' => "Beras 5kg - Rp 65.000\nMinyak 1L - Rp 18.000\nGula 1kg - Rp 17.000", 'permission' => 1, 'adult' => 1], $over);
    }

    public function test_submission_needs_permission_and_review_before_it_shows(): void
    {
        $this->prepare();
        $this->cashier();
        $this->post(route('community.library.store'), $this->template(['permission' => null]))->assertSessionHasErrors('permission');
        $this->post(route('community.library.store'), $this->template())->assertSessionHasNoErrors();
        $id = (string) DB::table('community_resources')->value('id');
        $this->assertSame('pending', DB::table('community_resources')->value('status'));

        $this->get(route('community.library'))->assertOk()->assertSee('Menunggu pemeriksaan');
        $this->get(route('community.library.download', $id))->assertNotFound();
        $this->loginAs('081234567890', 'rahasia123');
        $this->get(route('community.library.show', $id))->assertNotFound();
        $this->get(route('community.library'))->assertOk()->assertDontSee('Daftar harga contoh warung');

        $this->admin();
        $this->get(route('platform.community'))->assertOk()->assertSee('Daftar harga contoh warung');
        $this->post(route('platform.community.resources.review', $id), ['action' => 'reject'])->assertSessionHasErrors('note');
        $this->post(route('platform.community.resources.review', $id), ['action' => 'approve'])->assertSessionHasNoErrors();

        $this->get(route('community.library'))->assertOk()->assertSee('Daftar harga contoh warung');
        $this->get(route('community.library.download', $id))->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff')->assertSee('Beras 5kg', false);
        $this->assertSame(1, (int) DB::table('community_resources')->where('id', $id)->value('use_count'));
        $this->post(route('platform.community.resources.review', $id), ['action' => 'reject', 'note' => 'x'])->assertNotFound();
    }

    public function test_rejected_item_shows_reason_to_owner_only_and_private_data_is_blocked(): void
    {
        $this->prepare();
        $this->cashier();
        $this->post(route('community.library.store'), $this->template(['body' => 'Hubungi saya di 081234567899 untuk daftar harga lengkapnya ya.']))->assertSessionHasErrors('body');
        $this->post(route('community.library.store'), $this->template())->assertSessionHasNoErrors();
        $id = (string) DB::table('community_resources')->value('id');
        $this->admin();
        $this->post(route('platform.community.resources.review', $id), ['action' => 'reject', 'note' => 'Terlalu mirip templat lain'])->assertSessionHasNoErrors();
        $this->cashier();
        $this->get(route('community.library'))->assertOk()->assertSee('Terlalu mirip templat lain');
        $this->get(route('community.library.show', $id))->assertOk();
        $this->loginAs('081234567890', 'rahasia123');
        $this->get(route('community.library.show', $id))->assertNotFound();
        $this->delete(route('community.library.destroy', $id))->assertForbidden();
        $this->cashier();
        $this->delete(route('community.library.destroy', $id))->assertRedirect(route('community.library'));
        $this->assertSame(0, DB::table('community_resources')->count());
    }

    public function test_video_needs_https_url_from_known_host_and_points_count_approved_only(): void
    {
        $this->prepare();
        $this->cashier();
        $video = ['kind' => 'video', 'category' => 'cara-pakai', 'title' => 'Cara retur barang di kasir', 'description' => 'Video singkat cara retur barang.', 'permission' => 1, 'adult' => 1];
        foreach (['http://youtube.com/watch?v=1', 'https://evil.example/x', 'javascript:alert(1)', ''] as $bad) {
            $this->post(route('community.library.store'), $video + ['url' => $bad])->assertSessionHasErrors('url');
        }
        $this->post(route('community.library.store'), $video + ['url' => 'https://www.youtube.com/watch?v=abc'])->assertSessionHasNoErrors();
        $id = (string) DB::table('community_resources')->value('id');
        $userId = (string) DB::table('users')->where('phone', '081234567892')->value('id');
        $this->assertSame(0, Community::points($userId));
        $this->assertNull(DB::table('community_resources')->value('body'));
        $this->admin();
        $this->post(route('platform.community.resources.review', $id), ['action' => 'approve'])->assertSessionHasNoErrors();
        $this->assertSame(Community::POINTS_RESOURCE, Community::points($userId));
        $this->get(route('community.library.show', $id))->assertOk()->assertSee('rel="noopener noreferrer nofollow"', false);
        $this->get(route('community.library.download', $id))->assertNotFound();
    }

    private function schedule(array $over = []): void
    {
        $this->post(route('platform.community.events.store'), array_merge(['kind' => 'online', 'title' => 'Tanya jawab stok', 'description' => 'Bahas stok opname.', 'starts_at' => now()->addDays(3)->format('Y-m-d\TH:i'),
            'link' => 'https://meet.example.com/abc'], $over))->assertSessionHasNoErrors();
    }

    public function test_events_rsvp_capacity_link_visibility_and_validation(): void
    {
        $this->prepare();
        $this->admin();
        $this->post(route('platform.community.events.store'), ['kind' => 'meetup', 'title' => 'Kopdar Bekasi', 'description' => 'Ngobrol.', 'starts_at' => now()->addDays(2)->format('Y-m-d\TH:i')])->assertSessionHasErrors('city');
        $this->post(route('platform.community.events.store'), ['kind' => 'online', 'title' => 'Sesi', 'description' => 'x', 'starts_at' => now()->addDay()->format('Y-m-d\TH:i'), 'link' => 'http://x.example'])->assertSessionHasErrors('link');
        $this->post(route('platform.community.events.store'), ['kind' => 'online', 'title' => 'Sesi', 'description' => 'x', 'starts_at' => now()->subDay()->format('Y-m-d\TH:i'), 'link' => 'https://x.example'])->assertSessionHasErrors('starts_at');
        $this->schedule(['capacity' => 1]);
        $id = (string) DB::table('community_events')->value('id');

        $this->cashier();
        $this->get(route('community.events'))->assertOk()->assertSee('Tanya jawab stok')->assertDontSee('meet.example.com');
        $this->post(route('community.events.toggle', $id))->assertSessionHasNoErrors();
        $this->get(route('community.events'))->assertOk()->assertSee('meet.example.com')->assertSee('Batalkan pendaftaran');

        $this->loginAs('081234567890', 'rahasia123');
        $this->post(route('community.events.toggle', $id))->assertSessionHasErrors('event');
        $this->assertSame(1, DB::table('community_event_rsvps')->count());
        $this->cashier();
        $this->post(route('community.events.toggle', $id))->assertSessionHasNoErrors();
        $this->assertSame(0, DB::table('community_event_rsvps')->count());
        $this->post(route('community.events.toggle', (string) Str::uuid()))->assertNotFound();
    }

    public function test_cancelled_and_started_events_cannot_be_joined_and_reminder_runs_once(): void
    {
        $this->prepare();
        $this->admin();
        $this->schedule(['title' => 'Acara besok', 'starts_at' => now()->addHours(10)->format('Y-m-d\TH:i')]);
        $this->schedule(['title' => 'Acara lusa', 'starts_at' => now()->addDays(4)->format('Y-m-d\TH:i')]);
        $soon = (string) DB::table('community_events')->where('title', 'Acara besok')->value('id');
        $later = (string) DB::table('community_events')->where('title', 'Acara lusa')->value('id');
        $this->cashier();
        $this->post(route('community.events.toggle', $soon))->assertSessionHasNoErrors();

        $this->artisan('community:event-reminders')->assertSuccessful();
        $this->assertNotNull(DB::table('community_events')->where('id', $soon)->value('reminder_sent_at'));
        $this->assertNull(DB::table('community_events')->where('id', $later)->value('reminder_sent_at'));
        $stamp = DB::table('community_events')->where('id', $soon)->value('reminder_sent_at');
        $this->travel(2)->minutes();
        $this->artisan('community:event-reminders')->assertSuccessful();
        $this->assertSame($stamp, DB::table('community_events')->where('id', $soon)->value('reminder_sent_at'));

        $this->admin();
        $this->post(route('platform.community.events.cancel', $later))->assertSessionHasNoErrors();
        $this->cashier();
        $this->post(route('community.events.toggle', $later))->assertNotFound();
        $this->get(route('community.events'))->assertOk()->assertDontSee('Acara lusa');
        DB::table('community_events')->where('id', $soon)->update(['starts_at' => now()->subHour()]);
        $this->loginAs('081234567890', 'rahasia123');
        $this->post(route('community.events.toggle', $soon))->assertSessionHasErrors('event');
    }
}
