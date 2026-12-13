<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class InstallmentTest extends TestCase
{
    use RefreshDatabase;

    private string $variantId;

    private string $customerId;

    private function prepare(bool $withShift = true): void
    {
        $this->post('/setup', [
            'owner_name' => 'Pemilik Uji', 'business_name' => 'Toko Elektronik', 'business_type' => 'electronics',
            'phone' => '081234567890', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ])->assertRedirect(route('dashboard'));
        $this->post(route('products.store'), ['name' => 'Kulkas', 'sku' => 'KULKAS', 'unit_id' => DB::table('units')->value('id'), 'price' => 12000000, 'cost_price' => 9000000, 'initial_stock' => 5])->assertRedirect(route('products.index'));
        $this->variantId = (string) DB::table('product_variants')->where('sku', 'KULKAS')->value('id');
        $this->post(route('customers.store'), ['name' => 'Pak Haji']);
        $this->customerId = (string) DB::table('customers')->value('id');
        $this->put(route('installments.settings.save'), [
            'schemes' => [['months' => 12, 'margin' => 10], ['months' => 6, 'margin' => 10]], 'min_dp_percent' => 10, 'fine_enabled' => 1, 'fine_amount' => 25000, 'early_discount_percent' => 50,
        ])->assertSessionHasNoErrors();
        if ($withShift) {
            $this->post(route('shifts.open'), ['opening_cash' => 100000])->assertRedirect(route('pos.index'));
        }
    }

    private function payload(array $overrides = []): array
    {
        return $overrides + [
            'customer_id' => $this->customerId, 'occupation' => 'Pedagang', 'lines' => [['variant_id' => $this->variantId, 'quantity' => 1, 'unit_price' => 12000000]],
            'down_payment' => 1200000, 'tenor_months' => 12, 'first_due_date' => now()->addMonth()->format('Y-m-d'),
        ];
    }

    private function contract(array $overrides = []): string
    {
        $existingIds = DB::table('installment_contracts')->pluck('id');
        $this->post(route('installments.store'), $this->payload($overrides))->assertSessionHasNoErrors();

        return (string) DB::table('installment_contracts')->when($existingIds->isNotEmpty(), fn ($query) => $query->whereNotIn('id', $existingIds))->value('id');
    }

    private function active(): string
    {
        $id = $this->contract();
        $this->post(route('installments.approve', $id))->assertSessionHasNoErrors();
        $this->post(route('installments.activate', $id), ['method' => 'cash'])->assertSessionHasNoErrors();

        return $id;
    }

    private function balance(string $code, string $side = 'debit'): float
    {
        $debit = (float) DB::table('journal_lines')->join('chart_of_accounts', 'chart_of_accounts.id', '=', 'journal_lines.account_id')->where('chart_of_accounts.code', $code)->sum('journal_lines.debit');
        $credit = (float) DB::table('journal_lines')->join('chart_of_accounts', 'chart_of_accounts.id', '=', 'journal_lines.account_id')->where('chart_of_accounts.code', $code)->sum('journal_lines.credit');

        return $side === 'debit' ? $debit - $credit : $credit - $debit;
    }

    public function test_simulation_uses_flat_margin_formula(): void
    {
        $this->prepare();

        $this->get(route('installments.simulate', ['price' => 12000000, 'down_payment' => 0]))->assertOk()->assertSee('1.100.000')->assertSee('2.100.000');
    }

    public function test_contract_locks_margin_and_builds_a_schedule_that_adds_up(): void
    {
        $this->prepare();
        $id = $this->contract();

        $contract = DB::table('installment_contracts')->where('id', $id)->first();
        $this->assertSame('pending', $contract->status);
        $this->assertStringStartsWith('AKD/', $contract->contract_number);
        $this->assertEquals(10800000, (float) $contract->financed_amount);
        $this->assertEquals(1080000, (float) $contract->margin_total);
        $this->assertEquals(11880000, (float) $contract->total_payable);
        $schedule = DB::table('installment_schedules')->where('contract_id', $id)->orderBy('sequence')->get();
        $this->assertCount(12, $schedule);
        $this->assertEquals(990000, (float) $schedule->first()->amount);
        $this->assertEquals(11880000, round((float) $schedule->sum('amount'), 2));
        $this->assertEquals(1080000, round((float) $schedule->sum('margin_amount'), 2));
        $this->assertEquals(10800000, round((float) $schedule->sum('principal_amount'), 2));

        $this->put(route('installments.settings.save'), ['schemes' => [['months' => 12, 'margin' => 25]]]);
        $this->assertEquals(1080000, (float) DB::table('installment_contracts')->where('id', $id)->value('margin_total'));
    }

    public function test_down_payment_and_tenor_rules_are_enforced(): void
    {
        $this->prepare();

        $this->post(route('installments.store'), $this->payload(['down_payment' => 100000]))->assertSessionHasErrors('down_payment');
        $this->post(route('installments.store'), $this->payload(['tenor_months' => 36]))->assertSessionHasErrors('tenor_months');
        $this->assertSame(0, DB::table('installment_contracts')->count());
    }

    public function test_handover_sells_on_credit_defers_margin_and_takes_the_down_payment(): void
    {
        $this->prepare();
        $id = $this->active();

        $contract = DB::table('installment_contracts')->where('id', $id)->first();
        $this->assertSame('active', $contract->status);
        $sale = DB::table('sales')->where('id', $contract->sale_id)->first();
        $this->assertEquals(12000000, (float) $sale->grand_total);
        $this->assertEquals(1200000, (float) $sale->paid_total);
        $this->assertEquals(1080000, $this->balance('2160', 'credit'));
        $this->assertEquals(11880000, $this->balance('1200'));
        $this->assertEquals(0, $this->balance('4040', 'credit'));
        $this->assertEquals(4, (float) DB::table('stock_balances')->where('product_variant_id', $this->variantId)->value('quantity_on_hand'));
        $this->assertSame('down_payment', DB::table('installment_payments')->value('kind'));
        $this->assertEquals(DB::table('journal_lines')->sum('debit'), DB::table('journal_lines')->sum('credit'));
    }

    public function test_handover_needs_approval_and_an_open_shift(): void
    {
        $this->prepare(false);
        $id = $this->contract();

        $this->post(route('installments.activate', $id), ['method' => 'cash'])->assertStatus(422);
        $this->post(route('installments.approve', $id))->assertSessionHasNoErrors();
        $this->post(route('installments.activate', $id), ['method' => 'cash'])->assertSessionHasErrors('shift');
        $this->assertSame('approved', DB::table('installment_contracts')->where('id', $id)->value('status'));
        $this->assertSame(0, DB::table('sales')->count());
    }

    public function test_installment_payment_recognizes_only_its_share_of_margin(): void
    {
        $this->prepare();
        $id = $this->active();

        $this->post(route('installments.pay', $id), ['method' => 'cash'])->assertSessionHasNoErrors();

        $this->assertEquals(90000, $this->balance('4040', 'credit'));
        $this->assertEquals(990000, DB::table('journal_lines')->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')->where('journal_entries.entry_number', 'like', '%pay2')->join('chart_of_accounts', 'chart_of_accounts.id', '=', 'journal_lines.account_id')->where('chart_of_accounts.code', '1010')->sum('journal_lines.debit'));
        $this->assertEquals(1080000 - 90000, $this->balance('2160', 'credit'));
        $this->assertEquals(1200000 + 900000, (float) DB::table('sales')->value('paid_total'));
        $this->assertSame('paid', DB::table('installment_schedules')->where('sequence', 1)->value('status'));
        $this->assertSame(2, DB::table('installment_payments')->count());
    }

    public function test_late_payment_adds_no_margin_and_fine_needs_the_able_flag(): void
    {
        $this->prepare();
        $id = $this->active();
        $scheduleId = (string) DB::table('installment_schedules')->where('sequence', 1)->value('id');
        DB::table('installment_schedules')->where('id', $scheduleId)->update(['due_date' => now()->subDays(10)->toDateString()]);

        $this->post(route('installments.pay', $id), ['method' => 'cash', 'charge_fine' => 1])->assertSessionHasErrors('charge_fine');
        $this->post(route('installments.late', [$id, $scheduleId]), ['late_reason' => 'unable'])->assertSessionHasNoErrors();
        $this->post(route('installments.pay', $id), ['method' => 'cash', 'charge_fine' => 1])->assertSessionHasErrors('charge_fine');
        $this->post(route('installments.late', [$id, $scheduleId]), ['late_reason' => 'able'])->assertSessionHasNoErrors();
        $this->post(route('installments.pay', $id), ['method' => 'cash', 'charge_fine' => 1])->assertSessionHasNoErrors();

        $this->assertEquals(25000, $this->balance('2170', 'credit'));
        $this->assertEquals(0, $this->balance('4040', 'credit') - 90000);
        $this->assertEquals(1080000, (float) DB::table('installment_contracts')->where('id', $id)->value('margin_total'));
    }

    public function test_early_settlement_discounts_remaining_margin_and_closes_the_contract(): void
    {
        $this->prepare();
        $id = $this->active();
        $this->post(route('installments.pay', $id), ['method' => 'cash'])->assertSessionHasNoErrors();

        $this->post(route('installments.settle', $id), ['method' => 'cash'])->assertSessionHasNoErrors();

        $contract = DB::table('installment_contracts')->where('id', $id)->first();
        $this->assertSame('completed', $contract->status);
        $settlement = DB::table('installment_payments')->where('kind', 'settlement')->first();
        $this->assertEquals(10395000, (float) $settlement->amount);
        $this->assertEquals(495000, (float) $settlement->margin_discount);
        $this->assertEquals(0, $this->balance('1200'));
        $this->assertEquals(0, $this->balance('2160', 'credit'));
        $this->assertEquals(585000, $this->balance('4040', 'credit'));
        $this->assertEquals(12000000, (float) DB::table('sales')->value('paid_total'));
    }

    public function test_restructure_respreads_the_remaining_balance_without_extra_charges(): void
    {
        $this->prepare();
        $id = $this->active();
        $this->post(route('installments.pay', $id), ['method' => 'cash'])->assertSessionHasNoErrors();

        $this->post(route('installments.restructure', $id), ['new_months' => 5, 'first_due_date' => now()->addMonths(2)->format('Y-m-d')])->assertSessionHasNoErrors();

        $pending = DB::table('installment_schedules')->where('contract_id', $id)->where('status', 'pending')->get();
        $this->assertCount(5, $pending);
        $this->assertEquals(11 * 990000, round((float) $pending->sum('amount'), 2));
        $this->assertEquals(11 * 90000, round((float) $pending->sum('margin_amount'), 2));
        $this->assertSame(11, DB::table('installment_schedules')->where('status', 'replaced')->count());
        $this->assertSame(1, (int) DB::table('installment_contracts')->where('id', $id)->value('restructure_count'));
        $this->assertEquals(1080000, (float) DB::table('installment_contracts')->where('id', $id)->value('margin_total'));
    }

    public function test_documents_render_and_rejected_contracts_are_closed(): void
    {
        $this->prepare();
        $id = $this->active();
        $paymentId = (string) DB::table('installment_payments')->value('id');

        $this->get(route('installments.contract', $id))->assertOk()->assertSee('MURABAHAH');
        $this->get(route('installments.receipt', [$id, $paymentId]))->assertOk()->assertSee('KWITANSI');
        $this->get(route('installments.index'))->assertOk();
        $this->get(route('installments.show', $id))->assertOk();

        $other = $this->contract();
        $this->post(route('installments.reject', $other), ['reason' => 'Penghasilan belum jelas'])->assertSessionHasNoErrors();
        $this->assertSame('rejected', DB::table('installment_contracts')->where('id', $other)->value('status'));
        $this->post(route('installments.approve', $other))->assertStatus(422);
    }

    public function test_partial_payments_split_margin_and_complete_the_installment(): void
    {
        $this->prepare();
        $id = $this->active();

        $this->post(route('installments.pay', $id), ['method' => 'cash', 'amount' => 400000])->assertSessionHasNoErrors();
        $schedule = DB::table('installment_schedules')->where('sequence', 1)->first();
        $this->assertSame('pending', $schedule->status);
        $this->assertEquals(400000, (float) $schedule->paid_amount);
        $this->assertEquals(round(400000 * 90000 / 990000, 2), (float) $schedule->paid_margin);
        $this->assertEquals(round(400000 * 90000 / 990000, 2), $this->balance('4040', 'credit'));

        $this->post(route('installments.pay', $id), ['method' => 'cash', 'amount' => 600000])->assertSessionHasErrors('amount');
        $this->post(route('installments.pay', $id), ['method' => 'cash'])->assertSessionHasNoErrors();

        $schedule = DB::table('installment_schedules')->where('sequence', 1)->first();
        $this->assertSame('paid', $schedule->status);
        $this->assertEquals(990000, (float) $schedule->paid_amount);
        $this->assertEquals(90000, (float) $schedule->paid_margin);
        $this->assertEquals(900000, (float) $schedule->paid_principal);
        $this->assertEquals(90000, $this->balance('4040', 'credit'));
        $this->assertEquals(1200000 + 900000, (float) DB::table('sales')->value('paid_total'));
    }

    public function test_settlement_after_a_partial_payment_only_charges_the_remainder(): void
    {
        $this->prepare();
        $id = $this->active();
        $this->post(route('installments.pay', $id), ['method' => 'cash', 'amount' => 495000])->assertSessionHasNoErrors();

        $this->post(route('installments.settle', $id), ['method' => 'cash'])->assertSessionHasNoErrors();

        $this->assertSame('completed', DB::table('installment_contracts')->where('id', $id)->value('status'));
        $this->assertEquals(0, $this->balance('1200'));
        $this->assertEquals(0, $this->balance('2160', 'credit'));
        $this->assertEquals(12000000, (float) DB::table('sales')->value('paid_total'));
    }

    public function test_fine_is_charged_only_once_per_installment(): void
    {
        $this->prepare();
        $id = $this->active();
        $scheduleId = (string) DB::table('installment_schedules')->where('sequence', 1)->value('id');
        DB::table('installment_schedules')->where('id', $scheduleId)->update(['due_date' => now()->subDays(5)->toDateString()]);
        $this->post(route('installments.late', [$id, $scheduleId]), ['late_reason' => 'able']);

        $this->post(route('installments.pay', $id), ['method' => 'cash', 'amount' => 100000, 'charge_fine' => 1])->assertSessionHasNoErrors();
        $this->post(route('installments.pay', $id), ['method' => 'cash', 'amount' => 100000, 'charge_fine' => 1])->assertSessionHasErrors('charge_fine');

        $this->assertEquals(25000, $this->balance('2170', 'credit'));
    }

    public function test_whatsapp_reminder_opens_a_prefilled_chat_and_is_logged(): void
    {
        $this->prepare();
        $id = $this->active();
        $scheduleId = (string) DB::table('installment_schedules')->where('sequence', 1)->value('id');

        $this->post(route('installments.remind', [$id, $scheduleId]))->assertSessionHasErrors('phone');

        DB::table('customers')->where('id', $this->customerId)->update(['phone' => '0812-3456-7890']);
        $response = $this->post(route('installments.remind', [$id, $scheduleId]));
        $response->assertRedirectContains('https://wa.me/6281234567890?text=');
        $this->assertSame(1, DB::table('installment_communications')->where('channel', 'whatsapp')->count());
    }

    public function test_communication_history_is_recorded_and_shown(): void
    {
        $this->prepare();
        $id = $this->active();

        $this->post(route('installments.communications', $id), ['channel' => 'phone', 'note' => 'Janji bayar tanggal 20'])->assertSessionHasNoErrors();
        $this->post(route('installments.communications', $id), ['channel' => 'telegram', 'note' => 'x'])->assertSessionHasErrors('channel');

        $this->get(route('installments.show', $id))->assertOk()->assertSee('Janji bayar tanggal 20');
    }

    public function test_catalog_shows_the_installment_simulation_only_when_enabled(): void
    {
        $this->prepare();
        $this->put(route('catalog.settings.update'), ['slug' => 'toko-uji', 'catalog_enabled' => 1, 'catalog_whatsapp' => '0812-3456-7890'])->assertSessionHasNoErrors();
        $this->post(route('catalog.settings.products'), ['visible' => [(string) DB::table('products')->value('id')]])->assertSessionHasNoErrors();
        $productId = (string) DB::table('products')->value('id');
        $this->post('/logout');

        $this->get(route('catalog.product', ['toko-uji', $productId]))->assertOk()->assertDontSee('Simulasi cicilan syariah');

        DB::table('tenants')->update(['settings' => json_encode(['installment' => ['schemes' => [12 => 10], 'min_dp_percent' => 10, 'show_in_catalog' => true]] + (json_decode((string) DB::table('tenants')->value('settings'), true) ?: []))]);
        $this->get(route('catalog.product', ['toko-uji', $productId]))->assertOk()->assertSee('Simulasi cicilan syariah')->assertSee('990.000');
    }
}
