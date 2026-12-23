<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AiAssistantTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'sk-ant-test-key-1234567890abcd';

    private function prepare(bool $enable = true): void
    {
        $this->post('/setup', [
            'owner_name' => 'Pemilik Uji', 'business_name' => 'Warung AI', 'business_type' => 'grocery',
            'phone' => '081234567890', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ]);
        $this->post(route('products.store'), ['name' => 'Teh', 'unit_id' => DB::table('units')->value('id'), 'price' => 10000, 'cost_price' => 6000, 'initial_stock' => 10]);
        $this->post(route('shifts.open'), ['opening_cash' => 0]);
        $variantId = DB::table('product_variants')->value('id');
        $this->post(route('pos.checkout'), ['items' => [['variant_id' => $variantId, 'quantity' => 4]], 'cash_received' => 40000, 'payments' => [['method' => 'cash', 'amount' => 40000]]])->assertSessionHasNoErrors();
        if ($enable) {
            $this->put(route('ai.settings.save'), ['enabled' => 1, 'model' => 'claude-haiku-5-5', 'api_key' => self::KEY])->assertSessionHasNoErrors();
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function toolUse(string $name, array $input = []): array
    {
        return ['stop_reason' => 'tool_use', 'usage' => ['input_tokens' => 100, 'output_tokens' => 20], 'content' => [['type' => 'tool_use', 'id' => 'toolu_1', 'name' => $name, 'input' => $input]]];
    }

    /**
     * @return array<string, mixed>
     */
    private function text(string $text): array
    {
        return ['stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 150, 'output_tokens' => 30], 'content' => [['type' => 'text', 'text' => $text]]];
    }

    public function test_answer_uses_real_numbers_with_sources_and_logs_tokens(): void
    {
        $this->prepare();
        $today = now('Asia/Jakarta')->toDateString();
        Http::fake(['api.anthropic.com/*' => Http::sequence()->push($this->toolUse('ringkasan_penjualan', ['dari' => $today, 'sampai' => $today]))->push($this->text('Untung kotor hari ini Rp 16.000.'))]);

        $this->post(route('ai.ask'), ['question' => 'untung hari ini berapa?'])->assertRedirect(route('ai.index'))->assertSessionHasNoErrors();

        Http::assertSentCount(2);
        $second = Http::recorded()[1][0];
        $toolResult = json_decode($second->data()['messages'][2]['content'][0]['content'], true);
        $this->assertEquals(40000.0, $toolResult['hasil']['omzet_bersih']);
        $this->assertEquals(16000.0, $toolResult['hasil']['untung_kotor']);
        $this->assertSame(1, $toolResult['hasil']['jumlah_transaksi']);

        $row = DB::table('ai_requests')->first();
        $this->assertSame('ok', $row->status);
        $this->assertSame(250, (int) $row->input_tokens);
        $this->assertSame(50, (int) $row->output_tokens);
        $this->assertSame(1, (int) $row->tool_calls);
        $this->assertSame('claude-haiku-5-5', $row->model);
        $sources = json_decode($row->sources, true);
        $this->assertCount(1, $sources);
        $this->assertStringContainsString('/sales', $sources[0]['url']);

        $page = $this->get(route('ai.index'))->assertOk();
        $page->assertSee('Untung kotor hari ini Rp 16.000.');
        $page->assertSee($sources[0]['url'], false);
    }

    public function test_api_key_is_stored_encrypted_and_never_shown(): void
    {
        $this->prepare();
        $stored = DB::table('ai_settings')->value('api_key');
        $this->assertNotSame(self::KEY, $stored);
        $this->assertSame(self::KEY, Crypt::decryptString($stored));
        $this->assertSame('abcd', DB::table('ai_settings')->value('key_hint'));
        $this->get(route('ai.settings'))->assertOk()->assertDontSee(self::KEY)->assertSee('abcd');

        $this->put(route('ai.settings.save'), ['enabled' => 1, 'model' => 'claude-sonnet-5-5', 'api_key' => ''])->assertSessionHasNoErrors();
        $this->assertSame(self::KEY, Crypt::decryptString(DB::table('ai_settings')->value('api_key')));
        $this->put(route('ai.settings.save'), ['enabled' => 1, 'model' => 'gpt-4', 'api_key' => ''])->assertSessionHasErrors('model');
    }

    public function test_quota_exhausted_sends_nothing_to_the_api(): void
    {
        $this->prepare();
        config(['rkasir.ai_quota.free' => 1]);
        Http::fake(['api.anthropic.com/*' => Http::response($this->text('Halo.'))]);

        $this->post(route('ai.ask'), ['question' => 'pertanyaan pertama'])->assertSessionHasNoErrors();
        Http::assertSentCount(1);
        $this->post(route('ai.ask'), ['question' => 'pertanyaan kedua'])->assertSessionHasErrors('question');
        Http::assertSentCount(1);
        $this->assertSame(1, DB::table('ai_requests')->count());
    }

    public function test_disabled_assistant_does_not_call_the_api(): void
    {
        $this->prepare(false);
        Http::fake();

        $this->post(route('ai.ask'), ['question' => 'untung berapa?'])->assertSessionHasErrors('question');
        Http::assertNothingSent();
    }

    public function test_failed_request_is_logged_and_not_counted(): void
    {
        $this->prepare();
        Http::fake(['api.anthropic.com/*' => Http::response(['error' => 'x'], 500)]);

        $this->post(route('ai.ask'), ['question' => 'untung berapa?'])->assertSessionHasErrors('question');
        $this->assertSame('error', DB::table('ai_requests')->value('status'));
        $this->assertSame(0, \App\Support\AiSettings::used(DB::table('tenants')->first()));
    }

    public function test_tools_return_scoped_numbers_and_reject_unknown_functions(): void
    {
        $this->prepare();
        $mine = DB::table('tenants')->first();
        $outlet = DB::table('outlets')->where('tenant_id', $mine->id)->first();
        $result = \App\Support\AiAssistant::run($mine, $outlet, 'posisi_keuangan', []);
        $this->assertEquals(0.0, $result['hasil']['hutang_pemasok']);
        $products = \App\Support\AiAssistant::run($mine, $outlet, 'produk_terlaris', ['dari' => now('Asia/Jakarta')->toDateString(), 'sampai' => now('Asia/Jakarta')->toDateString()]);
        $this->assertSame([['nama' => 'Teh', 'jumlah_terjual' => 4.0, 'omzet' => 40000.0]], $products['produk']);
        $this->assertSame('Fungsi tidak dikenal.', \App\Support\AiAssistant::run($mine, $outlet, 'hapus_semua', [])['error']);
    }

    public function test_restock_tool_is_read_only_and_links_to_the_restock_page(): void
    {
        $this->prepare();
        DB::table('products')->update(['min_stock' => 5]);
        $mine = DB::table('tenants')->first();
        $outlet = DB::table('outlets')->where('tenant_id', $mine->id)->first();

        $result = \App\Support\AiAssistant::run($mine, $outlet, 'rekomendasi_restock', []);

        $this->assertSame('Teh', $result['produk'][0]['nama']);
        $this->assertStringContainsString('/restock', $result['sumber']['url']);
        $this->assertSame(0, DB::table('purchase_orders')->count());
    }

    public function test_cashier_cannot_use_assistant(): void
    {
        $this->prepare();
        $this->post(route('staff.store'), ['name' => 'Kasir', 'phone' => '081200000001', 'role' => 'cashier', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123'])->assertSessionHasNoErrors();
        $this->post('/logout');
        $this->post('/login', ['identity' => '081200000001', 'password' => 'rahasia123']);

        $this->get(route('ai.index'))->assertForbidden();
        $this->post(route('ai.ask'), ['question' => 'untung berapa?'])->assertForbidden();
        $this->get(route('ai.settings'))->assertForbidden();
    }

    public function test_manager_can_ask_but_not_change_settings(): void
    {
        $this->prepare();
        $this->post(route('staff.store'), ['name' => 'Manajer', 'phone' => '081200000002', 'role' => 'manager', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123'])->assertSessionHasNoErrors();
        $this->post('/logout');
        $this->post('/login', ['identity' => '081200000002', 'password' => 'rahasia123']);

        $this->get(route('ai.index'))->assertOk();
        $this->get(route('ai.settings'))->assertForbidden();
        $this->put(route('ai.settings.save'), ['enabled' => 0, 'model' => 'claude-haiku-5-5'])->assertForbidden();
    }
}
