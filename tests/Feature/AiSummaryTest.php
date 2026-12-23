<?php

namespace Tests\Feature;

use App\Mail\AiSummaryMail;
use App\Support\AiSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class AiSummaryTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Toko dengan satu penjualan Rp 40.000 (untung kotor Rp 16.000) pada waktu $saleAt. */
    private function prepare(string $saleAt, bool $withSale = true): void
    {
        Carbon::setTestNow(Carbon::parse($saleAt, 'Asia/Jakarta'));
        $this->post('/setup', [
            'owner_name' => 'Pemilik Uji', 'business_name' => 'Warung Ringkas', 'business_type' => 'grocery',
            'phone' => '081234567890', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ]);
        $this->post(route('products.store'), ['name' => 'Teh', 'unit_id' => DB::table('units')->value('id'), 'price' => 10000, 'cost_price' => 6000, 'initial_stock' => 10]);
        if ($withSale) {
            $this->post(route('shifts.open'), ['opening_cash' => 0]);
            $variantId = DB::table('product_variants')->value('id');
            $this->post(route('pos.checkout'), ['items' => [['variant_id' => $variantId, 'quantity' => 4]], 'cash_received' => 40000, 'payments' => [['method' => 'cash', 'amount' => 40000]]])->assertSessionHasNoErrors();
        }
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function settings(array $extra = []): void
    {
        $this->put(route('ai.settings.save'), array_merge(['model' => 'claude-haiku-5-5', 'summary_daily' => 1], $extra))->assertSessionHasNoErrors();
    }

    public function test_daily_summary_is_plain_text_without_ai_and_created_once(): void
    {
        $this->prepare('2026-06-15 10:00');
        $this->settings();
        Carbon::setTestNow(Carbon::parse('2026-06-15 21:30', 'Asia/Jakarta'));
        Http::fake();

        $this->artisan('ai:summaries')->assertSuccessful();
        $this->artisan('ai:summaries')->assertSuccessful();

        $row = DB::table('ai_summaries')->first();
        $this->assertSame(1, DB::table('ai_summaries')->count());
        $this->assertSame('daily', $row->kind);
        $this->assertSame('2026-06-15', $row->period_from);
        $this->assertSame('plain', $row->source);
        $this->assertStringContainsString('Rp 40.000', $row->content);
        $this->assertStringContainsString('Rp 16.000', $row->content);
        Http::assertNothingSent();
        $this->get(route('ai.summaries'))->assertOk()->assertSee('Rp 40.000');
    }

    public function test_daily_summary_waits_until_evening_and_skips_empty_days(): void
    {
        $this->prepare('2026-06-15 10:00');
        $this->settings();
        Carbon::setTestNow(Carbon::parse('2026-06-15 20:59', 'Asia/Jakarta'));
        $this->artisan('ai:summaries')->assertSuccessful();
        $this->assertSame(0, DB::table('ai_summaries')->count());

        Carbon::setTestNow(Carbon::parse('2026-06-16 22:00', 'Asia/Jakarta'));
        $this->artisan('ai:summaries')->assertSuccessful();
        $this->assertSame(0, DB::table('ai_summaries')->where('period_from', '2026-06-16')->count());
    }

    public function test_ai_writes_the_narrative_and_does_not_use_question_quota(): void
    {
        $this->prepare('2026-06-15 10:00');
        $this->settings(['enabled' => 1, 'api_key' => 'sk-ant-test-key-1234567890abcd']);
        Carbon::setTestNow(Carbon::parse('2026-06-15 21:30', 'Asia/Jakarta'));
        Http::fake(['api.anthropic.com/*' => Http::response(['stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 300, 'output_tokens' => 80], 'content' => [['type' => 'text', 'text' => 'Hari ini lancar, omzet Rp 40.000.']]])]);

        $this->artisan('ai:summaries')->assertSuccessful();

        $row = DB::table('ai_summaries')->first();
        $this->assertSame('ai', $row->source);
        $this->assertSame('Hari ini lancar, omzet Rp 40.000.', $row->content);
        $log = DB::table('ai_requests')->first();
        $this->assertSame('summary', $log->feature);
        $this->assertSame(300, (int) $log->input_tokens);
        $this->assertSame(0, AiSettings::used(DB::table('tenants')->first()));
        $sent = Http::recorded()[0][0]->data();
        $this->assertArrayNotHasKey('tools', $sent);
        $this->assertEquals(40000.0, json_decode($sent['messages'][0]['content'], true)['current']['revenue']);
    }

    public function test_ai_failure_falls_back_to_plain_text(): void
    {
        $this->prepare('2026-06-15 10:00');
        $this->settings(['enabled' => 1, 'api_key' => 'sk-ant-test-key-1234567890abcd']);
        Carbon::setTestNow(Carbon::parse('2026-06-15 21:30', 'Asia/Jakarta'));
        Http::fake(['api.anthropic.com/*' => Http::response(['error' => 'x'], 500)]);

        $this->artisan('ai:summaries')->assertSuccessful();

        $this->assertSame('plain', DB::table('ai_summaries')->value('source'));
        $this->assertSame('error', DB::table('ai_requests')->value('status'));
    }

    public function test_weekly_summary_covers_last_monday_to_sunday_and_is_emailed(): void
    {
        $this->prepare('2026-06-11 10:00');
        $this->settings(['summary_daily' => 0, 'summary_weekly' => 1, 'summary_email' => 'pemilik@example.test']);
        Mail::fake();

        Carbon::setTestNow(Carbon::parse('2026-06-15 06:30', 'Asia/Jakarta'));
        $this->artisan('ai:summaries')->assertSuccessful();
        $this->assertSame(0, DB::table('ai_summaries')->count());

        Carbon::setTestNow(Carbon::parse('2026-06-15 08:00', 'Asia/Jakarta'));
        $this->artisan('ai:summaries')->assertSuccessful();

        $row = DB::table('ai_summaries')->first();
        $this->assertSame('weekly', $row->kind);
        $this->assertSame('2026-06-08', $row->period_from);
        $this->assertSame('2026-06-14', $row->period_to);
        $this->assertStringContainsString('Rp 40.000', $row->content);
        $this->assertNotNull($row->emailed_at);
        Mail::assertSent(AiSummaryMail::class, fn (AiSummaryMail $mail) => $mail->hasTo('pemilik@example.test'));
    }

    public function test_nothing_is_created_when_switched_off(): void
    {
        $this->prepare('2026-06-15 10:00');
        $this->settings(['summary_daily' => 0]);
        Carbon::setTestNow(Carbon::parse('2026-06-15 22:00', 'Asia/Jakarta'));

        $this->artisan('ai:summaries')->assertSuccessful();
        $this->assertSame(0, DB::table('ai_summaries')->count());
    }

    public function test_cashier_cannot_open_summaries(): void
    {
        $this->prepare('2026-06-15 10:00', false);
        $this->post(route('staff.store'), ['name' => 'Kasir', 'phone' => '081200000001', 'role' => 'cashier', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123'])->assertSessionHasNoErrors();
        $this->post('/logout');
        $this->post('/login', ['identity' => '081200000001', 'password' => 'rahasia123']);

        $this->get(route('ai.summaries'))->assertForbidden();
    }
}
