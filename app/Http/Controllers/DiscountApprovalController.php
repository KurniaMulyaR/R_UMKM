<?php

namespace App\Http\Controllers;

use App\Support\DiscountApproval;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class DiscountApprovalController extends Controller
{
    public function edit(Request $request): View
    {
        $tenant = $request->attributes->get('tenant');
        $hasPin = DB::table('users')->where('id', auth()->id())->whereNotNull('discount_pin_hash')->exists();

        return view('approval.pin', ['settings' => DiscountApproval::settings($tenant), 'hasPin' => $hasPin]);
    }

    public function updatePin(Request $request): RedirectResponse
    {
        $data = $request->validate(['pin' => ['required', 'string', 'digits_between:4,8', 'confirmed'], 'password' => ['required', 'string']]);
        $user = $request->user();
        if (! Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages(['password' => 'Kata sandi salah.']);
        }
        DB::table('users')->where('id', $user->id)->update(['discount_pin_hash' => Hash::make($data['pin']), 'updated_at' => now()]);
        $this->audit($request, 'discount_pin.changed', ['user_id' => $user->id]);

        return back()->with('success', 'PIN persetujuan diperbarui.');
    }

    public function updateSettings(Request $request): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $data = $request->validate(['enabled' => ['nullable', 'boolean'], 'limit_percent' => ['required', 'numeric', 'min:0', 'max:100']]);
        $settings = json_decode((string) $tenant->settings, true) ?: [];
        $settings['discount_pin'] = ['enabled' => $request->boolean('enabled'), 'limit_percent' => (float) $data['limit_percent']];
        DB::table('tenants')->where('id', $tenant->id)->update(['settings' => json_encode($settings), 'updated_at' => now()]);
        $this->audit($request, 'discount_pin.settings_updated', $settings['discount_pin']);

        return back()->with('success', 'Pengaturan persetujuan diskon disimpan.');
    }

    /**
     * @param  array<string, mixed>  $after
     */
    private function audit(Request $request, string $action, array $after): void
    {
        $tenant = $request->attributes->get('tenant');
        DB::table('audit_logs')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'outlet_id' => $request->attributes->get('outlet')->id ?? null, 'actor_user_id' => auth()->id(),
            'action' => $action, 'subject_type' => 'discount_pin', 'subject_id' => null, 'after' => json_encode($after), 'ip_address' => $request->ip(), 'occurred_at' => now($tenant->timezone)]);
    }
}
