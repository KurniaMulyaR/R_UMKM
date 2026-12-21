<?php

namespace App\Http\Controllers;

use App\Support\PayrollRates;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Pengelola platform memperbarui tarif pajak dan BPJS (TER, PTKP, Pasal 17, iuran) tanpa mengubah kode.
 * Nilai penimpa berlaku untuk semua toko; menghapusnya mengembalikan nilai bawaan.
 */
class PlatformPayrollParameterController extends Controller
{
    public function index(): View
    {
        $defaults = PayrollRates::defaults();
        $effective = PayrollRates::all();
        $overrides = DB::table('payroll_parameters')->pluck('updated_at', 'key');
        $rows = [];
        foreach (PayrollRates::KEYS as $key) {
            $rows[$key] = ['json' => json_encode($effective[$key], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), 'overridden' => isset($overrides[$key]), 'updated_at' => $overrides[$key] ?? null, 'default_matches' => $effective[$key] === $defaults[$key]];
        }

        return view('platform.payroll-parameters', compact('rows'));
    }

    public function update(Request $request, string $key): RedirectResponse
    {
        abort_unless(in_array($key, PayrollRates::KEYS, true), 404);
        $data = $request->validate(['value' => ['required', 'string', 'max:200000'], 'reason' => ['required', 'string', 'min:5', 'max:255']]);
        $decoded = json_decode($data['value'], true);
        $error = json_last_error() !== JSON_ERROR_NONE ? 'JSON tidak valid: '.json_last_error_msg() : PayrollRates::validate($key, $decoded);
        if ($error !== null) {
            throw ValidationException::withMessages(['value' => $error]);
        }
        $now = now();
        if (DB::table('payroll_parameters')->where('key', $key)->exists()) {
            DB::table('payroll_parameters')->where('key', $key)->update(['value' => json_encode($decoded), 'updated_by_user_id' => auth()->id(), 'updated_at' => $now]);
        } else {
            DB::table('payroll_parameters')->insert(['id' => (string) Str::uuid(), 'key' => $key, 'value' => json_encode($decoded), 'updated_by_user_id' => auth()->id(), 'created_at' => $now, 'updated_at' => $now]);
        }
        $this->audit($request, 'platform.payroll_parameter_changed', $key, $data['reason']);

        return back()->with('success', 'Parameter '.$key.' disimpan. Payroll draft perlu dihitung ulang oleh toko.');
    }

    public function reset(Request $request, string $key): RedirectResponse
    {
        abort_unless(in_array($key, PayrollRates::KEYS, true), 404);
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:255']]);
        DB::table('payroll_parameters')->where('key', $key)->delete();
        $this->audit($request, 'platform.payroll_parameter_reset', $key, $data['reason']);

        return back()->with('success', 'Parameter '.$key.' dikembalikan ke nilai bawaan.');
    }

    private function audit(Request $request, string $action, string $key, string $reason): void
    {
        DB::table('audit_logs')->insert(['id' => (string) Str::uuid(), 'tenant_id' => null, 'actor_user_id' => auth()->id(), 'action' => $action, 'subject_type' => 'payroll_parameter', 'subject_id' => null,
            'before' => json_encode([]), 'after' => json_encode(['key' => $key, 'reason' => $reason]), 'ip_address' => $request->ip(), 'occurred_at' => now()]);
    }
}
