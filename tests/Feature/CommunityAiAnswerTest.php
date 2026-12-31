<?php

namespace Tests\Feature;

use App\Support\CommunityAiAnswerer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class CommunityAiAnswerTest extends TestCase
{
    use RefreshDatabase;

    private function prepare(bool $enableAi = true): void
    {
        $this->post('/setup', [
            'owner_name' => 'Pemilik Uji', 'business_name' => 'Warung Uji', 'business_type' => 'grocery',
            'phone' => '081234567890', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ])->assertRedirect(route('dashboard'));
        if ($enableAi) {
            $this->put(route('ai.settings.save'), ['enabled' => 1, 'model' => 'claude-haiku-5-5', 'api_key' => 'sk-ant-test-key-1234567890abcd'])->assertSessionHasNoErrors();
        }
    }

    private function announce(string $title, string $body): void
    {
        DB::table('community_announcements')->insert(['id' => (string) Str::uuid(), 'kind' => 'announcement', 'title' => $title, 'body' => $body, 'is_published' => true, 'published_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    }

    private function seedPost(string $title, string $reply, bool $official, ?string $roomId = null): string
    {
        $tenant = DB::table('tenants')->first();
        $userId = (string) DB::table('users')->value('id');
        $postId = (string) Str::uuid();
        $replyId = (string) Str::uuid();
        DB::table('community_posts')->insert(['id' => $postId, 'tenant_id' => $tenant->id, 'room_id' => $roomId, 'user_id' => $userId, 'author_name' => 'A', 'category' => 'cara-pakai', 'kind' => 'question', 'title' => $title,
            'body' => 'Mohon petunjuk '.$title, 'best_reply_id' => $official ? null : $replyId, 'last_activity_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('community_replies')->insert(['id' => $replyId, 'post_id' => $postId, 'tenant_id' => $tenant->id, 'user_id' => $userId, 'author_name' => 'B', 'body' => $reply, 'is_official' => $official, 'created_at' => now(), 'updated_at' => now()]);

        return $postId;
    }

    /** @param  array<string, mixed>  $input */
    private function fake(array $input): void
    {
        Http::fake(['api.anthropic.com/*' => Http::response(['stop_reason' => 'tool_use', 'usage' => ['input_tokens' => 120, 'output_tokens' => 60],
            'content' => [['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'jawab', 'input' => $input]]])]);
    }

    public function test_answer_cites_only_retrieved_sources_and_strips_tags(): void
    {
        $this->prepare();
        $this->announce('Fitur retur barang', 'Buka menu Penjualan lalu pilih Retur untuk mengembalikan barang pelanggan.');
        $this->fake(['dapat_dijawab' => true, 'jawaban' => '<b>Buka menu Penjualan</b> lalu pilih Retur.', 'sumber' => [1, 9]]);

        $this->get(route('community.ask'))->assertOk();
        $this->post(route('community.ask.send'), ['question' => 'Bagaimana cara retur barang pelanggan?'])->assertOk()
            ->assertSee('Buka menu Penjualan lalu pilih Retur.')->assertSee(route('community.board'), false)->assertDontSee('<b>', false);

        $this->assertSame('community_answer', DB::table('ai_requests')->value('feature'));
        $sent = Http::recorded()[0][0]->data();
        $this->assertSame(['type' => 'tool', 'name' => 'jawab'], $sent['tool_choice']);
        $this->assertStringContainsString('Fitur retur barang', $sent['messages'][0]['content']);
    }

    public function test_no_matching_source_means_no_ai_call(): void
    {
        $this->prepare();
        $this->announce('Fitur retur barang', 'Buka menu Penjualan.');
        Http::fake();

        $this->post(route('community.ask.send'), ['question' => 'Apakah ada hologram untuk toko?'])->assertOk()->assertSee('Belum ada jawaban');

        Http::assertNothingSent();
        $this->assertSame(0, DB::table('ai_requests')->count());
    }

    public function test_tax_law_and_sharia_questions_need_an_official_source(): void
    {
        $this->prepare();
        $this->seedPost('Cara hitung pajak PPN toko', 'Menurut saya tarifnya 11 persen untuk semua barang.', false);
        Http::fake();
        $this->post(route('community.ask.send'), ['question' => 'Berapa pajak PPN yang harus saya bayar?'])->assertOk()->assertSee('tanya ahli', false);
        Http::assertNothingSent();

        $this->announce('Pengaturan PPN di R Kasir', 'Tarif PPN bisa diatur di menu Pengaturan pajak toko.');
        $this->fake(['dapat_dijawab' => true, 'jawaban' => 'Atur tarif di menu Pengaturan pajak toko.', 'sumber' => [1]]);
        $this->post(route('community.ask.send'), ['question' => 'Di mana mengatur PPN?'])->assertOk()->assertSee('Atur tarif di menu Pengaturan pajak toko.');
        $this->assertStringNotContainsString('Menurut saya', json_encode(Http::recorded()[0][0]->data()));
    }

    public function test_finalize_refuses_unsupported_or_member_only_sensitive_answers(): void
    {
        $sources = collect([
            ['title' => 'Resmi', 'url' => '/a', 'official' => true, 'snippet' => 's'],
            ['title' => 'Anggota', 'url' => '/b', 'official' => false, 'snippet' => 's'],
        ]);
        $this->assertSame('refused', CommunityAiAnswerer::finalize(['dapat_dijawab' => true, 'jawaban' => 'x', 'sumber' => [2], 'topik_sensitif' => true], $sources, false)['status']);
        $this->assertSame('refused', CommunityAiAnswerer::finalize(['dapat_dijawab' => true, 'jawaban' => 'x', 'sumber' => [], 'topik_sensitif' => true], $sources, false)['status']);
        $this->assertSame('no_answer', CommunityAiAnswerer::finalize(['dapat_dijawab' => true, 'jawaban' => 'x', 'sumber' => [7]], $sources, false)['status']);
        $this->assertSame('no_answer', CommunityAiAnswerer::finalize(['dapat_dijawab' => false, 'jawaban' => 'x', 'sumber' => [1]], $sources, false)['status']);
        $mixed = CommunityAiAnswerer::finalize(['dapat_dijawab' => true, 'jawaban' => 'Jawaban', 'sumber' => [1, 2]], $sources, false);
        $this->assertSame('answered', $mixed['status']);
        $this->assertStringContainsString('pendapat anggota', $mixed['text']);
        $this->assertCount(2, $mixed['sources']);
    }

    public function test_private_room_content_is_never_used_and_hidden_posts_are_skipped(): void
    {
        $this->prepare();
        $roomId = (string) Str::uuid();
        $this->seedPost('Rahasia strategi diskon grosir', 'Strategi diskon grosir kami: potong 15 persen.', true, $roomId);
        $hidden = $this->seedPost('Panduan diskon grosir publik', 'Diskon grosir publik.', true);
        DB::table('community_posts')->where('id', $hidden)->update(['status' => 'hidden']);
        Http::fake();

        $this->assertCount(0, CommunityAiAnswerer::retrieve('diskon grosir'));
        $this->post(route('community.ask.send'), ['question' => 'Bagaimana diskon grosir?'])->assertOk()->assertSee('Belum ada jawaban');
        Http::assertNothingSent();
    }

    public function test_requires_ai_quota_and_clean_question(): void
    {
        $this->prepare(false);
        $this->announce('Fitur retur barang', 'Buka menu Penjualan.');
        Http::fake();
        $this->post(route('community.ask.send'), ['question' => 'Bagaimana cara retur barang?'])->assertSessionHasErrors('ai');
        $this->put(route('ai.settings.save'), ['enabled' => 1, 'model' => 'claude-haiku-5-5', 'api_key' => 'sk-ant-test-key-1234567890abcd']);
        $this->post(route('community.ask.send'), ['question' => 'Retur barang, hubungi 081234567899 ya'])->assertSessionHasErrors('question');
        config(['rkasir.ai_quota.free' => 0]);
        $this->post(route('community.ask.send'), ['question' => 'Bagaimana cara retur barang?'])->assertSessionHasErrors('ai');
        Http::assertNothingSent();
    }
}
