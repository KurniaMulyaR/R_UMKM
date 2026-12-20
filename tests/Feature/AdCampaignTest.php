<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdCampaignTest extends TestCase
{
    use RefreshDatabase;

    private string $variantId;

    private function prepare(): void
    {
        $this->post('/setup', [
            'owner_name' => 'Pemilik Uji', 'business_name' => 'Toko Iklan', 'business_type' => 'grocery',
            'phone' => '081234567890', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ])->assertRedirect(route('dashboard'));
        $this->post(route('products.store'), ['name' => 'Beras Premium', 'sku' => 'BERAS', 'unit_id' => DB::table('units')->value('id'), 'price' => 75000, 'cost_price' => 60000, 'initial_stock' => 20])->assertRedirect(route('products.index'));
        $this->variantId = (string) DB::table('product_variants')->value('id');
    }

    private function payload(array $overrides = []): array
    {
        return $overrides + [
            'name' => 'Promo Akhir Tahun', 'objective' => 'whatsapp', 'product_variant_id' => $this->variantId, 'daily_budget' => 25000,
            'starts_on' => now()->toDateString(), 'ends_on' => now()->addDays(6)->toDateString(), 'target_area' => 'Radius 3 km', 'age_min' => 22, 'age_max' => 55, 'interests' => 'Belanja',
        ];
    }

    private function campaign(array $overrides = []): string
    {
        $this->post(route('ads.store'), $this->payload($overrides))->assertSessionHasNoErrors();

        return (string) DB::table('ad_campaigns')->orderByDesc('created_at')->value('id');
    }

    public function test_plan_is_created_with_tracking_code_and_creative_from_product(): void
    {
        $this->prepare();
        $id = $this->campaign();
        $campaign = DB::table('ad_campaigns')->where('id', $id)->first();

        $this->assertMatchesRegularExpression('/^IKL-[A-Z0-9]{5}$/', $campaign->tracking_code);
        $this->assertStringContainsString('Beras Premium', $campaign->headline);
        $this->assertStringContainsString('Rp 75.000', $campaign->creative_text);
        $this->get(route('ads.show', $id))->assertOk()->assertSee($campaign->tracking_code)->assertSee('wa.me/6281234567890', false)->assertSee('adsmanager.facebook.com', false);
        $this->get(route('ads.create'))->assertOk();
    }

    public function test_unknown_voucher_is_rejected(): void
    {
        $this->prepare();
        $this->post(route('ads.store'), $this->payload(['voucher_code' => 'NOPE']))->assertSessionHasErrors('voucher_code');
        $this->assertSame(0, DB::table('ad_campaigns')->count());
    }

    public function test_status_follows_allowed_transitions(): void
    {
        $this->prepare();
        $id = $this->campaign();
        $this->patch(route('ads.status', $id), ['status' => 'running'])->assertSessionHasErrors('status');
        $this->patch(route('ads.status', $id), ['status' => 'ready'])->assertSessionHasNoErrors();
        $this->patch(route('ads.status', $id), ['status' => 'running', 'meta_campaign_ref' => '1203'])->assertSessionHasNoErrors();
        $this->patch(route('ads.status', $id), ['status' => 'paused'])->assertSessionHasNoErrors();
        $this->patch(route('ads.status', $id), ['status' => 'stopped'])->assertSessionHasNoErrors();
        $this->patch(route('ads.status', $id), ['status' => 'running'])->assertSessionHasErrors('status');
        $this->assertSame('1203', DB::table('ad_campaigns')->value('meta_campaign_ref'));
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'ad_campaign.stopped')->count());
    }

    public function test_only_drafts_can_be_deleted(): void
    {
        $this->prepare();
        $id = $this->campaign();
        $this->patch(route('ads.status', $id), ['status' => 'ready']);
        $this->delete(route('ads.destroy', $id))->assertStatus(422);
        $this->assertSame(1, DB::table('ad_campaigns')->count());
    }

    public function test_spend_is_upserted_per_day_and_csv_import_handles_ads_manager_headers(): void
    {
        $this->prepare();
        $id = $this->campaign();
        $day = now()->toDateString();
        $this->post(route('ads.spend.store', $id), ['spend_date' => $day, 'amount' => 20000])->assertSessionHasNoErrors();
        $this->post(route('ads.spend.store', $id), ['spend_date' => $day, 'amount' => 25000, 'clicks' => 40])->assertSessionHasNoErrors();
        $this->assertSame(1, DB::table('ad_spend_entries')->count());
        $this->assertSame(25000.0, (float) DB::table('ad_spend_entries')->value('amount'));

        $csv = "Day,Amount spent (IDR),Impressions,Link clicks,Results\n".now()->addDay()->toDateString().",30.000,1500,45,6\nbukan-tanggal,1000,1,1,1\n";
        $this->post(route('ads.spend.import', $id), ['file' => UploadedFile::fake()->createWithContent('meta.csv', $csv)])->assertSessionHasNoErrors();
        $this->assertSame(2, DB::table('ad_spend_entries')->count());
        $this->assertSame(55000.0, (float) DB::table('ad_spend_entries')->sum('amount'));
    }

    public function test_report_links_spend_to_voucher_sales_and_coded_chats(): void
    {
        $this->prepare();
        DB::table('loyalty_vouchers')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => DB::table('tenants')->value('id'), 'code' => 'IKLAN10', 'name' => 'Voucher iklan', 'discount_kind' => 'percent', 'discount_value' => 10,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $id = $this->campaign(['voucher_code' => 'iklan10']);
        $code = (string) DB::table('ad_campaigns')->value('tracking_code');
        $this->post(route('shifts.open'), ['opening_cash' => 50000]);
        $this->post(route('pos.checkout'), ['items' => [['variant_id' => $this->variantId, 'quantity' => 2]], 'payments' => [['method' => 'cash', 'amount' => 150000]], 'cash_received' => 150000])->assertSessionHasNoErrors();
        DB::table('sales')->update(['voucher_code' => 'IKLAN10']);
        $conversation = (string) Str::uuid();
        DB::table('inbox_conversations')->insert(['id' => $conversation, 'tenant_id' => DB::table('tenants')->value('id'), 'channel' => 'whatsapp', 'contact_id' => '628111', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('inbox_messages')->insert(['id' => (string) Str::uuid(), 'tenant_id' => DB::table('tenants')->value('id'), 'conversation_id' => $conversation, 'direction' => 'in', 'body' => 'Halo, saya tertarik. Kode: '.$code, 'created_at' => now(), 'updated_at' => now()]);
        $this->post(route('ads.spend.store', $id), ['spend_date' => now()->toDateString(), 'amount' => 25000]);

        $this->get(route('ads.show', $id))->assertOk()->assertSee('Rp 150.000')->assertSee('Rp 25.000')->assertSee('Hasil baik');
    }

    public function test_cashier_cannot_open_ads(): void
    {
        $this->prepare();
        $this->post(route('staff.store'), ['name' => 'Kasir Uji', 'phone' => '081234567892', 'role' => 'cashier', 'password' => 'kasir12345', 'password_confirmation' => 'kasir12345'])->assertSessionHasNoErrors();
        $this->post('/logout');
        $this->post('/login', ['identity' => '081234567892', 'password' => 'kasir12345']);
        $this->get(route('ads.index'))->assertForbidden();
    }
}
