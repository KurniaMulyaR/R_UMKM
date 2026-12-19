<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class OfflineSyncTest extends TestCase
{
    use RefreshDatabase;

    private string $variantId;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function prepare(int $stock = 10): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-20 12:00', 'Asia/Jakarta'));
        $this->post('/setup', [
            'owner_name' => 'Pemilik Uji', 'business_name' => 'Warung Offline', 'business_type' => 'grocery',
            'phone' => '081234567890', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ])->assertRedirect(route('dashboard'));
        $this->post(route('products.store'), ['name' => 'Teh', 'unit_id' => DB::table('units')->value('id'), 'price' => 5000, 'cost_price' => 3000, 'initial_stock' => $stock])->assertRedirect(route('products.index'));
        $this->post(route('shifts.open'), ['opening_cash' => 100000])->assertRedirect(route('pos.index'));
        $this->variantId = (string) DB::table('product_variants')->value('id');
    }

    /** @return array<string, mixed> */
    private function checkout(array $extra = [], int $quantity = 2): array
    {
        return array_merge([
            'client_transaction_id' => (string) Str::uuid(),
            'items' => [['variant_id' => $this->variantId, 'quantity' => $quantity]],
            'cash_received' => 5000 * $quantity,
            'payments' => [['method' => 'cash', 'amount' => 5000 * $quantity]],
        ], $extra);
    }

    public function test_offline_sale_keeps_the_original_time_and_logs_the_sync(): void
    {
        $this->prepare();
        $payload = $this->checkout(['offline_sync' => 1, 'offline_sold_at' => '2026-12-19T03:30:00.000Z']);

        $this->postJson(route('pos.checkout'), $payload)->assertCreated();

        $sale = DB::table('sales')->first();
        $this->assertSame('2026-12-19 10:30:00', Carbon::parse($sale->sold_at)->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-19', DB::table('journal_entries')->where('source_type', 'sale')->value('entry_date'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'sale.offline_synced', 'subject_id' => $sale->id]);
    }

    public function test_replaying_the_same_offline_sale_does_not_duplicate_it(): void
    {
        $this->prepare();
        $payload = $this->checkout(['offline_sync' => 1, 'offline_sold_at' => '2026-12-20T02:00:00.000Z']);

        $this->postJson(route('pos.checkout'), $payload)->assertCreated();
        $this->postJson(route('pos.checkout'), $payload)->assertOk();

        $this->assertSame(1, DB::table('sales')->count());
        $this->assertSame(8.0, (float) DB::table('stock_balances')->where('product_variant_id', $this->variantId)->value('quantity_on_hand'));
    }

    public function test_offline_sale_may_drive_stock_negative_but_an_online_sale_may_not(): void
    {
        $this->prepare(1);

        $this->postJson(route('pos.checkout'), $this->checkout([], 3))->assertStatus(422);
        $this->assertSame(0, DB::table('sales')->count());

        $this->postJson(route('pos.checkout'), $this->checkout(['offline_sync' => 1, 'offline_sold_at' => '2026-12-20T02:00:00.000Z'], 3))->assertCreated();
        $this->assertSame(-2.0, (float) DB::table('stock_balances')->where('product_variant_id', $this->variantId)->value('quantity_on_hand'));
    }

    public function test_offline_sales_older_than_seven_days_are_rejected(): void
    {
        $this->prepare();

        $this->postJson(route('pos.checkout'), $this->checkout(['offline_sync' => 1, 'offline_sold_at' => '2026-12-01T03:00:00.000Z']))->assertStatus(422)->assertJsonValidationErrors('offline_sold_at');
        $this->assertSame(0, DB::table('sales')->count());
    }

    public function test_a_future_offline_time_is_clamped_to_now_and_the_marker_is_ignored_without_the_flag(): void
    {
        $this->prepare();

        $this->postJson(route('pos.checkout'), $this->checkout(['offline_sync' => 1, 'offline_sold_at' => '2026-12-25T03:00:00.000Z']))->assertCreated();
        $this->assertSame('2026-12-20 12:00', Carbon::parse(DB::table('sales')->value('sold_at'))->format('Y-m-d H:i'));

        $this->postJson(route('pos.checkout'), $this->checkout(['offline_sold_at' => '2026-12-18T03:00:00.000Z']))->assertCreated();
        $this->assertSame(2, DB::table('sales')->whereDate('sold_at', '2026-12-20')->count());
    }

    public function test_session_endpoint_returns_token_and_shift_state(): void
    {
        $this->prepare();

        $this->getJson(route('pos.offline-session'))->assertOk()->assertJsonPath('shift_open', true)->assertJsonStructure(['csrf_token', 'user_id', 'tenant_id']);
    }

    public function test_session_endpoint_refuses_guests(): void
    {
        $this->getJson(route('pos.offline-session'))->assertUnauthorized();
    }
}
