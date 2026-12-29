<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RentalAssetLinkTest extends TestCase
{
    use RefreshDatabase;

    private string $unitId;

    private string $assetId;

    private function prepare(): void
    {
        $this->post('/setup', [
            'owner_name' => 'Pemilik Uji', 'business_name' => 'Rental Kamera', 'business_type' => 'other',
            'phone' => '081234567890', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ])->assertRedirect(route('dashboard'));
        $this->post(route('rentals.items.store'), [
            'name' => 'Kamera Mirrorless', 'rate_day' => 100000, 'deposit_amount' => 200000, 'replacement_value' => 1000000,
            'late_fee_type' => 'none', 'initial_units' => 1,
        ])->assertRedirect(route('rentals.items'));
        $this->unitId = (string) DB::table('rental_units')->value('id');
        $this->post(route('shifts.open'), ['opening_cash' => 100000])->assertRedirect(route('pos.index'));
        $this->post(route('assets.store'), ['quick' => 1, 'name' => 'Kamera Sony A7', 'purchase_date' => now()->subMonths(2)->toDateString(), 'purchase_cost' => 15000000])->assertSessionHasNoErrors();
        $this->assetId = (string) DB::table('business_assets')->value('id');
    }

    public function test_unit_links_to_one_asset_only_and_link_can_be_removed(): void
    {
        $this->prepare();
        $this->patch(route('rentals.units.asset', $this->unitId), ['business_asset_id' => $this->assetId])->assertRedirect(route('rentals.items'));
        $this->assertSame($this->assetId, DB::table('rental_units')->where('id', $this->unitId)->value('business_asset_id'));

        $this->post(route('rentals.units.store', DB::table('rental_items')->value('id')), [])->assertRedirect();
        $second = (string) DB::table('rental_units')->where('id', '!=', $this->unitId)->value('id');
        $this->patch(route('rentals.units.asset', $second), ['business_asset_id' => $this->assetId])->assertSessionHasErrors('business_asset_id');

        $this->patch(route('rentals.units.asset', $this->unitId), ['business_asset_id' => ''])->assertRedirect();
        $this->assertNull(DB::table('rental_units')->where('id', $this->unitId)->value('business_asset_id'));
        $this->patch(route('rentals.units.asset', $this->unitId), ['business_asset_id' => (string) \Illuminate\Support\Str::uuid()])->assertSessionHasErrors('business_asset_id');
    }

    public function test_asset_shows_rented_status_then_rental_revenue_against_maintenance_cost(): void
    {
        $this->prepare();
        $this->patch(route('rentals.units.asset', $this->unitId), ['business_asset_id' => $this->assetId])->assertRedirect();
        $this->post(route('rentals.store'), ['renter_name' => 'Budi', 'starts_at' => now()->format('Y-m-d\TH:i'), 'due_at' => now()->addDay()->format('Y-m-d\TH:i'), 'rate_basis' => 'auto', 'units' => [$this->unitId]])->assertSessionHasNoErrors();
        $rentalId = (string) DB::table('rentals')->value('id');
        $this->post(route('rentals.pickup', $rentalId), ['payment_method' => 'cash'])->assertSessionHasNoErrors();

        $this->get(route('assets.index'))->assertOk()->assertSee('Disewakan');
        $this->get(route('assets.show', $this->assetId))->assertOk()->assertSee('Disewakan ke Budi');

        $lineId = (string) DB::table('rental_lines')->value('id');
        $this->post(route('rentals.complete', $rentalId), ['returned_at' => now()->addHours(20)->format('Y-m-d\TH:i'), 'settle_method' => 'cash', 'lines' => [$lineId => ['condition' => 'good']]])->assertSessionHasNoErrors();
        $this->post(route('assets.maintenance.store', $this->assetId), ['performed_at' => now()->toDateString(), 'description' => 'Bersih sensor', 'cost' => 30000, 'paid_from' => 'none'])->assertRedirect();

        $this->get(route('assets.show', $this->assetId))->assertOk()->assertSee('Tersedia')->assertSee('Rp 100.000')->assertSee('Rp 70.000');
        $this->get(route('assets.report'))->assertOk()->assertSee('Alat sewa: pendapatan vs biaya servis')->assertSee('Kamera Sony A7');
    }
}
