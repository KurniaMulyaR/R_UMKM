<?php

namespace App\Http\Controllers;

use App\Mail\DataBreachNoticeMail;
use App\Support\InboxNotifier;
use App\Support\PlatformAudit;
use App\Support\TenantDataExport;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Panel master: permintaan hak data, insiden kebocoran (batas 3x24 jam), ekspor dan penghapusan data toko. */
class PlatformPrivacyController extends Controller
{
    public const STATUSES = ['received' => 'Diterima', 'in_progress' => 'Diproses', 'done' => 'Selesai', 'rejected' => 'Ditolak'];

    public const GRACE_DAYS = 14;

    public function index(): View
    {
        return view('platform.privacy', ['requests' => DB::table('data_subject_requests')->orderByRaw("case status when 'received' then 0 when 'in_progress' then 1 else 2 end")->orderBy('due_at')->limit(200)->get(),
            'breaches' => DB::table('data_breach_incidents')->leftJoin('tenants', 'tenants.id', '=', 'data_breach_incidents.tenant_id')->orderByDesc('data_breach_incidents.detected_at')->limit(100)->get(['data_breach_incidents.*', 'tenants.name as tenant_name']),
            'statuses' => self::STATUSES, 'kinds' => PrivacyRequestController::KINDS]);
    }

    public function updateRequest(Request $request, string $id): RedirectResponse
    {
        $data = $request->validate(['status' => ['required', 'in:'.implode(',', array_keys(self::STATUSES))], 'handler_note' => ['nullable', 'string', 'max:1000']]);
        abort_unless(DB::table('data_subject_requests')->where('id', $id)->exists(), 404);
        $closed = in_array($data['status'], ['done', 'rejected'], true);
        DB::table('data_subject_requests')->where('id', $id)->update(['status' => $data['status'], 'handler_note' => $data['handler_note'] ?? null, 'closed_at' => $closed ? now() : null, 'updated_at' => now()]);
        PlatformAudit::record('platform.dsr_updated', null, ['request' => $id, 'status' => $data['status']]);

        return back()->with('success', 'Permintaan diperbarui.');
    }

    public function storeBreach(Request $request): RedirectResponse
    {
        $data = $request->validate(['title' => ['required', 'string', 'max:160'], 'description' => ['required', 'string', 'min:20', 'max:3000'], 'detected_at' => ['required', 'date', 'before_or_equal:now'], 'tenant_id' => ['nullable', 'uuid']]);
        if (! empty($data['tenant_id'])) {
            abort_unless(DB::table('tenants')->where('id', $data['tenant_id'])->exists(), 404);
        }
        $detected = \Illuminate\Support\Carbon::parse($data['detected_at'], 'Asia/Jakarta')->utc();
        $id = (string) Str::uuid();
        DB::table('data_breach_incidents')->insert(['id' => $id, 'title' => $data['title'], 'description' => $data['description'], 'detected_at' => $detected, 'notify_deadline_at' => $detected->copy()->addHours(72),
            'tenant_id' => $data['tenant_id'] ?? null, 'status' => 'open', 'created_by_user_id' => auth()->id(), 'created_at' => now(), 'updated_at' => now()]);
        PlatformAudit::record('platform.breach_recorded', $data['tenant_id'] ?? null, ['incident' => $id]);

        return back()->with('success', 'Insiden dicatat. Batas pemberitahuan: 72 jam sejak terdeteksi.');
    }

