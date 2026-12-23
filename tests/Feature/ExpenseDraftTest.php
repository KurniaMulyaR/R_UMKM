<?php

namespace Tests\Feature;

use App\Support\AiExpenseDrafter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ExpenseDraftTest extends TestCase
{
    use RefreshDatabase;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function prepare(bool $enableAi = true): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-15 10:00', 'Asia/Jakarta'));
        $this->post('/setup', [
            'owner_name' => 'Pemilik Uji', 'business_name' => 'Warung Draf', 'business_type' => 'grocery',
            'phone' => '081234567890', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ]);
        if ($enableAi) {
            $this->put(route('ai.settings.save'), ['enabled' => 1, 'model' => 'claude-haiku-5-5', 'api_key' => 'sk-ant-test-key-1234567890abcd'])->assertSessionHasNoErrors();
        }
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function toolUse(array $input): array
    {
        return ['stop_reason' => 'tool_use', 'usage' => ['input_tokens' => 200, 'output_tokens' => 60], 'content' => [['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'catat_pengeluaran', 'input' => $input]]];
    }

    public function test_text_becomes_prefilled_form_input_and_saves_nothing(): void
    {
        $this->prepare();
        Http::fake(['api.anthropic.com/*' => Http::response($this->toolUse(['kategori' => '6030', 'nominal' => 350000, 'tanggal' => '2026-06-14', 'metode' => 'bank_transfer', 'penerima' => 'PLN', 'keterangan' => 'Listrik Mei']))]);

        $response = $this->post(route('expenses.draft'), ['text' => 'bayar listrik 350rb kemarin transfer']);

        $response->assertRedirect(route('expenses.index', ['month' => '2026-06']))->assertSessionHasInput('category', '6030')->assertSessionHasInput('amount', 350000)
            ->assertSessionHasInput('spent_at', '2026-06-14')->assertSessionHasInput('method', 'bank_transfer')->assertSessionHasInput('payee', 'PLN');
        $this->assertSame(0, DB::table('expenses')->count());
        $this->assertSame(0, DB::table('journal_entries')->where('source_type', 'expense')->count());
        $sent = Http::recorded()[0][0]->data();
        $this->assertSame(['type' => 'tool', 'name' => 'catat_pengeluaran'], $sent['tool_choice']);
        $this->assertStringContainsString('2026-06-15', $sent['system']);
        $log = DB::table('ai_requests')->first();
        $this->assertSame('draft_text', $log->feature);
        $this->assertSame('ok', $log->status);
        $this->assertSame(200, (int) $log->input_tokens);
        $this->get(route('expenses.index', ['month' => '2026-06']))->assertOk()->assertSee('Draf dari AI')->assertSee('value="350000"', false);
    }

    public function test_receipt_photo_is_sent_as_image_and_not_stored(): void
    {
        $this->prepare();
        Http::fake(['api.anthropic.com/*' => Http::response($this->toolUse(['kategori' => '6060', 'nominal' => 82500, 'tanggal' => '2026-06-13', 'penerima' => 'Toko Plastik Jaya',
            'item' => [['nama' => 'Kantong plastik', 'jumlah' => '5 pak', 'harga' => 60000], ['nama' => 'Lakban', 'jumlah' => '3', 'harga' => 22500]]]))]);
        \Illuminate\Support\Facades\Storage::fake('local');

        $response = $this->post(route('expenses.draft'), ['receipt' => UploadedFile::fake()->createWithContent('nota.png', base64_decode(self::PNG))]);

        $response->assertSessionHasInput('amount', 82500)->assertSessionHasInput('category', '6060');
        $this->assertStringContainsString('Kantong plastik 5 pak (60.000)', (string) session()->getOldInput('description'));
        $block = Http::recorded()[0][0]->data()['messages'][0]['content'][0];
        $this->assertSame('image', $block['type']);
        $this->assertSame('image/png', $block['source']['media_type']);
        $this->assertSame(self::PNG, $block['source']['data']);
        $this->assertSame('draft_receipt', DB::table('ai_requests')->value('feature'));
        $this->assertSame([], \Illuminate\Support\Facades\Storage::disk('local')->allFiles());
        $this->assertSame(0, DB::table('expenses')->count());
    }

    public function test_model_output_is_revalidated(): void
    {
        $today = Carbon::parse('2026-06-15', 'Asia/Jakarta');
        $categories = ['6030' => 'Listrik', '6090' => 'Lain-lain'];

        $bad = AiExpenseDrafter::sanitize(['kategori' => '9999', 'nominal' => -5, 'tanggal' => '2027-01-01', 'metode' => 'crypto', 'penerima' => '<b>Toko</b>', 'beberapa_pengeluaran' => true], $categories, $today);
        $this->assertArrayNotHasKey('category', $bad['fields']);
        $this->assertArrayNotHasKey('amount', $bad['fields']);
        $this->assertArrayNotHasKey('spent_at', $bad['fields']);
        $this->assertSame('cash', $bad['fields']['method']);
        $this->assertSame('Toko', $bad['fields']['payee']);
        $this->assertCount(4, $bad['warnings']);

        $ok = AiExpenseDrafter::sanitize(['kategori' => '6030', 'nominal' => '350000.4', 'tanggal' => '2026-06-14'], $categories, $today);
        $this->assertSame(['category' => '6030', 'amount' => 350000, 'spent_at' => '2026-06-14', 'method' => 'cash'], $ok['fields']);
        $this->assertSame([], $ok['warnings']);
    }

    public function test_disabled_ai_quota_and_failures_do_not_break_manual_entry(): void
    {
        $this->prepare(false);
        Http::fake();
        $this->post(route('expenses.draft'), ['text' => 'bayar listrik 350rb'])->assertRedirect(route('expenses.index'))->assertSessionHasErrors('draft');
        Http::assertNothingSent();

        $this->put(route('ai.settings.save'), ['enabled' => 1, 'model' => 'claude-haiku-5-5', 'api_key' => 'sk-ant-test-key-1234567890abcd']);
        Http::fake(['api.anthropic.com/*' => Http::response(['error' => 'x'], 500)]);
        $this->post(route('expenses.draft'), ['text' => 'bayar listrik 350rb'])->assertSessionHasErrors('draft');
        $this->assertSame('error', DB::table('ai_requests')->value('status'));

        config(['rkasir.ai_quota.free' => 0]);
        Http::fake();
        $this->post(route('expenses.draft'), ['text' => 'bayar listrik 350rb'])->assertSessionHasErrors('draft');
        Http::assertNothingSent();

        $this->post(route('expenses.store'), ['category' => '6030', 'amount' => 350000, 'method' => 'cash', 'spent_at' => '2026-06-14'])->assertSessionHasNoErrors();
        $this->assertSame(1, DB::table('expenses')->count());
    }

    public function test_input_validation_and_roles(): void
    {
        $this->prepare();
        Http::fake();
        $this->post(route('expenses.draft'), [])->assertSessionHasErrors('text');
        $this->post(route('expenses.draft'), ['receipt' => UploadedFile::fake()->create('nota.pdf', 10, 'application/pdf')])->assertSessionHasErrors('receipt');
        Http::assertNothingSent();

        $this->post(route('staff.store'), ['name' => 'Kasir', 'phone' => '081200000001', 'role' => 'cashier', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123'])->assertSessionHasNoErrors();
        $this->post('/logout');
        $this->post('/login', ['identity' => '081200000001', 'password' => 'rahasia123']);
        $this->post(route('expenses.draft'), ['text' => 'bensin 50rb'])->assertForbidden();
    }
}
