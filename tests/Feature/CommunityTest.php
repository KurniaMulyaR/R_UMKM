<?php

namespace Tests\Feature;

use App\Support\Community;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CommunityTest extends TestCase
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

    private function owner(): void
    {
        $this->loginAs('081234567890', 'rahasia123');
    }

    private function cashier(string $phone = '081234567892'): void
    {
        $this->loginAs($phone, 'kasir12345');
    }

    private function ask(string $title = 'Bagaimana cara retur barang?', string $category = 'cara-pakai', string $kind = 'question', ?string $body = null): string
    {
        $body ??= 'Mohon petunjuk caranya untuk: '.$title;
        $this->post(route('community.store'), ['category' => $category, 'kind' => $kind, 'title' => $title, 'body' => $body, 'adult' => 1])->assertSessionHasNoErrors();

        return (string) DB::table('community_posts')->where('title', $title)->value('id');
    }

    public function test_posting_requires_adult_checkbox_and_blocks_spam_and_private_data(): void
    {
        $this->prepare();
        $this->owner();
        $base = ['category' => 'ngobrol', 'kind' => 'discussion', 'title' => 'Halo semuanya di sini', 'adult' => 1];
        $this->post(route('community.store'), ['body' => 'Salam kenal semuanya.'] + array_diff_key($base, ['adult' => 1]))->assertSessionHasErrors('adult');
        $this->post(route('community.store'), ['body' => 'Hubungi saya 0812-3456-7899 ya'] + $base)->assertSessionHasErrors('body');
        $this->post(route('community.store'), ['body' => 'NIK pelanggan 3201234567890001 bermasalah'] + $base)->assertSessionHasErrors('body');
        $this->post(route('community.store'), ['body' => 'cek http://a.com http://b.com http://c.com'] + $base)->assertSessionHasErrors('body');
        $this->assertSame(0, DB::table('community_posts')->count());
        $this->post(route('community.store'), ['body' => 'Salam kenal semuanya.'] + $base)->assertSessionHasNoErrors();
        $this->post(route('community.store'), ['body' => 'Salam kenal semuanya.'] + $base)->assertSessionHasErrors('body');
        $this->assertSame(1, DB::table('community_posts')->count());
    }

    public function test_sensitive_topics_get_member_opinion_flag(): void
    {
        $this->prepare();
        $this->owner();
        $id = $this->ask('Tarif pajak untuk warung berapa?', 'ngobrol', 'discussion', 'Mohon info soal pajak usaha kecil.');
        $this->get(route('community.show', $id))->assertOk()->assertSee('bukan nasihat resmi');
        $plain = $this->ask('Cara cetak struk bagaimana?');
        $this->get(route('community.show', $plain))->assertOk()->assertDontSee('bukan nasihat resmi');
    }

    public function test_best_answer_only_by_asker_never_own_and_earns_points_and_badge(): void
    {
        $this->prepare();
        $this->owner();
        $ids = [];
        foreach (['Pertanyaan kasir nomor satu', 'Pertanyaan kasir nomor dua', 'Pertanyaan kasir nomor tiga'] as $title) {
            $ids[] = $this->ask($title);
        }
        $this->cashier();
        $replyIds = [];
        foreach ($ids as $id) {
            $this->post(route('community.reply', $id), ['body' => 'Buka menu penjualan lalu pilih retur, urutan ke-'.count($replyIds)])->assertSessionHasNoErrors();
            $replyIds[$id] = (string) DB::table('community_replies')->where('post_id', $id)->value('id');
            $this->post(route('community.best', [$id, $replyIds[$id]]))->assertForbidden();
        }
        $cashierId = (string) DB::table('users')->where('phone', '081234567892')->value('id');
        $this->assertSame(0, Community::points($cashierId));

        $this->owner();
        foreach ($ids as $id) {
            $this->post(route('community.best', [$id, $replyIds[$id]]))->assertSessionHasNoErrors();
        }
        $this->assertSame(30, Community::points($cashierId));
        $this->assertContains('Pakar Kasir', Community::badges($cashierId));
        $this->get(route('community.show', $ids[0]))->assertOk()->assertSee('Jawaban terbaik');

        $this->post(route('community.reply', $ids[0]), ['body' => 'Saya jawab sendiri juga.']);
        $own = (string) DB::table('community_replies')->where('post_id', $ids[0])->where('body', 'Saya jawab sendiri juga.')->value('id');
        $this->post(route('community.best', [$ids[0], $own]))->assertSessionHasErrors('reply');
    }

    public function test_helpful_toggles_and_cannot_be_self_given(): void
    {
        $this->prepare();
        $this->owner();
        $id = $this->ask();
        $this->post(route('community.reply', $id), ['body' => 'Jawaban pemilik sendiri.']);
        $mine = (string) DB::table('community_replies')->where('post_id', $id)->value('id');
        $this->post(route('community.helpful', $mine))->assertSessionHasErrors('reply');
        $this->cashier();
        $this->post(route('community.reply', $id), ['body' => 'Jawaban kasir yang membantu.']);
        $reply = (string) DB::table('community_replies')->where('body', 'Jawaban kasir yang membantu.')->value('id');
        $this->owner();
        $this->post(route('community.helpful', $reply));
        $this->assertSame(1, (int) DB::table('community_replies')->where('id', $reply)->value('helpful_count'));
        $this->post(route('community.helpful', $reply));
        $this->assertSame(0, (int) DB::table('community_replies')->where('id', $reply)->value('helpful_count'));
    }

    public function test_feature_votes_toggle_and_only_apply_to_feature_posts(): void
    {
        $this->prepare();
        $this->owner();
        $feature = $this->ask('Mohon tambah mode gelap', 'cara-pakai', 'feature', 'Biar nyaman dipakai malam hari.');
        $question = $this->ask();
        $this->cashier();
        $this->post(route('community.vote', $feature))->assertRedirect();
        $this->assertSame(1, (int) DB::table('community_posts')->where('id', $feature)->value('vote_count'));
        $this->post(route('community.vote', $question))->assertNotFound();
        $this->post(route('community.vote', $feature));
        $this->assertSame(0, (int) DB::table('community_posts')->where('id', $feature)->value('vote_count'));
    }

    public function test_three_reports_auto_hide_and_platform_admin_can_restore(): void
    {
        $this->prepare();
        $this->owner();
        $id = $this->ask('Jual murah hubungi saya segera', 'ngobrol', 'discussion', 'Barang murah sekali, banyak stok.');
        $this->post(route('community.report', ['post', $id]), ['reason' => 'Ini iklan spam']);
        $this->cashier();
        $this->post(route('community.report', ['post', $id]), ['reason' => 'Ini iklan spam']);
        $this->assertSame('open', DB::table('community_posts')->where('id', $id)->value('status'));
        $this->cashier('081234567893');
        $this->post(route('community.report', ['post', $id]), ['reason' => 'Ini iklan spam']);
        $this->assertSame('hidden', DB::table('community_posts')->where('id', $id)->value('status'));
        $this->get(route('community.show', $id))->assertNotFound();

        DB::table('users')->where('phone', '081234567890')->update(['is_platform_admin' => true]);
        $this->owner();
        $reportId = (string) DB::table('community_reports')->where('subject_id', $id)->value('id');
        $this->get(route('platform.community'))->assertOk()->assertSee('Laporan terbuka');
        $this->post(route('platform.community.report', $reportId), ['action' => 'dismiss'])->assertSessionHasNoErrors();
        $this->assertSame('open', DB::table('community_posts')->where('id', $id)->value('status'));
        $this->assertSame(0, DB::table('community_reports')->where('status', 'open')->count());
    }

    public function test_non_admin_cannot_open_moderation_and_announcements_reach_board(): void
    {
        $this->prepare();
        $this->owner();
        $this->get(route('platform.community'))->assertForbidden();
        DB::table('users')->where('phone', '081234567890')->update(['is_platform_admin' => true]);
        $this->post(route('platform.community.announcements.store'), ['kind' => 'known_bug', 'title' => 'Struk terpotong di printer 58mm', 'body' => 'Sedang diselidiki.', 'state' => 'investigating'])->assertSessionHasNoErrors();
        $this->cashier();
        $this->get(route('community.board'))->assertOk()->assertSee('Struk terpotong di printer 58mm')->assertSee('Diselidiki');
    }
}
