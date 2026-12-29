<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AssetStocktakeTest extends TestCase
{
    use RefreshDatabase;

    private function prepare(): void
    {
        $this->post('/setup', [
            'owner_name' => 'Pemilik Uji', 'business_name' => 'Warung Uji', 'business_type' => 'grocery',
            'phone' => '081234567890', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ])->assertRedirect(route('dashboard'));
        foreach (['Freezer', 'Etalase', 'Timbangan'] as $name) {
            $this->post(route('assets.store'), ['quick' => 1, 'name' => $name, 'purchase_date' => now()->subMonth()->toDateString(), 'purchase_cost' => 2000000])->assertSessionHasNoErrors();
        }
    }

    private function start(): string
    {
        $this->post(route('assets.stocktakes.store'), ['title' => 'Opname Uji'])->assertRedirect();

        return (string) DB::table('asset_stocktakes')->value('id');
    }

    public function test_labels_page_lists_assets_with_codes(): void
    {
        $this->prepare();
        $this->get(route('assets.labels'))->assertOk()->assertSee('AST-0001')->assertSee('Etalase');
        $id = DB::table('business_assets')->where('name', 'Freezer')->value('id');
        $this->get(route('assets.labels', ['ids' => [$id]]))->assertOk()->assertSee('Freezer')->assertDontSee('Etalase');
    }

    public function test_starting_snapshots_assets_and_only_one_open_stocktake_is_allowed(): void
    {
        $this->prepare();
        $id = $this->start();
        $this->assertSame(3, DB::table('asset_stocktake_items')->where('asset_stocktake_id', $id)->count());
        $this->post(route('assets.stocktakes.store'), [])->assertSessionHasErrors('title');
        $this->assertSame(1, DB::table('asset_stocktakes')->count());
    }

    public function test_scanning_by_url_or_code_marks_found_once_and_rejects_unknown_codes(): void
    {
        $this->prepare();
        $id = $this->start();
        $freezer = DB::table('business_assets')->where('name', 'Freezer')->first();

        $this->postJson(route('assets.stocktakes.scan', $id), ['code' => route('assets.show', $freezer->id), 'condition' => 'needs_service'])->assertOk()->assertJson(['ok' => true, 'already' => false, 'remaining' => 2]);
        $item = DB::table('asset_stocktake_items')->where('business_asset_id', $freezer->id)->first();
        $this->assertTrue((bool) $item->found);
        $this->assertSame('needs_service', $item->condition);

        $this->postJson(route('assets.stocktakes.scan', $id), ['code' => 'ast-0002'])->assertOk()->assertJson(['ok' => true, 'name' => 'Etalase']);
        $this->postJson(route('assets.stocktakes.scan', $id), ['code' => 'AST-0001'])->assertOk()->assertJson(['already' => true]);
        $this->postJson(route('assets.stocktakes.scan', $id), ['code' => 'AST-9999'])->assertNotFound()->assertJson(['ok' => false]);
    }

    public function test_completing_marks_unscanned_assets_missing_and_blocks_further_scans(): void
    {
        $this->prepare();
        $id = $this->start();
        $this->postJson(route('assets.stocktakes.scan', $id), ['code' => 'AST-0001'])->assertOk();
        $timbangan = DB::table('asset_stocktake_items')->where('asset_code', 'AST-0003')->first();
        $this->post(route('assets.stocktakes.item', [$id, $timbangan->id]), ['found' => '1', 'condition' => 'damaged', 'note' => 'Retak'])->assertRedirect();

        $this->post(route('assets.stocktakes.complete', $id))->assertRedirect();
        $this->assertSame('completed', DB::table('asset_stocktakes')->value('status'));
        $this->assertSame(1, DB::table('asset_stocktake_items')->where('found', false)->count());
        $this->assertSame('AST-0002', DB::table('asset_stocktake_items')->where('found', false)->value('asset_code'));

        $this->postJson(route('assets.stocktakes.scan', $id), ['code' => 'AST-0002'])->assertStatus(409);
        $this->post(route('assets.stocktakes.complete', $id))->assertNotFound();
        $this->get(route('assets.stocktakes.show', $id))->assertOk()->assertSee('Tidak ditemukan')->assertSee('Retak');
        $this->get(route('assets.stocktakes.index'))->assertOk()->assertSee('tidak ditemukan 1');
    }
}
