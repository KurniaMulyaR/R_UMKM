<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class TenantIdIsolationTest extends TestCase
{
    use RefreshDatabase;

    public function test_store_cannot_read_or_mutate_another_tenants_employee_payroll_or_support_ticket_by_id(): void
    {
        $this->post('/setup', [
            'owner_name' => 'Pemilik A', 'business_name' => 'Toko A', 'business_type' => 'grocery',
            'phone' => '081234567801', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ])->assertRedirect(route('dashboard'));

        $now = now();
        $userB = (string) Str::uuid();
        $tenantB = (string) Str::uuid();
        $outletB = (string) Str::uuid();
        $membershipB = (string) Str::uuid();
        $roleB = (string) Str::uuid();
        $employeeB = (string) Str::uuid();
        $runB = (string) Str::uuid();
        $itemB = (string) Str::uuid();
        $ticketB = (string) Str::uuid();

        DB::table('users')->insert([
            'id' => $userB, 'name' => 'Pemilik B', 'phone' => '081234567802', 'password' => Hash::make('rahasia123'),
            'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('tenants')->insert([
            'id' => $tenantB, 'name' => 'Toko B', 'slug' => 'toko-b-'.Str::lower(Str::random(6)), 'business_type' => 'grocery',
            'timezone' => 'Asia/Jakarta', 'currency' => 'IDR', 'status' => 'active', 'created_by_user_id' => $userB,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('outlets')->insert([
            'id' => $outletB, 'tenant_id' => $tenantB, 'name' => 'Outlet B', 'code' => 'UTAMA', 'timezone' => 'Asia/Jakarta',
            'is_default' => true, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('tenant_user')->insert([
            'id' => $membershipB, 'tenant_id' => $tenantB, 'user_id' => $userB, 'status' => 'active', 'joined_at' => $now,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('roles')->insert([
            'id' => $roleB, 'tenant_id' => $tenantB, 'name' => 'Pemilik', 'key' => 'owner', 'is_system' => true,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('tenant_user_roles')->insert([
            'id' => (string) Str::uuid(), 'tenant_user_id' => $membershipB, 'role_id' => $roleB, 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('user_outlet')->insert([
            'id' => (string) Str::uuid(), 'tenant_user_id' => $membershipB, 'outlet_id' => $outletB, 'is_default' => true,
            'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('employees')->insert([
            'id' => $employeeB, 'tenant_id' => $tenantB, 'outlet_id' => $outletB, 'name' => 'Karyawan Rahasia B',
            'position' => 'Kasir', 'base_salary' => 5000000, 'fixed_allowance' => 0, 'status' => 'active',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('payroll_runs')->insert([
            'id' => $runB, 'tenant_id' => $tenantB, 'outlet_id' => $outletB, 'period_key' => '2026-11',
            'status' => 'draft', 'total_net' => 5000000, 'created_by_user_id' => $userB, 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('payroll_items')->insert([
            'id' => $itemB, 'tenant_id' => $tenantB, 'payroll_run_id' => $runB, 'employee_id' => $employeeB,
            'employee_name' => 'Karyawan Rahasia B', 'position' => 'Kasir', 'base_salary' => 5000000,
            'allowance' => 0, 'bonus' => 0, 'deduction' => 0, 'net_pay' => 5000000, 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('support_tickets')->insert([
            'id' => $ticketB, 'tenant_id' => $tenantB, 'created_by_user_id' => $userB, 'subject' => 'Tiket privat Toko B',
            'category' => 'other', 'priority' => 'normal', 'status' => 'open', 'last_message_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('support_ticket_messages')->insert([
            'id' => (string) Str::uuid(), 'support_ticket_id' => $ticketB, 'user_id' => $userB, 'is_platform_reply' => false,
            'body' => 'Pesan privat Toko B', 'created_at' => $now, 'updated_at' => $now,
        ]);

        $this->get(route('employees.show', $employeeB))->assertNotFound();
        $this->put(route('employees.update', $employeeB), ['name' => 'Diubah A', 'base_salary' => 1])->assertNotFound();
        $this->post(route('employees.status', [$employeeB, 'inactive']))->assertNotFound();
        $this->post(route('employees.reviews.store', $employeeB), ['reviewed_on' => '2026-11-27', 'rating' => 1])->assertNotFound();

        $this->get(route('payroll.show', $runB))->assertNotFound();
        $this->put(route('payroll.items.update', $runB), ['items' => []])->assertNotFound();
        $this->delete(route('payroll.destroy', $runB))->assertNotFound();
        $this->get(route('payroll.slip', [$runB, $itemB]))->assertNotFound();
        $this->post(route('payroll.post', $runB))->assertNotFound();
        $this->post(route('payroll.pay', $runB), ['method' => 'cash'])->assertNotFound();

        $this->get(route('support.show', $ticketB))->assertNotFound();
        $this->post(route('support.reply', $ticketB), ['body' => 'Balasan lintas toko'])->assertNotFound();

        $this->post(route('outlets.switch', $outletB))->assertNotFound();
        $outletA = (string) DB::table('outlets')->where('tenant_id', DB::table('tenants')->where('name', 'Toko A')->value('id'))->value('id');
        $this->post(route('outlets.revoke'), ['outlet_id' => $outletA, 'tenant_user_id' => $membershipB])->assertNotFound();

        $this->assertSame('Karyawan Rahasia B', DB::table('employees')->where('id', $employeeB)->value('name'));
        $this->assertSame('active', DB::table('employees')->where('id', $employeeB)->value('status'));
        $this->assertSame('draft', DB::table('payroll_runs')->where('id', $runB)->value('status'));
        $this->assertSame(0, DB::table('employee_reviews')->where('employee_id', $employeeB)->count());
        $this->assertSame(1, DB::table('support_ticket_messages')->where('support_ticket_id', $ticketB)->count());
        $this->assertSame('active', DB::table('user_outlet')->where('tenant_user_id', $membershipB)->where('outlet_id', $outletB)->value('status'));
    }
}