    /** Kirim pemberitahuan ke pemilik toko terdampak (satu toko, atau semua toko aktif bila tidak dibatasi), sekali per insiden. */
    public function notifyBreach(string $id): RedirectResponse
    {
        $incident = DB::table('data_breach_incidents')->where('id', $id)->where('status', 'open')->first();
        abort_unless($incident, 404);
        if (DB::table('data_breach_incidents')->where('id', $id)->where('status', 'open')->update(['status' => 'notified', 'notified_at' => now(), 'updated_at' => now()]) === 0) {
            abort(404);
        }
        $tenants = DB::table('tenants')->whereNull('deleted_at')->when($incident->tenant_id, fn ($q) => $q->where('id', $incident->tenant_id))->get(['id', 'created_by_user_id']);
        $count = 0;
        foreach ($tenants as $tenant) {
            $owner = $tenant->created_by_user_id ? DB::table('users')->where('id', $tenant->created_by_user_id)->first(['email']) : null;
            if ($owner && $owner->email) {
                try {
                    Mail::to($owner->email)->send(new DataBreachNoticeMail($incident->title, $incident->description));
                } catch (\Throwable $exception) {
                    Log::warning('Pemberitahuan insiden gagal: '.$exception->getMessage());
                }
            }
            $setting = DB::table('whatsapp_settings')->where('tenant_id', $tenant->id)->first();
            if ($setting) {
                InboxNotifier::communityActivity($setting, 'Pemberitahuan insiden data: '.$incident->title.'. Detail dikirim ke email pemilik.');
            }
            $count++;
        }
        DB::table('data_breach_incidents')->where('id', $id)->update(['notified_count' => $count]);
        PlatformAudit::record('platform.breach_notified', $incident->tenant_id, ['incident' => $id, 'recipients' => $count]);

        return back()->with('success', "Pemberitahuan dikirim ke {$count} toko.");
    }

    public function closeBreach(string $id): RedirectResponse
    {
        abort_unless(DB::table('data_breach_incidents')->where('id', $id)->where('status', 'notified')->update(['status' => 'closed', 'updated_at' => now()]) > 0, 404);
        PlatformAudit::record('platform.breach_closed', null, ['incident' => $id]);

        return back()->with('success', 'Insiden ditutup.');
    }

    public function exportTenant(string $tenantId): StreamedResponse
    {
        $tenant = DB::table('tenants')->where('id', $tenantId)->whereNull('deleted_at')->first(['id', 'slug']);
        abort_unless($tenant, 404);
        PlatformAudit::record('platform.tenant_exported', $tenantId, []);

        return response()->streamDownload(fn () => TenantDataExport::stream($tenantId), 'data-toko-'.$tenant->slug.'-'.now()->format('Ymd').'.json', ['Content-Type' => 'application/json']);
    }

    public function scheduleDeletion(Request $request, string $tenantId): RedirectResponse
    {
        $tenant = DB::table('tenants')->where('id', $tenantId)->whereNull('deleted_at')->first();
        abort_unless($tenant, 404);
        $data = $request->validate(['confirm_name' => ['required', 'string'], 'reason' => ['required', 'string', 'min:10', 'max:300']]);
        if (trim($data['confirm_name']) !== $tenant->name) {
            return back()->withErrors(['confirm_name' => 'Ketik nama toko persis sama untuk konfirmasi.']);
        }
        DB::table('tenants')->where('id', $tenantId)->update(['status' => 'suspended', 'suspended_reason' => 'Dijadwalkan dihapus', 'deletion_scheduled_at' => now()->addDays(self::GRACE_DAYS), 'deletion_reason' => $data['reason'], 'updated_at' => now()]);
        PlatformAudit::record('platform.tenant_deletion_scheduled', $tenantId, ['reason' => $data['reason'], 'days' => self::GRACE_DAYS]);

        return back()->with('success', 'Toko ditangguhkan dan akan dihapus permanen dalam '.self::GRACE_DAYS.' hari. Unduh ekspor datanya dulu bila perlu.');
    }

    public function cancelDeletion(string $tenantId): RedirectResponse
    {
        abort_unless(DB::table('tenants')->where('id', $tenantId)->whereNotNull('deletion_scheduled_at')->update(['status' => 'active', 'suspended_reason' => null, 'deletion_scheduled_at' => null, 'deletion_reason' => null, 'updated_at' => now()]) > 0, 404);
        PlatformAudit::record('platform.tenant_deletion_cancelled', $tenantId, []);

        return back()->with('success', 'Penghapusan dibatalkan dan toko diaktifkan kembali.');
    }
}
