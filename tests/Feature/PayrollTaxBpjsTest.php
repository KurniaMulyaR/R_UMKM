<?php

namespace Tests\Feature;

use App\Support\PayrollCalculator;
use App\Support\PayrollRates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PayrollTaxBpjsTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function prepare(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-15 09:00', 'Asia/Jakarta'));
        $this->post('/setup', [
            'owner_name' => 'Pemilik Uji', 'business_name' => 'Warung Pajak', 'business_type' => 'grocery',
            'phone' => '081234567890', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ])->assertRedirect(route('dashboard'));
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function hire(string $name, float $salary, float $allowance = 0, array $extra = []): string
    {
        $this->post(route('employees.store'), array_merge(['name' => $name, 'position' => 'Kasir', 'base_salary' => $salary, 'fixed_allowance' => $allowance, 'tax_section' => 1, 'employment_type' => 'tetap',
            'ptkp_status' => 'TK/0', 'npwp' => '1234567890123456', 'bpjs_kesehatan_enrolled' => 1, 'bpjs_tk_enrolled' => 1], $extra))->assertSessionHasNoErrors();

        return (string) DB::table('employees')->where('name', $name)->value('id');
    }

    private function enable(bool $bpjs = true, bool $pph = true): void
    {
        $this->put(route('payroll.settings.save'), ['bpjs_enabled' => $bpjs ? 1 : 0, 'pph21_enabled' => $pph ? 1 : 0, 'jkk_rate' => 0.24, 'employer_premium_taxable' => 1, 'umk' => 0])->assertSessionHasNoErrors();
    }

    private function balance(string $code): float
    {
        return (float) DB::table('journal_lines')->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->join('chart_of_accounts', 'chart_of_accounts.id', '=', 'journal_lines.account_id')->where('chart_of_accounts.code', $code)
            ->whereIn('journal_entries.status', ['posted', 'reversed'])->sum(DB::raw('journal_lines.debit - journal_lines.credit'));
    }

    public function test_ter_tables_are_complete_and_match_official_examples(): void
    {
        $rates = PayrollRates::all();
        $this->assertCount(44, $rates['ter']['A']);
        $this->assertCount(40, $rates['ter']['B']);
        $this->assertCount(41, $rates['ter']['C']);
        $this->assertSame(2.0, PayrollCalculator::terRate($rates, 'TK/0', 10000000));
        $this->assertSame(6.0, PayrollCalculator::terRate($rates, 'K/0', 15000000));
        $this->assertSame(0.0, PayrollCalculator::terRate($rates, 'TK/0', 5400000));
        $this->assertSame(0.25, PayrollCalculator::terRate($rates, 'TK/0', 5400001));
        $this->assertSame(1.0, PayrollCalculator::terRate($rates, 'K/1', 9200000));
        $this->assertSame(1.5, PayrollCalculator::terRate($rates, 'K/3', 10950000));
        $this->assertSame(34.0, PayrollCalculator::terRate($rates, 'TK/0', 2000000000));
        $this->assertSame(11055000.0, PayrollCalculator::pasal17($rates['pasal17'], 113700000));
        $this->assertSame(0.0, PayrollCalculator::pasal17($rates['pasal17'], 0));
    }

    public function test_december_uses_pasal_17_and_nets_off_tax_already_withheld(): void
    {
        $this->prepare();
        $rates = PayrollRates::all();
        $rates['bpjs']['jht']['employee'] = 1;
        $rates['bpjs']['jp']['employee'] = 0;
        $employee = (object) ['bpjs_kesehatan_enrolled' => 0, 'bpjs_tk_enrolled' => 1, 'ptkp_status' => 'K/0', 'employment_type' => 'tetap', 'npwp' => '1', 'joined_on' => null];
        $item = (object) ['base_salary' => 15000000, 'allowance' => 0, 'bonus' => 0, 'pph21_override' => null];
        $settings = ['bpjs_enabled' => true, 'pph21_enabled' => true, 'jkk_rate' => 0.24, 'employer_premium_taxable' => false, 'umk' => 0.0];

        $december = PayrollCalculator::compute($employee, $item, '2026-12', $settings, $rates, ['gross' => 165000000.0, 'pension' => 1650000.0, 'tax' => 9900000.0, 'count' => 11]);
        $this->assertSame(1155000.0, $december['pph21']);
        $this->assertSame('pasal17', $december['pph21_method']);
        $this->assertNull($december['tax_warning']);

        $may = PayrollCalculator::compute($employee, $item, '2026-05', $settings, $rates, null);
        $this->assertSame(900000.0, $may['pph21']);
        $this->assertSame('ter', $may['pph21_method']);

        $withoutNpwp = clone $employee;
        $withoutNpwp->npwp = '';
        $noNpwp = PayrollCalculator::compute($withoutNpwp, $item, '2026-05', $settings, $rates, null);
        $this->assertSame(1080000.0, $noNpwp['pph21']);
    }

    public function test_bpjs_and_pph21_flow_through_journal_and_remittance(): void
    {
        $this->prepare();
        $this->hire('Sari', 8000000, 1000000);
        $this->enable();
        $this->post(route('payroll.store'), ['period' => '2026-05'])->assertSessionHasNoErrors();
        $run = DB::table('payroll_runs')->first();
        $item = DB::table('payroll_items')->first();

        $this->assertEquals(90000.0, (float) $item->bpjs_kes_employee);
        $this->assertEquals(180000.0, (float) $item->bpjs_jht_employee);
        $this->assertEquals(90000.0, (float) $item->bpjs_jp_employee);
        $this->assertEquals(360000.0, (float) $item->bpjs_kes_company);
        $this->assertEquals(333000.0, (float) $item->bpjs_jht_company);
        $this->assertEquals(180000.0, (float) $item->bpjs_jp_company);
        $this->assertEquals(21600.0, (float) $item->bpjs_jkk_company);
        $this->assertEquals(27000.0, (float) $item->bpjs_jkm_company);
        $this->assertEquals(9408600.0, (float) $item->taxable_gross);
        $this->assertEquals(164650.0, (float) $item->pph21);
        $this->assertSame('ter', $item->pph21_method);
        $this->assertEquals(8475350.0, (float) $item->net_pay);
        $this->assertEquals(8475350.0, (float) DB::table('payroll_runs')->where('id', $run->id)->value('total_net'));

        $this->post(route('payroll.remit', $run->id), ['kind' => 'pph21', 'method' => 'bank_transfer'])->assertSessionHasErrors('payroll');

        $this->post(route('payroll.post', $run->id))->assertSessionHasNoErrors();
        $this->assertEquals(9000000.0, $this->balance('6010'));
        $this->assertEquals(921600.0, $this->balance('6011'));
        $this->assertEquals(-8475350.0, $this->balance('2020'));
        $this->assertEquals(-450000.0, $this->balance('2021'));
        $this->assertEquals(-831600.0, $this->balance('2022'));
        $this->assertEquals(-164650.0, $this->balance('2023'));
        $this->assertEquals(0.0, (float) DB::table('journal_lines')->sum('debit') - (float) DB::table('journal_lines')->sum('credit'));

        $this->post(route('payroll.pay', $run->id), ['method' => 'bank_transfer'])->assertSessionHasNoErrors();
        foreach (['bpjs_kesehatan', 'bpjs_ketenagakerjaan', 'pph21'] as $kind) {
            $this->post(route('payroll.remit', $run->id), ['kind' => $kind, 'method' => 'bank_transfer', 'reference' => 'NTPN-1'])->assertSessionHasNoErrors();
            $this->post(route('payroll.remit', $run->id), ['kind' => $kind, 'method' => 'bank_transfer'])->assertSessionHasErrors('payroll');
        }
        foreach (['2020', '2021', '2022', '2023'] as $code) {
            $this->assertEquals(0.0, $this->balance($code), 'saldo '.$code);
        }
        $this->assertEquals(3, DB::table('payroll_remittances')->count());
        $this->assertSame('2026-06-10', (string) DB::table('payroll_remittances')->where('kind', 'pph21')->value('due_on'));
        $this->assertSame('2026-06-15', (string) DB::table('payroll_remittances')->where('kind', 'bpjs_ketenagakerjaan')->value('due_on'));

        $this->get(route('payroll.slip', [$run->id, $item->id]))->assertOk()->assertSee('PPh 21')->assertSee('BPJS JHT');
        $export = $this->get(route('payroll.export', $run->id));
        $export->assertOk();
        $this->assertStringContainsString('Sari', $export->streamedContent());
    }

    public function test_everything_is_off_by_default_so_existing_payroll_is_unchanged(): void
    {
        $this->prepare();
        $this->hire('Sari', 8000000, 1000000);
        $this->post(route('payroll.store'), ['period' => '2026-05'])->assertSessionHasNoErrors();
        $item = DB::table('payroll_items')->first();
        $this->assertEquals(9000000.0, (float) $item->net_pay);
        $this->assertEquals(0.0, (float) $item->pph21);
        $this->assertEquals(0.0, (float) $item->bpjs_kes_employee);
        $run = DB::table('payroll_runs')->first();
        $this->post(route('payroll.post', $run->id))->assertSessionHasNoErrors();
        $this->assertEquals(9000000.0, $this->balance('6010'));
        $this->assertEquals(0.0, $this->balance('2021'));
        $this->assertEquals(0.0, $this->balance('6011'));
    }

    public function test_pph21_can_be_overridden_and_daily_workers_are_manual(): void
    {
        $this->prepare();
        $this->hire('Sari', 8000000, 1000000);
        $this->hire('Joko', 150000, 0, ['employment_type' => 'harian']);
        $this->enable(false, true);
        $this->post(route('payroll.store'), ['period' => '2026-05'])->assertSessionHasNoErrors();
        $run = DB::table('payroll_runs')->first();
        $sari = DB::table('payroll_items')->where('employee_name', 'Sari')->first();
        $joko = DB::table('payroll_items')->where('employee_name', 'Joko')->first();
        $this->assertEquals(0.0, (float) $joko->pph21);
        $this->assertSame('manual', $joko->pph21_method);
        $this->assertNotNull($joko->tax_warning);
        $this->assertEquals(0.0, (float) $sari->bpjs_kes_employee);
        $this->assertEquals(157500.0, (float) $sari->pph21);

        $payload = [$sari->id => ['bonus' => 0, 'deduction' => 0, 'pph21' => 100000], $joko->id => ['bonus' => 0, 'deduction' => 0, 'pph21' => '']];
        $this->put(route('payroll.items.update', $run->id), ['items' => $payload])->assertSessionHasNoErrors();
        $sari = DB::table('payroll_items')->where('id', $sari->id)->first();
        $this->assertEquals(100000.0, (float) $sari->pph21);
        $this->assertSame('manual', $sari->pph21_method);
        $this->assertEquals(8900000.0, (float) $sari->net_pay);

        $payload[$sari->id]['pph21'] = '';
        $this->put(route('payroll.items.update', $run->id), ['items' => $payload])->assertSessionHasNoErrors();
        $sari = DB::table('payroll_items')->where('id', $sari->id)->first();
        $this->assertSame('ter', $sari->pph21_method);
        $this->assertNull($sari->pph21_override);
    }

    public function test_december_without_january_to_november_history_shows_a_warning(): void
    {
        $this->prepare();
        $this->hire('Sari', 8000000, 1000000);
        $this->enable(false, true);
        $this->post(route('payroll.store'), ['period' => '2026-12'])->assertSessionHasNoErrors();
        $item = DB::table('payroll_items')->first();
        $this->assertSame('pasal17', $item->pph21_method);
        $this->assertStringContainsString('Riwayat', (string) $item->tax_warning);
        $this->get(route('payroll.show', $item->payroll_run_id))->assertOk()->assertSee('Riwayat');
    }

    public function test_december_nets_off_tax_from_posted_earlier_months(): void
    {
        $this->prepare();
        $this->hire('Sari', 15000000, 0, ['ptkp_status' => 'K/0']);
        $this->enable(false, true);
        for ($month = 1; $month <= 11; $month++) {
            $period = sprintf('2026-%02d', $month);
            $this->post(route('payroll.store'), ['period' => $period])->assertSessionHasNoErrors();
            $runId = (string) DB::table('payroll_runs')->where('period_key', $period)->value('id');
            $this->assertEquals(900000.0, (float) DB::table('payroll_items')->where('payroll_run_id', $runId)->value('pph21'));
            DB::table('payroll_runs')->where('id', $runId)->update(['status' => 'posted']);
        }
        $this->post(route('payroll.store'), ['period' => '2026-12'])->assertSessionHasNoErrors();
        $item = DB::table('payroll_items')->join('payroll_runs', 'payroll_runs.id', '=', 'payroll_items.payroll_run_id')->where('payroll_runs.period_key', '2026-12')->select('payroll_items.*')->first();
        // Tanpa iuran pensiun: neto = 180jt - 6jt biaya jabatan = 174jt; PKP = 115,5jt; pajak = 3jt + 15% x 55,5jt = 11.325.000; dikurangi 9.900.000.
        $this->assertEquals(1425000.0, (float) $item->pph21);
        $this->assertNull($item->tax_warning);
    }

    public function test_settings_validate_jkk_and_cashier_cannot_open_them(): void
    {
        $this->prepare();
        $this->put(route('payroll.settings.save'), ['jkk_rate' => 9.99])->assertSessionHasErrors('jkk_rate');
        $this->get(route('payroll.settings'))->assertOk()->assertSee('BPJS Kesehatan');
        $this->post(route('staff.store'), ['name' => 'Kasir Uji', 'phone' => '081234567892', 'role' => 'cashier', 'password' => 'kasir12345', 'password_confirmation' => 'kasir12345'])->assertSessionHasNoErrors();
        $this->post('/logout')->assertRedirect(route('login'));
        $this->post('/login', ['identity' => '081234567892', 'password' => 'kasir12345'])->assertRedirect(route('dashboard'));
        $this->get(route('payroll.settings'))->assertForbidden();
        $this->put(route('payroll.settings.save'), ['jkk_rate' => 0.24])->assertForbidden();
    }

    public function test_platform_parameters_override_rates_validate_and_reset(): void
    {
        $this->prepare();
        DB::table('users')->where('phone', '081234567890')->update(['is_platform_admin' => true]);
        $this->get(route('platform.payroll.index'))->assertOk()->assertSee('ter_category');

        $bpjs = PayrollRates::defaults()['bpjs'];
        $bpjs['jp']['wage_cap'] = 5000000;
        $this->put(route('platform.payroll.update', 'bpjs'), ['value' => json_encode($bpjs), 'reason' => 'Uji batas JP'])->assertSessionHasNoErrors();
        $this->assertSame(5000000, PayrollRates::all()['bpjs']['jp']['wage_cap']);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'platform.payroll_parameter_changed')->count());

        $this->put(route('platform.payroll.update', 'bpjs'), ['value' => '{bukan json', 'reason' => 'Uji galat'])->assertSessionHasErrors('value');
        $badTer = PayrollRates::defaults()['ter'];
        $badTer['A'][0][0] = 99999999999;
        $this->put(route('platform.payroll.update', 'ter'), ['value' => json_encode($badTer), 'reason' => 'Batas tidak berurutan'])->assertSessionHasErrors('value');
        $this->put(route('platform.payroll.update', 'unknown'), ['value' => '{"a":1}', 'reason' => 'Kunci salah'])->assertNotFound();

        $this->delete(route('platform.payroll.reset', 'bpjs'), ['reason' => 'Kembali ke bawaan'])->assertSessionHasNoErrors();
        $this->assertSame(11086300, PayrollRates::all()['bpjs']['jp']['wage_cap']);
    }
}
