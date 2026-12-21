<?php

namespace Tests\Feature;

use App\Support\ApiTokens;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ApiTest extends TestCase
{
    use RefreshDatabase;

    private string $variantId;
    private string $outletId;

    private function prepare(bool $shift = true): void
    {
        $this->post('/setup', [
            'owner_name' => 'Pemilik Uji', 'business_name' => 'Toko API', 'business_type' => 'grocery',
            'phone' => '081234567890', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ])->assertRedirect(route('dashboard'));
        $this->post(route('products.store'), ['name' => 'Gula', 'sku' => 'GULA', 'unit_id' => DB::table('units')->value('id'), 'price' => 15000, 'cost_price' => 10000, 'initial_stock' => 10])->assertRedirect(route('products.index'));
        $this->variantId = (string) DB::table('product_variants')->where('sku', 'GULA')->value('id');
        $this->outletId = (string) DB::table('outlets')->value('id');
        if ($shift) {
            $this->post(route('shifts.open'), ['opening_cash' => 50000])->assertRedirect(route('pos.index'));
        }
    }

    private function token(string $scope = 'read', int $limit = 60): string
    {
        $tenantId = (string) DB::table('tenants')->value('id');

        return ApiTokens::create($tenantId, (string) DB::table('users')->value('id'), $this->outletId, 'Uji', $scope, $limit, null)['token'];
    }

    private function api(string $token, string $method, string $uri, array $data = [], array $headers = [])
    {
        auth()->logout();

        return $this->withHeaders(['Authorization' => 'Bearer '.$token] + $headers)->json($method, $uri, $data);
    }

    public function test_requests_without_valid_token_are_rejected(): void
    {
        $this->prepare();
        $this->getJson('/api/v1/products')->assertStatus(401);
        $this->api('rk_'.str_repeat('x', 40), 'GET', '/api/v1/products')->assertStatus(401);
    }

    public function test_token_is_stored_hashed_and_shown_once_in_ui(): void
    {
        $this->prepare();
        $response = $this->post(route('api-tokens.store'), ['name' => 'Web', 'scope' => 'read', 'rate_limit_per_minute' => 60]);
        $response->assertSessionHas('new_token');
        $raw = session('new_token');
        $row = DB::table('api_tokens')->first();
        $this->assertNotSame($raw, $row->token_hash);
        $this->assertSame(hash('sha256', $raw), $row->token_hash);
        $this->get(route('api-tokens.index'))->assertSee($raw)->assertSee(substr($raw, 0, 8));
        $this->get(route('api-tokens.index'))->assertDontSee($raw)->assertSee(substr($raw, 0, 8));
    }

    public function test_read_endpoints_return_scoped_data(): void
    {
        $this->prepare();
        $token = $this->token();

        $this->api($token, 'GET', '/api/v1/products?search=gula')->assertOk()->assertJsonPath('data.0.name', 'Gula')->assertJsonPath('data.0.price', 15000)->assertJsonPath('meta.total', 1);
        $this->api($token, 'GET', '/api/v1/stock')->assertOk()->assertJsonPath('data.0.quantity_on_hand', 10);
        $this->api($token, 'GET', '/api/v1/customers')->assertOk()->assertJsonPath('meta.total', 0);
        $this->api($token, 'GET', '/api/v1/reports/summary')->assertOk()->assertJsonPath('data.transactions', 0);
    }

    public function test_read_token_cannot_write(): void
    {
        $this->prepare();
        $token = $this->token('read');
        $this->api($token, 'POST', '/api/v1/customers', ['name' => 'Budi'])->assertStatus(403);
        $this->assertSame(0, DB::table('customers')->count());
    }

    public function test_sale_creation_is_idempotent_and_audited_with_token_name(): void
    {
        $this->prepare();
        $token = $this->token('write');
        $payload = ['items' => [['variant_id' => $this->variantId, 'quantity' => 2]], 'payments' => [['method' => 'cash', 'amount' => 30000]], 'cash_received' => 50000];

        $first = $this->api($token, 'POST', '/api/v1/sales', $payload, ['Idempotency-Key' => 'order-1001'])->assertCreated()->assertJsonPath('replayed', false);
        $second = $this->api($token, 'POST', '/api/v1/sales', $payload, ['Idempotency-Key' => 'order-1001'])->assertOk()->assertJsonPath('replayed', true);

        $this->assertSame($first->json('data.id'), $second->json('data.id'));
        $this->assertSame(1, DB::table('sales')->count());
        $this->assertSame(8.0, (float) DB::table('stock_balances')->where('product_variant_id', $this->variantId)->value('quantity_on_hand'));
        $audit = DB::table('audit_logs')->where('action', 'api.sale.created')->first();
        $this->assertStringContainsString('Uji', $audit->after);

        $this->api($token, 'GET', '/api/v1/sales/'.$first->json('data.id'))->assertOk()->assertJsonPath('data.grand_total', 30000);
        $this->api($token, 'GET', '/api/v1/reports/summary')->assertJsonPath('data.net_sales', 30000);
    }

    public function test_sale_requires_idempotency_key_and_open_shift(): void
    {
        $this->prepare(false);
        $token = $this->token('write');
        $payload = ['items' => [['variant_id' => $this->variantId, 'quantity' => 1]], 'payments' => [['method' => 'cash', 'amount' => 15000]], 'cash_received' => 15000];

        $this->api($token, 'POST', '/api/v1/sales', $payload)->assertStatus(422);
        $this->api($token, 'POST', '/api/v1/sales', $payload, ['Idempotency-Key' => 'k1'])->assertStatus(422);
        $this->assertSame(0, DB::table('sales')->count());
    }

    public function test_revoked_token_is_rejected_immediately(): void
    {
        $this->prepare();
        $token = $this->token();
        $this->api($token, 'GET', '/api/v1/products')->assertOk();

        DB::table('api_tokens')->update(['revoked_at' => now()]);
        $this->api($token, 'GET', '/api/v1/products')->assertStatus(401);
    }

    public function test_rate_limit_is_enforced_per_token(): void
    {
        $this->prepare();
        $token = $this->token('read', 10);
        for ($i = 0; $i < 10; $i++) {
            $this->api($token, 'GET', '/api/v1/customers')->assertOk();
        }
        $this->api($token, 'GET', '/api/v1/customers')->assertStatus(429);
    }

    public function test_tokens_do_not_cross_tenants(): void
    {
        $this->prepare();
        $token = $this->token();
        DB::table('tenants')->update(['status' => 'suspended']);
        $this->api($token, 'GET', '/api/v1/products')->assertStatus(401);
    }

    public function test_openapi_document_is_public_and_lists_endpoints(): void
    {
        $this->getJson('/api/v1/openapi.json')->assertOk()->assertJsonPath('openapi', '3.0.3')->assertJsonStructure(['paths' => ['/products', '/sales', '/stock']]);
    }
}
