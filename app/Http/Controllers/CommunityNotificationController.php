<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class CommunityNotificationController extends Controller
{
    /** Membuka daftar sekaligus menandai semuanya terbaca. */
    public function index(): View
    {
        $items = DB::table('community_notifications')->where('user_id', auth()->id())->orderByDesc('created_at')->limit(50)->get();
        DB::table('community_notifications')->where('user_id', auth()->id())->whereNull('read_at')->update(['read_at' => now()]);

        return view('community.notifications', ['items' => $items, 'emailOptin' => (bool) DB::table('users')->where('id', auth()->id())->value('community_email_optin'), 'hasEmail' => (bool) DB::table('users')->where('id', auth()->id())->value('email')]);
    }

    public function email(Request $request): RedirectResponse
    {
        $enabled = $request->boolean('enabled');
        if ($enabled && ! DB::table('users')->where('id', auth()->id())->value('email')) {
            throw ValidationException::withMessages(['enabled' => 'Akunmu belum punya alamat email. Isi email di pengaturan akun dulu.']);
        }
        DB::table('users')->where('id', auth()->id())->update(['community_email_optin' => $enabled]);

        return back()->with('success', $enabled ? 'Notifikasi komunitas juga dikirim ke email.' : 'Email notifikasi dimatikan.');
    }
}
