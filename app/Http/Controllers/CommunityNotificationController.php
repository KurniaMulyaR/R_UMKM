<?php

namespace App\Http\Controllers;

use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class CommunityNotificationController extends Controller
{
    /** Membuka daftar sekaligus menandai semuanya terbaca. */
    public function index(): View
    {
        $items = DB::table('community_notifications')->where('user_id', auth()->id())->orderByDesc('created_at')->limit(50)->get();
        DB::table('community_notifications')->where('user_id', auth()->id())->whereNull('read_at')->update(['read_at' => now()]);

        return view('community.notifications', ['items' => $items]);
    }
}
