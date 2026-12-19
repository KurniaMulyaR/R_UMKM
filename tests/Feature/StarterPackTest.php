<?php

namespace Tests\Feature;

use App\Support\StarterPacks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class StarterPackTest extends TestCase
{
    use RefreshDatabase;

    private string $tenantId;

    private function prepare(string $type = 'grocery', array $extra = []): void
    {
        $this->post('/setup', array_merge([
            'owner_name' => 'Pemilik Uji', 'business_name' => 'Toko Paket', 'business_type' => $type,
            'phone' => '081234567890', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ], $extra))->assertRedirect(route('dashboard'));
        $this->tenantId = (string) DB::table('tenants')->value('id');
    }

    public function test_page_lists_packs_and_apply_adds_items(): void
    {
        $this->prepare('building');
        $this->get(route('settings.starter-pack'))->assertOk()->assertSee('Toko bangunan');

        $this->post(route('settings.starter-pack.apply'), ['pack' => 'building'])->assertSessionHas('success');

        $pack = StarterPacks::all()['building'];
        foreach ($pack['categories'] as $name) {
            $this->assertDatabaseHas('product_categories', ['tenant_id' => $this->tenantId, 'name' => $name]);
        }
        foreach ($pack['expense_accounts'] as $code => $name) {
            $this->assertDatabaseHas('chart_of_accounts', ['tenant_id' => $this->tenantId, 'code' => (string) $code, 'name' => $name, 'account_type' => 'expense']);
        }
        $this->assertDatabaseHas('audit_logs', ['tenant_id' => $this->tenantId, 'action' => 'starter_pack.applied']);
        $settings = json_decode((string) DB::table('tenants')->value('settings'), true);
        $this->assertArrayHasKey('building', $settings['starter_packs']);
    }

    public function test_applying_twice_adds_nothing_new(): void
    {
        $this->prepare('food');
        $this->post(route('settings.starter-pack.apply'), ['pack' => 'food']);
        $counts = [DB::table('units')->count(), DB::table('product_categories')->count(), DB::table('chart_of_accounts')->count(), DB::table('inbox_quick_replies')->count()];

        $this->post(route('settings.starter-pack.apply'), ['pack' => 'food'])->assertSessionHas('success', 'Paket sudah terpasang semua; tidak ada yang perlu ditambahkan.');

        $this->assertSame($counts, [DB::table('units')->count(), DB::table('product_categories')->count(), DB::table('chart_of_accounts')->count(), DB::table('inbox_quick_replies')->count()]);
    }

    public function test_existing_names_and_footer_are_not_overwritten(): void
    {
        $this->prepare('workshop');
        $firstCategory = StarterPacks::all()['workshop']['categories'][0];
        DB::table('product_categories')->insert(['id' => (string) \Illuminate\Support\Str::uuid(), 'tenant_id' => $this->tenantId, 'name' => mb_strtoupper($firstCategory), 'sort_order' => 9, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('tenants')->where('id', $this->tenantId)->update(['settings' => json_encode(['document_footer' => 'Footer saya'])]);

        $this->post(route('settings.starter-pack.apply'), ['pack' => 'workshop']);

        $this->assertSame(1, DB::table('product_categories')->where('tenant_id', $this->tenantId)->whereRaw('lower(name) = ?', [mb_strtolower($firstCategory)])->count());
        $settings = json_decode((string) DB::table('tenants')->value('settings'), true);
        $this->assertSame('Footer saya', $settings['document_footer']);
    }

    public function test_pack_expense_category_can_be_posted(): void
    {
        $this->prepare('catering');
        $this->post(route('settings.starter-pack.apply'), ['pack' => 'catering']);
        $code = (string) array_key_first(StarterPacks::all()['catering']['expense_accounts']);

        $this->get(route('expenses.index'))->assertOk()->assertSee(StarterPacks::all()['catering']['expense_accounts'][$code]);
        $this->post(route('expenses.store'), ['category' => $code, 'amount' => 50000, 'method' => 'cash', 'spent_at' => now()->toDateString()])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('expenses', ['tenant_id' => $this->tenantId, 'total' => 50000]);
    }

    public function test_setup_applies_pack_only_when_requested(): void
    {
        $this->prepare('phone', ['starter_pack' => 1]);
        $this->assertDatabaseHas('units', ['tenant_id' => $this->tenantId, 'name' => StarterPacks::all()['phone']['units'][0][0] ?? 'Pcs']);
        $this->assertGreaterThan(0, DB::table('inbox_quick_replies')->where('tenant_id', $this->tenantId)->count());
    }

    public function test_setup_without_flag_adds_nothing(): void
    {
        $this->prepare('phone');
        $this->assertSame(0, DB::table('inbox_quick_replies')->where('tenant_id', $this->tenantId)->count());
    }
}
