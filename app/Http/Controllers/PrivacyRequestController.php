<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

/** Formulir publik permintaan hak subjek data (akses, koreksi, hapus, tarik persetujuan, keberatan). */
class PrivacyRequestController extends Controller
{
    public const KINDS = ['access' => 'Akses data saya', 'correction' => 'Perbaiki data saya', 'deletion' => 'Hapus data saya', 'withdraw_consent' => 'Tarik persetujuan', 'objection' => 'Keberatan atas pemrosesan'];

    public function create(): View
    {
        return view('privacy.request', ['kinds' => self::KINDS]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate(['requester_name' => ['required', 'string', 'max:120'], 'requester_contact' => ['required', 'string', 'max:160'], 'store_hint' => ['nullable', 'string', 'max:160'],
            'kind' => ['required', 'in:'.implode(',', array_keys(self::KINDS))], 'details' => ['required', 'string', 'min:10', 'max:2000']]);
        DB::table('data_subject_requests')->insert(['id' => (string) Str::uuid(), 'requester_name' => $data['requester_name'], 'requester_contact' => $data['requester_contact'], 'store_hint' => $data['store_hint'] ?? null,
            'kind' => $data['kind'], 'details' => $data['details'], 'status' => 'received', 'due_at' => now()->addDays((int) config('rkasir.pdp_request_days')), 'created_at' => now(), 'updated_at' => now()]);

        return back()->with('success', 'Permintaan diterima. Tim R Tech akan menghubungi Anda lewat kontak yang diisi.');
    }
}
