<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AdvanceTest extends TestCase
{
    use RefreshDatabase;

    private string $employeeId;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function prepare(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-10 09:00', 'Asia/Jakarta'));
        $this->post('/setup', [
            'owner_name' => 'Pemilik Uji', 'business_name' => 'Toko Kasbon', 'business_type' => 'grocery',
            'phone' => '081234567890', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ])->assertRedirect(route('dashboard'));
        $this->post(route('employees.store'), ['name' => 'Andi', 'position' => 'Kasir', 'base_salary' => 3000000])->assertSessionHasNoErrors();
        $this->employeeId = (string) DB::table('employees')->value('id');
    }

    private function advance(float $amount = 1200000, int $months = 3, string $method = 'cash'): string
    {
        $existingIds = DB::table('employee_advances')->where('employee_id', $this->employeeId)->pluck('id')->all();
        $this->post(route('advances.store'), ['employee_id' => $this->employeeId, 'amount' => $amount, 'installments' => $months, 'method' => $method, 'advanced_on' => '2026-12-10'])->assertSessionHasNoErrors();

        return (string) DB::table('employee_advances')->where('employee_id', $this->employeeId)->whereNotIn('id', $existingIds)->value('id');
    }

    private function balanceOf(string $code): float
    {
        return (float) DB::table('journal_lines')->join('chart_of_accounts', 'chart_of_accounts.id', '=', 'journal_lines.account_id')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')->where('chart_of_accounts.code', $code)->whereIn('journal_entries.status', ['posted', 'reversed'])
            ->sum(DB::raw('journal_lines.debit - journal_lines.credit'));
    }

    public function test_disbursing_an_advance_journals_a_receivable_against_cash(): void
    {
        $this->prepare();
        $id = $this->advance();

        $advance = DB::table('employee_advances')->where('id', $id)->first();
        $this->assertSame('KSB/2026/00001', $advance->advance_number);
        $this->assertEquals(400000, $advance->monthly_installment);
        $this->assertEquals(1200000, $this->balanceOf('1250'));
        $this->assertEquals(-1200000, $this->balanceOf('1010'));
        $this->get(route('advances.show', $id))->assertOk()->assertSee('Andi');
    }

    public function test_payroll_suggests_the_installment_and_posting_repays_the_receivable(): void
    {
        $this->prepare();
        $id = $this->advance();

        $this->post(route('payroll.store'), ['period' => '2026-12'])->assertSessionHasNoErrors();
        $item = DB::table('payroll_items')->first();
        $this->assertEquals(400000, $item->advance_deduction);
        $this->assertEquals(2600000, $item->net_pay);

        $runId = (string) DB::table('payroll_runs')->value('id');
        $this->post(route('payroll.post', $runId))->assertSessionHasNoErrors();

        $this->assertEquals(3000000, $this->balanceOf('6010'));
        $this->assertEquals(800000, $this->balanceOf('1250'));
        $this->assertEquals(-2600000, $this->balanceOf('2020'));
        $advance = DB::table('employee_advances')->where('id', $id)->first();
        $this->assertEquals(400000, $advance->repaid_total);
        $this->assertSame('active', $advance->status);
        $this->assertSame(1, DB::table('employee_advance_repayments')->where('source', 'payroll')->count());
    }

    public function test_the_last_installments_settle_the_advance(): void
    {
        $this->prepare();
        $id = $this->advance(500000, 1);
        $this->post(route('payroll.store'), ['period' => '2026-12']);
        $this->post(route('payroll.post', (string) DB::table('payroll_runs')->value('id')))->assertSessionHasNoErrors();

        $this->assertSame('settled', DB::table('employee_advances')->where('id', $id)->value('status'));
        $this->assertEquals(0, $this->balanceOf('1250'));
    }

    public function test_deduction_cannot_exceed_the_outstanding_balance(): void
    {
        $this->prepare();
        $this->advance(300000, 1);
        $this->post(route('payroll.store'), ['period' => '2026-12']);
        $runId = (string) DB::table('payroll_runs')->value('id');
        $itemId = (string) DB::table('payroll_items')->value('id');

        $this->put(route('payroll.items.update', $runId), ['items' => [$itemId => ['advance' => 999000]]])->assertSessionHasErrors('items');
        $this->assertEquals(300000, DB::table('payroll_items')->value('advance_deduction'));
    }

    public function test_cash_repayment_reduces_the_balance_and_cannot_overpay(): void
    {
        $this->prepare();
        $id = $this->advance(1000000, 2);

        $this->post(route('advances.repay', $id), ['amount' => 1500000, 'method' => 'cash', 'paid_on' => '2026-12-10'])->assertSessionHasErrors('amount');
        $this->post(route('advances.repay', $id), ['amount' => 400000, 'method' => 'cash', 'paid_on' => '2026-12-10'])->assertSessionHasNoErrors();

        $this->assertEquals(400000, DB::table('employee_advances')->where('id', $id)->value('repaid_total'));
        $this->assertEquals(600000, $this->balanceOf('1250'));
    }

    public function test_cancelling_reverses_the_journal_but_not_after_a_repayment(): void
    {
        $this->prepare();
        $id = $this->advance(1000000, 2);
        $this->post(route('advances.cancel', $id), ['reason' => 'Salah input'])->assertSessionHasNoErrors();

        $this->assertSame('cancelled', DB::table('employee_advances')->where('id', $id)->value('status'));
        $this->assertEquals(0, $this->balanceOf('1250'));
        $this->assertEquals(0, $this->balanceOf('1010'));

        $second = $this->advance(500000, 1);
        $this->post(route('advances.repay', $second), ['amount' => 100000, 'method' => 'cash', 'paid_on' => '2026-12-10']);
        $this->post(route('advances.cancel', $second), ['reason' => 'Coba batal'])->assertSessionHasErrors('reason');
        $this->assertSame('active', DB::table('employee_advances')->where('id', $second)->value('status'));
    }

    public function test_attendance_fill_keeps_the_advance_deduction(): void
    {
        $this->prepare();
        $this->advance(600000, 3);
        $this->post(route('payroll.store'), ['period' => '2026-12']);
        $runId = (string) DB::table('payroll_runs')->value('id');

        $this->post(route('attendance.payroll.fill', $runId))->assertSessionHasNoErrors();

        $item = DB::table('payroll_items')->first();
        $this->assertEquals(200000, $item->advance_deduction);
        $this->assertEquals((float) $item->base_salary + (float) $item->allowance + (float) $item->bonus - (float) $item->deduction - 200000, (float) $item->net_pay);
    }
}
