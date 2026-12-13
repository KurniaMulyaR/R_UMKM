<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RentalTest extends TestCase
{
    use RefreshDatabase;

    private string $unitId;

    private function prepare(bool $withShift = true): void
    {
        $this->post('/setup', [
            'owner_name' => 'Pemilik Uji', 'business_name' => 'Rental Kamera', 'business_type' => 'other',
            'phone' => '081234567890', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ])->assertRedirect(route('dashboard'));
        $this->post(route('rentals.items.store'), [
            'name' => 'Kamera Mirrorless', 'rate_day' => 100000, 'rate_week' => 500000, 'deposit_amount' => 200000, 'replacement_value' => 1000000,
            'late_fee_type' => 'fixed', 'late_fee_value' => 50000, 'late_grace_minutes' => 0, 'cleaning_fee' => 25000, 'initial_units' => 1,
        ])->assertRedirect(route('rentals.items'));
        $this->unitId = (string) DB::table('rental_units')->value('id');
        if ($withShift) {
            $this->post(route('shifts.open'), ['opening_cash' => 100000])->assertRedirect(route('pos.index'));
        }
    }

    private function book(array $overrides = []): string
    {
        $this->post(route('rentals.store'), $overrides + [
            'renter_name' => 'Budi', 'renter_phone' => '0812', 'starts_at' => now()->format('Y-m-d\TH:i'), 'due_at' => now()->addDay()->format('Y-m-d\TH:i'),
            'rate_basis' => 'auto', 'units' => [$this->unitId],
        ])->assertSessionHasNoErrors();

        return (string) DB::table('rentals')->orderByDesc('created_at')->value('id');
    }

    private function sumByCode(string $code, string $column): float
    {
        return (float) DB::table('journal_lines')->join('chart_of_accounts', 'chart_of_accounts.id', '=', 'journal_lines.account_id')->where('chart_of_accounts.code', $code)->sum('journal_lines.'.$column);
    }

    private function pickup(string $id, string $method = 'cash'): void
    {
        $this->post(route('rentals.pickup', $id), ['payment_method' => $method])->assertSessionHasNoErrors();
    }

    public function test_item_creation_makes_coded_units(): void
    {
        $this->prepare();

        $this->assertSame('ALT-001', DB::table('rental_items')->value('code'));
        $this->assertSame('ALT-001-01', DB::table('rental_units')->value('unit_code'));
        $this->post(route('rentals.items.store'), ['name' => 'Tanpa tarif', 'late_fee_type' => 'none'])->assertSessionHasErrors('rate_day');
    }

    public function test_booking_is_priced_numbered_and_overlap_is_blocked(): void
    {
        $this->prepare();
        $id = $this->book();

        $rental = DB::table('rentals')->where('id', $id)->first();
        $this->assertStringStartsWith('SEW/', $rental->rental_number);
        $this->assertSame('booked', $rental->status);
        $this->assertEquals(100000, (float) $rental->rental_fee);
        $this->assertEquals(200000, (float) $rental->deposit_held);

        $this->post(route('rentals.store'), ['renter_name' => 'Siti', 'starts_at' => now()->addHours(2)->format('Y-m-d\TH:i'), 'due_at' => now()->addDays(2)->format('Y-m-d\TH:i'), 'rate_basis' => 'auto', 'units' => [$this->unitId]])
            ->assertSessionHasErrors('units');
        $this->assertSame(1, DB::table('rentals')->count());

        $this->post(route('rentals.store'), ['renter_name' => 'Siti', 'starts_at' => now()->addDays(3)->format('Y-m-d\TH:i'), 'due_at' => now()->addDays(4)->format('Y-m-d\TH:i'), 'rate_basis' => 'auto', 'units' => [$this->unitId]])
            ->assertSessionHasNoErrors();
        $this->assertSame(2, DB::table('rentals')->count());
    }

    public function test_pickup_posts_fee_as_revenue_and_deposit_as_liability_on_the_shift(): void
    {
        $this->prepare();
        $id = $this->book();
        $this->pickup($id);

        $this->assertSame('active', DB::table('rentals')->where('id', $id)->value('status'));
        $this->assertEquals(100000, $this->sumByCode('4020', 'credit'));
        $this->assertEquals(200000, $this->sumByCode('2150', 'credit'));
        $this->assertEquals(300000, $this->sumByCode('1010', 'debit'));
        $this->assertNotNull(DB::table('journal_entries')->where('source_type', 'rental')->value('cash_shift_id'));
        $this->assertEquals(DB::table('journal_lines')->sum('debit'), DB::table('journal_lines')->sum('credit'));
    }

    public function test_cash_pickup_requires_an_open_shift(): void
    {
        $this->prepare(false);
        $id = $this->book();

        $this->post(route('rentals.pickup', $id), ['payment_method' => 'cash'])->assertSessionHasErrors('shift');
        $this->assertSame('booked', DB::table('rentals')->where('id', $id)->value('status'));
        $this->assertSame(0, DB::table('journal_entries')->count());
    }

    public function test_two_days_late_charges_fee_and_refunds_the_rest_of_the_deposit(): void
    {
        $this->prepare();
        $id = $this->book();
        $this->pickup($id);
        $lineId = (string) DB::table('rental_lines')->value('id');
        $returned = now()->addDays(3)->format('Y-m-d\TH:i');

        $this->post(route('rentals.complete', $id), ['returned_at' => $returned, 'settle_method' => 'cash', 'lines' => [$lineId => ['condition' => 'good']]])->assertSessionHasNoErrors();

        $rental = DB::table('rentals')->where('id', $id)->first();
        $this->assertSame('completed', $rental->status);
        $this->assertEquals(100000, (float) $rental->late_fee);
        $this->assertEquals(100000, (float) $rental->deposit_refunded);
        $this->assertEquals(100000, $this->sumByCode('4030', 'credit'));
        $this->assertEquals(0, $this->sumByCode('2150', 'credit') - $this->sumByCode('2150', 'debit'));
        $this->assertSame('available', DB::table('rental_units')->value('status'));
    }

    public function test_heavy_damage_exceeding_deposit_collects_the_shortfall_and_blocks_the_unit(): void
    {
        $this->prepare();
        $id = $this->book();
        $this->pickup($id);
        $lineId = (string) DB::table('rental_lines')->value('id');

        $this->post(route('rentals.complete', $id), ['returned_at' => now()->format('Y-m-d\TH:i'), 'settle_method' => 'cash', 'lines' => [$lineId => ['condition' => 'damaged_heavy', 'damage_percent' => 50]]])->assertSessionHasNoErrors();

        $rental = DB::table('rentals')->where('id', $id)->first();
        $this->assertEquals(500000, (float) $rental->condition_charges);
        $this->assertEquals(300000, (float) $rental->extra_collected);
        $this->assertEquals(0, (float) $rental->deposit_refunded);
        $this->assertEquals(500000, $this->sumByCode('4030', 'credit'));
        $this->assertSame('damaged', DB::table('rental_units')->value('status'));
        $this->post(route('rentals.store'), ['renter_name' => 'Lain', 'starts_at' => now()->addDays(5)->format('Y-m-d\TH:i'), 'due_at' => now()->addDays(6)->format('Y-m-d\TH:i'), 'rate_basis' => 'auto', 'units' => [$this->unitId]])->assertSessionHasErrors('units');
    }

    public function test_credit_shortfall_needs_a_registered_customer(): void
    {
        $this->prepare();
        $id = $this->book();
        $this->pickup($id);
        $lineId = (string) DB::table('rental_lines')->value('id');

        $this->post(route('rentals.complete', $id), ['settle_method' => 'credit', 'lines' => [$lineId => ['condition' => 'lost']]])->assertSessionHasErrors('customer_id');
        $this->assertSame('active', DB::table('rentals')->where('id', $id)->value('status'));
        $this->assertSame(1, DB::table('journal_entries')->count());
    }

    public function test_extension_adds_fee_and_blocks_when_next_booking_collides(): void
    {
        $this->prepare();
        $id = $this->book();
        $this->pickup($id);

        $this->post(route('rentals.extend', $id), ['due_at' => now()->addDays(2)->format('Y-m-d\TH:i'), 'payment_method' => 'cash'])->assertSessionHasNoErrors();
        $this->assertEquals(200000, (float) DB::table('rentals')->where('id', $id)->value('rental_fee'));
        $this->assertEquals(200000, $this->sumByCode('4020', 'credit'));

        $this->book(['renter_name' => 'Next', 'starts_at' => now()->addDays(4)->format('Y-m-d\TH:i'), 'due_at' => now()->addDays(5)->format('Y-m-d\TH:i')]);
        $this->post(route('rentals.extend', $id), ['due_at' => now()->addDays(4)->addHours(5)->format('Y-m-d\TH:i'), 'payment_method' => 'cash'])->assertSessionHasErrors('units');
    }

    public function test_only_booked_rentals_can_be_cancelled_and_cashier_is_forbidden(): void
    {
        $this->prepare();
        $id = $this->book();

        $this->post(route('rentals.cancel', $id), ['reason' => 'Batal sepihak'])->assertSessionHasNoErrors();
        $this->assertSame('cancelled', DB::table('rentals')->where('id', $id)->value('status'));
        $this->post(route('rentals.cancel', $id), ['reason' => 'Lagi'])->assertStatus(422);

        $this->get(route('rentals.report'))->assertOk();
        $this->get(route('rentals.items'))->assertOk();
        $this->get(route('rentals.index'))->assertOk();
    }
}
