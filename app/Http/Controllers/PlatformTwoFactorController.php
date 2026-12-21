<?php

namespace App\Http\Controllers;

use App\Support\Totp;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\View\View;

class PlatformTwoFactorController extends Controller
{
    public function setup(Request $request): View
    {
        $user = DB::table('users')->where('id', auth()->id())->first();
        if ($user->two_factor_confirmed_at !== null) {
            return view('platform.two-factor-setup', ['confirmed' => true, 'secret' => null, 'uri' => null, 'codes' => $request->session()->pull('platform_recovery_codes')]);
        }
        $secret = $request->session()->get('platform_2fa_pending') ?: Totp::generateSecret();
        $request->session()->put('platform_2fa_pending', $secret);

        return view('platform.two-factor-setup', ['confirmed' => false, 'secret' => $secret, 'uri' => Totp::uri($secret, (string) ($user->email ?: $user->phone ?: $user->name)), 'codes' => null]);
    }

    public function confirm(Request $request): RedirectResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:10']]);
        $secret = (string) $request->session()->get('platform_2fa_pending');
        if ($secret === '' || ! Totp::verify($secret, $data['code'])) {
            $this->event('2fa_setup_failed');

            return back()->withErrors(['code' => 'Kode tidak cocok. Periksa jam ponsel dan coba lagi.']);
        }
        $plain = collect(range(1, 8))->map(fn () => Str::lower(Str::random(10)))->all();
        DB::table('users')->where('id', auth()->id())->update([
            'two_factor_secret' => Crypt::encryptString($secret), 'two_factor_confirmed_at' => now(),
            'two_factor_recovery_codes' => json_encode(array_map(fn ($c) => Hash::make($c), $plain)), 'updated_at' => now(),
        ]);
        $request->session()->forget('platform_2fa_pending');
        $request->session()->put(['platform_2fa_ok' => true, 'platform_recovery_codes' => $plain]);
        $this->event('2fa_enabled');

        return redirect()->route('platform.2fa.setup');
    }

    public function challenge(): View
    {
        return view('platform.two-factor-challenge');
    }

    public function verify(Request $request): RedirectResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:20']]);
        $user = DB::table('users')->where('id', auth()->id())->first();
        abort_unless($user->two_factor_confirmed_at !== null && $user->two_factor_secret, 403);
        $input = trim($data['code']);
        $ok = Totp::verify(Crypt::decryptString($user->two_factor_secret), $input);
        if (! $ok) {
            $codes = json_decode((string) $user->two_factor_recovery_codes, true) ?: [];
            foreach ($codes as $index => $hash) {
                if (Hash::check(Str::lower($input), $hash)) {
                    unset($codes[$index]);
                    DB::table('users')->where('id', $user->id)->update(['two_factor_recovery_codes' => json_encode(array_values($codes)), 'updated_at' => now()]);
                    $ok = true;
                    $this->event('2fa_recovery_used');
                    break;
                }
            }
        }
        if (! $ok) {
            $this->event('2fa_failed');

            return back()->withErrors(['code' => 'Kode salah.']);
        }
        $request->session()->put('platform_2fa_ok', true);

        return redirect()->intended(route('platform.dashboard'));
    }

    private function event(string $event): void
    {
        DB::table('security_events')->insert(['id' => (string) Str::uuid(), 'user_id' => auth()->id(), 'identity' => Str::limit((string) (auth()->user()->email ?: auth()->user()->phone), 120, ''), 'event' => $event,
            'ip_address' => request()->ip(), 'user_agent' => Str::limit((string) request()->userAgent(), 200, ''), 'occurred_at' => now()]);
    }
}
