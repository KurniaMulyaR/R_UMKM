<?php

namespace App\Console\Commands;

use App\Support\InboxSettings;
use App\Support\WhatsAppReminder;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class SendWhatsAppReminders extends Command
{
    protected $signature = 'reminders:send';

    protected $description = 'Kirim pengingat cicilan, sewa, dan servis aset lewat template WhatsApp resmi untuk usaha yang mengaktifkannya (sekali per kejadian).';

    private const MAX_ATTEMPTS = 3;

    public function handle(): int
    {
        $sent = 0;
        foreach (DB::table('whatsapp_settings')->where('reminder_enabled', true)->get() as $setting) {
            $tenant = DB::table('tenants')->where('id', $setting->tenant_id)->first();
            if (! $tenant || ! InboxSettings::isReady($setting)) {
                continue;
            }
            $now = now($tenant->timezone);
            if ($now->hour < (int) $setting->reminder_send_hour) {
                continue;
            }
            $sent += $this->installments($tenant, $setting, $now) + $this->rentals($tenant, $setting, $now) + $this->assets($tenant, $setting, $now);
        }
        $this->info("Pengingat terkirim: {$sent}");

        return self::SUCCESS;
    }

    private function installments(object $tenant, object $setting, Carbon $now): int
    {
        $today = $now->copy()->startOfDay();
        $rows = DB::table('installment_schedules as s')->join('installment_contracts as c', 'c.id', '=', 's.contract_id')
            ->where('s.tenant_id', $tenant->id)->where('c.status', 'active')->where('s.status', 'pending')
            ->whereDate('s.due_date', '<=', $today->copy()->addDays((int) $setting->reminder_installment_days_before)->toDateString())
            ->whereDate('s.due_date', '>=', $today->copy()->subDays(30)->toDateString())
            ->where(fn ($query) => $query->whereNull('s.late_reason')->orWhere('s.late_reason', '!=', 'unable'))
            ->get(['s.*', 'c.contract_number', 'c.customer_id as contract_customer_id']);
        $sent = 0;
        foreach ($rows as $schedule) {
            $due = Carbon::parse($schedule->due_date, $tenant->timezone)->startOfDay();
            $kind = $due->gt($today) ? 'before' : ($due->eq($today) ? 'due' : ($due->lte($today->copy()->subDays(3)) ? 'overdue' : null));
            if ($kind === null || ! $this->shouldTry($tenant->id, 'installment', $schedule->id, $kind)) {
                continue;
            }
            $customer = DB::table('customers')->where('id', $schedule->contract_customer_id)->first();
            if (! $customer || ! $customer->phone) {
                continue;
            }
            $contract = (object) ['contract_number' => $schedule->contract_number];
            $sent += $this->deliver($tenant, $setting, 'installment', $schedule->id, $kind, $customer->id, $customer->name, $customer->phone, $setting->reminder_installment_template,
                WhatsAppReminder::installmentParams($tenant, $customer, $contract, $schedule, $today), function () use ($tenant, $schedule, $kind) {
                    DB::table('installment_communications')->insert([
                        'id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'contract_id' => $schedule->contract_id, 'schedule_id' => $schedule->id, 'user_id' => null,
                        'channel' => 'whatsapp', 'note' => 'Pengingat otomatis ('.['before' => 'menjelang jatuh tempo', 'due' => 'hari jatuh tempo', 'overdue' => 'lewat jatuh tempo'][$kind].') terkirim lewat WhatsApp resmi',
                        'occurred_at' => now($tenant->timezone), 'created_at' => now(), 'updated_at' => now(),
                    ]);
                });
        }

        return $sent;
    }

    private function rentals(object $tenant, object $setting, Carbon $now): int
    {
        $today = $now->copy()->startOfDay();
        $rows = DB::table('rentals')->where('tenant_id', $tenant->id)->where('status', 'active')
            ->where('due_at', '<', $today->copy()->addDays((int) $setting->reminder_rental_days_before + 1)->toDateTimeString())
            ->where('due_at', '>=', $today->copy()->subDays(14)->toDateTimeString())->get();
        $sent = 0;
        foreach ($rows as $rental) {
            $dueDay = Carbon::parse($rental->due_at, $tenant->timezone)->startOfDay();
            $kind = $dueDay->lt($today) ? 'overdue' : ($dueDay->eq($today) ? 'due' : ($dueDay->lte($today->copy()->addDays((int) $setting->reminder_rental_days_before)) ? 'before' : null));
            if ($kind === null || ! $this->shouldTry($tenant->id, 'rental', $rental->id, $kind)) {
                continue;
            }
            $customer = $rental->customer_id ? DB::table('customers')->where('id', $rental->customer_id)->first() : null;
            $phone = $rental->renter_phone ?: ($customer->phone ?? null);
            if (! $phone) {
                continue;
            }
            $sent += $this->deliver($tenant, $setting, 'rental', $rental->id, $kind, $customer->id ?? null, $rental->renter_name, $phone, $setting->reminder_rental_template,
                WhatsAppReminder::rentalParams($tenant, $rental, WhatsAppReminder::rentalItemsSummary($tenant->id, $rental->id), $now), null);
        }

        return $sent;
    }

    /** Pengingat jadwal servis aset ke penanggung jawab (karyawan yang punya nomor HP). */
    private function assets(object $tenant, object $setting, Carbon $now): int
    {
        $today = $now->copy()->startOfDay();
        $rows = DB::table('business_assets')->where('tenant_id', $tenant->id)->where('status', 'active')->whereNotNull('responsible_employee_id')->whereNotNull('next_maintenance_due')
            ->whereDate('next_maintenance_due', '<=', $today->copy()->addDays((int) $setting->reminder_asset_days_before)->toDateString())
            ->whereDate('next_maintenance_due', '>=', $today->copy()->subDays(30)->toDateString())->get();
        $sent = 0;
        foreach ($rows as $asset) {
            $due = Carbon::parse($asset->next_maintenance_due, $tenant->timezone)->startOfDay();
            $kind = $due->gt($today) ? 'before' : ($due->eq($today) ? 'due' : ($due->lte($today->copy()->subDays(3)) ? 'overdue' : null));
            $reference = WhatsAppReminder::assetReference($asset->id, $asset->next_maintenance_due);
            if ($kind === null || ! $this->shouldTry($tenant->id, 'asset', $reference, $kind)) {
                continue;
            }
            $employee = DB::table('employees')->where('tenant_id', $tenant->id)->where('id', $asset->responsible_employee_id)->where('status', 'active')->first();
            if (! $employee || ! $employee->phone) {
                continue;
            }
            $sent += $this->deliver($tenant, $setting, 'asset', $reference, $kind, null, $employee->name, $employee->phone, $setting->reminder_asset_template,
                WhatsAppReminder::assetParams($tenant, $employee, $asset, $today), null);
        }

        foreach (['warranty_until' => 'garansi pemasok', 'vehicle_tax_due' => 'pajak kendaraan', 'vehicle_permit_due' => 'STNK/KIR'] as $column => $label) {
            $documents = DB::table('business_assets')->where('tenant_id', $tenant->id)->where('status', 'active')->whereNotNull('responsible_employee_id')->whereNotNull($column)
                ->whereDate($column, '<=', $today->copy()->addDays(14)->toDateString())->whereDate($column, '>=', $today->copy()->subDays(30)->toDateString())->get();
            foreach ($documents as $asset) {
                $due = Carbon::parse($asset->{$column}, $tenant->timezone)->startOfDay();
                $kind = $due->gt($today) ? 'before' : ($due->eq($today) ? 'due' : ($due->lte($today->copy()->subDays(3)) ? 'overdue' : null));
                $reference = WhatsAppReminder::assetReference($asset->id, $column.'|'.$asset->{$column});
                if ($kind === null || ! $this->shouldTry($tenant->id, 'asset', $reference, $kind)) {
                    continue;
                }
                $employee = DB::table('employees')->where('tenant_id', $tenant->id)->where('id', $asset->responsible_employee_id)->where('status', 'active')->first();
                if (! $employee || ! $employee->phone) {
                    continue;
                }
                $sent += $this->deliver($tenant, $setting, 'asset', $reference, $kind, null, $employee->name, $employee->phone, $setting->reminder_asset_doc_template ?: 'pengingat_dokumen_aset',
                    WhatsAppReminder::assetDocumentParams($tenant, $employee, $asset, $label, $asset->{$column}, $today), null);
            }
        }

        return $sent;
    }

    private function shouldTry(string $tenantId, string $type, string $referenceId, string $kind): bool
    {
        $log = DB::table('reminder_logs')->where('tenant_id', $tenantId)->where('type', $type)->where('reference_id', $referenceId)->where('kind', $kind)->first();

        return $log === null || ($log->status === 'failed' && $log->attempts < self::MAX_ATTEMPTS);
    }

    /** @param  array<int, string>  $params */
    private function deliver(object $tenant, object $setting, string $type, string $referenceId, string $kind, ?string $customerId, string $name, string $phone, string $template, array $params, ?\Closure $afterSent): int
    {
        $log = DB::table('reminder_logs')->where('tenant_id', $tenant->id)->where('type', $type)->where('reference_id', $referenceId)->where('kind', $kind)->first();
        try {
            $externalId = WhatsAppReminder::send($setting, $tenant->id, $customerId, $name, $phone, $template, $params, null);
        } catch (Throwable $exception) {
            $this->saveLog($tenant->id, $type, $referenceId, $kind, $log, 'failed', null, Str::limit($exception->getMessage(), 250, ''));

            return 0;
        }
        $this->saveLog($tenant->id, $type, $referenceId, $kind, $log, 'sent', $externalId, null);
        if ($afterSent) {
            $afterSent();
        }

        return 1;
    }

    private function saveLog(string $tenantId, string $type, string $referenceId, string $kind, ?object $existing, string $status, ?string $externalId, ?string $error): void
    {
        if ($existing) {
            DB::table('reminder_logs')->where('id', $existing->id)->update(['status' => $status, 'attempts' => $existing->attempts + 1, 'external_id' => $externalId, 'error' => $error, 'updated_at' => now()]);

            return;
        }
        DB::table('reminder_logs')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'type' => $type, 'reference_id' => $referenceId, 'kind' => $kind,
            'status' => $status, 'attempts' => 1, 'external_id' => $externalId, 'error' => $error, 'created_at' => now(), 'updated_at' => now()]);
    }
}
