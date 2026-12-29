<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class CashierRoleAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_cashier_is_denied_owner_and_manager_payroll_tax_period_audit_and_settings_routes(): void
    {
        $this->post('/setup', [
            'owner_name' => 'Pemilik Uji', 'business_name' => 'Warung Uji', 'business_type' => 'grocery',
            'phone' => '081234567891', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ])->assertRedirect(route('dashboard'));

        $this->post(route('staff.store'), [
            'name' => 'Kasir Uji', 'phone' => '081234567892', 'role' => 'cashier',
            'password' => 'kasir12345', 'password_confirmation' => 'kasir12345',
        ])->assertSessionHasNoErrors();
        $tenantId = (string) DB::table('tenants')->value('id');
        $originalTenant = DB::table('tenants')->where('id', $tenantId)->first();
        $before = [
            'payroll_runs' => DB::table('payroll_runs')->where('tenant_id', $tenantId)->count(),
            'journal_entries' => DB::table('journal_entries')->where('tenant_id', $tenantId)->count(),
            'accounting_periods' => DB::table('accounting_periods')->where('tenant_id', $tenantId)->count(),
            'audit_logs' => DB::table('audit_logs')->where('tenant_id', $tenantId)->count(),
        ];

        $this->post('/logout')->assertRedirect(route('login'));
        $this->post('/login', ['identity' => '081234567892', 'password' => 'kasir12345'])->assertRedirect(route('dashboard'));
        $this->get(route('pos.index'))->assertOk();

        $missingId = (string) Str::uuid();
        foreach ([
            fn () => $this->get(route('assets.report')),
            fn () => $this->get(route('site.services')),
            fn () => $this->post(route('site.services.suggest')),
            fn () => $this->post(route('site.services.request'), ['type' => 'seo_setup']),
            fn () => $this->get(route('assets.damage.index')),
            fn () => $this->get(route('assets.labels')),
            fn () => $this->post(route('assets.stocktakes.store'), []),
            fn () => $this->post(route('assets.damage.take', $missingId)),
            fn () => $this->get(route('assets.attachments.show', [$missingId, $missingId])),
            fn () => $this->get(route('payroll.index')),
            fn () => $this->post(route('payroll.store'), ['period' => now()->format('Y-m')]),
            fn () => $this->get(route('payroll.show', $missingId)),
            fn () => $this->put(route('payroll.items.update', $missingId), ['items' => []]),
            fn () => $this->delete(route('payroll.destroy', $missingId)),
            fn () => $this->get(route('payroll.slip', [$missingId, $missingId])),
            fn () => $this->post(route('payroll.post', $missingId)),
            fn () => $this->post(route('payroll.pay', $missingId), ['method' => 'cash']),
            fn () => $this->get(route('ai.index')),
            fn () => $this->get(route('ai.summaries')),
            fn () => $this->get(route('ai.insights')),
            fn () => $this->post(route('expenses.draft'), ['text' => 'bensin 50rb']),
            fn () => $this->get(route('purchasing.restock')),
            fn () => $this->post(route('purchasing.whatsapp', $missingId)),
            fn () => $this->post(route('purchasing.restock.draft'), ['items' => []]),
            fn () => $this->post(route('purchasing.scan'), ['text' => 'nota']),
            fn () => $this->get(route('purchasing.scan.review')),
            fn () => $this->post(route('purchasing.scan.create'), ['items' => []]),
            fn () => $this->post(route('ai.ask'), ['question' => 'untung berapa?']),
            fn () => $this->get(route('ai.settings')),
            fn () => $this->put(route('ai.settings.save'), ['model' => 'claude-haiku-5-5']),
            fn () => $this->get(route('payroll.settings')),
            fn () => $this->put(route('payroll.settings.save'), ['jkk_rate' => 0.24]),
            fn () => $this->post(route('payroll.recalculate', $missingId)),
            fn () => $this->get(route('payroll.export', $missingId)),
            fn () => $this->post(route('payroll.remit', $missingId), ['kind' => 'pph21', 'method' => 'cash']),
            fn () => $this->get(route('reports.ppn')),
            fn () => $this->post(route('reports.ppn.pay'), ['amount' => 1, 'method' => 'bank_transfer', 'paid_on' => now()->toDateString()]),
            fn () => $this->get(route('reports.periods')),
            fn () => $this->post(route('reports.periods.close'), ['period' => now()->subMonth()->format('Y-m')]),
            fn () => $this->post(route('reports.periods.reopen'), ['reason' => 'Uji kasir']),
            fn () => $this->get(route('audit-logs.index')),
            fn () => $this->get(route('settings.edit')),
            fn () => $this->put(route('settings.update'), [
                'name' => 'Nama Diubah Kasir', 'timezone' => 'Asia/Jakarta', 'receipt_width' => '58',
                'ppn_enabled' => 0, 'ppn_rate' => 11, 'ppn_mode' => 'exclusive',
            ]),
        ] as $attempt) {
            $attempt()->assertForbidden();
        }

        $this->assertSame($before['payroll_runs'], DB::table('payroll_runs')->where('tenant_id', $tenantId)->count());
        $this->assertSame($before['journal_entries'], DB::table('journal_entries')->where('tenant_id', $tenantId)->count());
        $this->assertSame($before['accounting_periods'], DB::table('accounting_periods')->where('tenant_id', $tenantId)->count());
        $this->assertSame($before['audit_logs'], DB::table('audit_logs')->where('tenant_id', $tenantId)->count());
        $this->assertSame($originalTenant->name, DB::table('tenants')->where('id', $tenantId)->value('name'));
    }
}
