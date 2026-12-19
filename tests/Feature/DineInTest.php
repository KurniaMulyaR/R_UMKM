<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class DineInTest extends TestCase
{
    use RefreshDatabase;

    private string $tableId;

    private string $tehVariant;

    private string $nasiVariant;

    private string $gulaVariant;

    private string $teaProductId;

    private string $sizeGroupId;

    private string $sizeLarge;

    private string $sugarMod;

    private function prepare(): void
    {
        $this->post('/setup', [
            'owner_name' => 'Pemilik Uji', 'business_name' => 'Warung Dine', 'business_type' => 'food',
            'phone' => '081234567890', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ])->assertRedirect(route('dashboard'));
        $tenantId = (string) DB::table('tenants')->value('id');
        $unitId = DB::table('units')->value('id');
        foreach (['Minuman', 'Makanan'] as $name) {
            DB::table('product_categories')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'name' => $name, 'sort_order' => 5, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
        $drink = (string) DB::table('product_categories')->where('name', 'Minuman')->value('id');
        $food = (string) DB::table('product_categories')->where('name', 'Makanan')->value('id');
        $this->post(route('products.store'), ['name' => 'Es Teh', 'category_id' => $drink, 'unit_id' => $unitId, 'price' => 5000, 'cost_price' => 2000, 'initial_stock' => 50])->assertSessionHasNoErrors();
        $this->post(route('products.store'), ['name' => 'Nasi Goreng', 'category_id' => $food, 'unit_id' => $unitId, 'price' => 20000, 'cost_price' => 9000, 'initial_stock' => 30])->assertSessionHasNoErrors();
        $this->post(route('products.store'), ['name' => 'Gula', 'unit_id' => $unitId, 'price' => 1000, 'cost_price' => 500, 'initial_stock' => 100])->assertSessionHasNoErrors();
        $this->tehVariant = (string) DB::table('product_variants')->join('products', 'products.id', '=', 'product_variants.product_id')->where('products.name', 'Es Teh')->value('product_variants.id');
        $this->nasiVariant = (string) DB::table('product_variants')->join('products', 'products.id', '=', 'product_variants.product_id')->where('products.name', 'Nasi Goreng')->value('product_variants.id');
        $this->gulaVariant = (string) DB::table('product_variants')->join('products', 'products.id', '=', 'product_variants.product_id')->where('products.name', 'Gula')->value('product_variants.id');
        $this->teaProductId = (string) DB::table('products')->where('name', 'Es Teh')->value('id');

        $this->post(route('shifts.open'), ['opening_cash' => 100000]);
        $this->post(route('dinein.setup.areas'), ['name' => 'Teras'])->assertSessionHasNoErrors();
        $areaId = (string) DB::table('dining_areas')->value('id');
        $this->post(route('dinein.setup.tables'), ['dining_area_id' => $areaId, 'names' => 'T1, T2', 'seats' => 4])->assertSessionHasNoErrors();
        $this->tableId = (string) DB::table('dining_tables')->where('name', 'T1')->value('id');
        foreach (['Bar', 'Dapur'] as $station) {
            $this->post(route('dinein.setup.stations'), ['name' => $station])->assertSessionHasNoErrors();
        }
        $this->post(route('dinein.setup.category-station', $drink), ['kitchen_station_id' => DB::table('kitchen_stations')->where('name', 'Bar')->value('id')])->assertSessionHasNoErrors();
        $this->post(route('dinein.setup.category-station', $food), ['kitchen_station_id' => DB::table('kitchen_stations')->where('name', 'Dapur')->value('id')])->assertSessionHasNoErrors();

        $this->post(route('dinein.setup.groups'), ['name' => 'Ukuran', 'min_select' => 1, 'max_select' => 1])->assertSessionHasNoErrors();
        $this->sizeGroupId = (string) DB::table('modifier_groups')->where('name', 'Ukuran')->value('id');
        $this->post(route('dinein.setup.modifiers', $this->sizeGroupId), ['name' => 'Besar', 'price_delta' => 2000])->assertSessionHasNoErrors();
        $this->post(route('dinein.setup.modifiers', $this->sizeGroupId), ['name' => 'Kecil', 'price_delta' => 0])->assertSessionHasNoErrors();
        $this->sizeLarge = (string) DB::table('modifiers')->where('name', 'Besar')->value('id');
        $this->post(route('dinein.setup.groups'), ['name' => 'Tambahan', 'min_select' => 0, 'max_select' => 0])->assertSessionHasNoErrors();
        $extraGroup = (string) DB::table('modifier_groups')->where('name', 'Tambahan')->value('id');
        $this->post(route('dinein.setup.modifiers', $extraGroup), ['name' => 'Extra gula', 'price_delta' => 1000, 'ingredient_variant_id' => $this->gulaVariant, 'ingredient_quantity' => 0.5])->assertSessionHasNoErrors();
        $this->sugarMod = (string) DB::table('modifiers')->where('name', 'Extra gula')->value('id');
        $this->post(route('dinein.setup.attach'), ['product_id' => $this->teaProductId, 'group_ids' => [$this->sizeGroupId, $extraGroup]])->assertSessionHasNoErrors();
    }

    private function openOrder(): string
    {
        $this->post(route('dinein.open', $this->tableId))->assertRedirect();

        return (string) DB::table('dine_orders')->where('status', 'open')->value('id');
    }

    private function add(string $orderId, string $variant, array $extra = []): void
    {
        $this->post(route('dinein.items.add', $orderId), array_merge(['variant_id' => $variant, 'quantity' => 1], $extra))->assertSessionHasNoErrors();
    }

    private function stock(string $variantId): float
    {
        return (float) DB::table('stock_balances')->where('product_variant_id', $variantId)->value('quantity_on_hand');
    }

    public function test_modifier_rules_price_and_station_tickets(): void
    {
        $this->prepare();
        $orderId = $this->openOrder();

        $this->post(route('dinein.items.add', $orderId), ['variant_id' => $this->tehVariant, 'quantity' => 1])->assertSessionHasErrors('modifier_ids');
        $this->add($orderId, $this->tehVariant, ['modifier_ids' => [$this->sizeLarge, $this->sugarMod], 'note' => 'es sedikit']);
        $this->add($orderId, $this->nasiVariant);

        $teh = DB::table('dine_order_items')->where('name', 'Es Teh')->first();
        $this->assertEquals(8000, $teh->unit_price);
        $this->post(route('dinein.send', $orderId))->assertSessionHasNoErrors();

        $this->assertSame(2, DB::table('kitchen_tickets')->count());
        $barTicket = DB::table('kitchen_tickets')->where('kitchen_station_id', DB::table('kitchen_stations')->where('name', 'Bar')->value('id'))->first();
        $this->get(route('dinein.kitchen', ['station' => $barTicket->kitchen_station_id]))->assertOk()->assertSee('Es Teh')->assertSee('Besar')->assertDontSee('Nasi Goreng');
        $this->post(route('dinein.send', $orderId))->assertSessionHasErrors('items');
    }

    public function test_ticket_status_flow_marks_items_served(): void
    {
        $this->prepare();
        $orderId = $this->openOrder();
        $this->add($orderId, $this->nasiVariant);
        $this->post(route('dinein.send', $orderId));
        $ticket = DB::table('kitchen_tickets')->first();

        $this->post(route('dinein.ticket.status', $ticket->id), ['status' => 'ready'])->assertSessionHasErrors('status');
        foreach (['preparing', 'ready', 'done'] as $status) {
            $this->post(route('dinein.ticket.status', $ticket->id), ['status' => $status])->assertSessionHasNoErrors();
        }
        $this->assertSame('served', DB::table('dine_order_items')->value('status'));
    }

    public function test_sent_items_need_a_reason_to_cancel_and_are_audited(): void
    {
        $this->prepare();
        $orderId = $this->openOrder();
        $this->add($orderId, $this->nasiVariant);
        $itemId = (string) DB::table('dine_order_items')->value('id');
        $this->delete(route('dinein.items.remove', [$orderId, $itemId]))->assertRedirect();
        $this->assertSame(0, DB::table('dine_order_items')->count());

        $this->add($orderId, $this->nasiVariant);
        $itemId = (string) DB::table('dine_order_items')->value('id');
        $this->post(route('dinein.send', $orderId));
        $this->delete(route('dinein.items.remove', [$orderId, $itemId]))->assertStatus(422);
        $this->post(route('dinein.items.cancel', [$orderId, $itemId]), ['reason' => ''])->assertSessionHasErrors('reason');
        $this->post(route('dinein.items.cancel', [$orderId, $itemId]), ['reason' => 'Pelanggan batal'])->assertSessionHasNoErrors();

        $this->assertSame('cancelled', DB::table('dine_order_items')->value('status'));
        $this->assertSame('cancelled', DB::table('kitchen_tickets')->value('status'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'dine_item.cancelled', 'subject_id' => $itemId]);
    }

    public function test_paying_creates_one_sale_deducts_stock_and_frees_the_table(): void
    {
        $this->prepare();
        $orderId = $this->openOrder();
        $this->add($orderId, $this->tehVariant, ['modifier_ids' => [$this->sizeLarge, $this->sugarMod], 'quantity' => 2]);
        $this->add($orderId, $this->nasiVariant);

        $payload = ['client_transaction_id' => (string) Str::uuid(), 'method' => 'cash', 'cash_received' => 100000];
        $this->post(route('dinein.pay', $orderId), $payload)->assertSessionHasErrors('order');
        $this->post(route('dinein.send', $orderId));

        $this->post(route('dinein.pay', $orderId), $payload)->assertSessionHasNoErrors();
        $sale = DB::table('sales')->first();
        $this->assertEquals(36000, $sale->grand_total);
        $this->assertEquals(48.0, $this->stock($this->tehVariant));
        $this->assertEquals(29.0, $this->stock($this->nasiVariant));
        $this->assertEquals(99.0, $this->stock($this->gulaVariant));
        $this->assertSame('paid', DB::table('dine_orders')->where('id', $orderId)->value('status'));
        $this->assertSame(0, DB::table('dine_orders')->where('status', 'open')->count());

        $this->post(route('dinein.pay', $orderId), $payload)->assertSessionHasNoErrors();
        $this->assertSame(1, DB::table('sales')->count());
        $this->post(route('dinein.pay', $orderId), ['client_transaction_id' => (string) Str::uuid(), 'method' => 'cash'])->assertSessionHasErrors('order');
    }

    public function test_split_bill_pays_each_label_separately_and_closes_after_the_last(): void
    {
        $this->prepare();
        $orderId = $this->openOrder();
        $this->add($orderId, $this->nasiVariant, ['bill_label' => 'Andi']);
        $this->add($orderId, $this->tehVariant, ['modifier_ids' => [$this->sizeGroupId ? DB::table('modifiers')->where('name', 'Kecil')->value('id') : ''], 'bill_label' => 'Budi']);
        $this->post(route('dinein.send', $orderId));

        $this->post(route('dinein.pay', $orderId), ['client_transaction_id' => (string) Str::uuid(), 'method' => 'cash', 'cash_received' => 20000, 'bill_label' => 'Andi'])->assertSessionHasNoErrors();
        $this->assertSame('open', DB::table('dine_orders')->where('id', $orderId)->value('status'));
        $this->assertEquals(20000, DB::table('sales')->value('grand_total'));

        $this->post(route('dinein.pay', $orderId), ['client_transaction_id' => (string) Str::uuid(), 'method' => 'bank_transfer', 'bill_label' => 'Budi'])->assertSessionHasNoErrors();
        $this->assertSame('paid', DB::table('dine_orders')->where('id', $orderId)->value('status'));
        $this->assertSame(2, DB::table('sales')->count());
    }

    public function test_cash_received_must_cover_the_total(): void
    {
        $this->prepare();
        $orderId = $this->openOrder();
        $this->add($orderId, $this->nasiVariant);
        $this->post(route('dinein.send', $orderId));

        $this->post(route('dinein.pay', $orderId), ['client_transaction_id' => (string) Str::uuid(), 'method' => 'cash', 'cash_received' => 5000])->assertSessionHasErrors('cash_received');
        $this->assertSame(0, DB::table('sales')->count());
        $this->assertEquals(30.0, $this->stock($this->nasiVariant));
    }

    public function test_move_and_merge_tables(): void
    {
        $this->prepare();
        $orderId = $this->openOrder();
        $this->add($orderId, $this->nasiVariant);
        $second = (string) DB::table('dining_tables')->where('name', 'T2')->value('id');

        $this->post(route('dinein.move', $orderId), ['table_id' => $second])->assertSessionHasNoErrors();
        $this->assertSame($second, DB::table('dine_orders')->where('id', $orderId)->value('dining_table_id'));

        $this->post(route('dinein.open', $this->tableId));
        $other = (string) DB::table('dine_orders')->where('dining_table_id', $this->tableId)->value('id');
        $this->add($other, $this->nasiVariant);
        $this->post(route('dinein.move', $other), ['table_id' => $second])->assertSessionHasErrors('table_id');

        $this->post(route('dinein.merge', $other), ['into_order_id' => $orderId])->assertRedirect(route('dinein.order', $orderId));
        $this->assertSame(2, DB::table('dine_order_items')->where('dine_order_id', $orderId)->count());
        $this->assertSame('merged', DB::table('dine_orders')->where('id', $other)->value('status'));
        $this->get(route('dinein.tables'))->assertOk()->assertSee('T1');
    }
}
