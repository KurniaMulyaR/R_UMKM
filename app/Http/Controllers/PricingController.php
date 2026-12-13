<?php

namespace App\Http\Controllers;

use App\Support\DiscountApproval;
use App\Support\LoyaltyEngine;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class PricingController extends Controller
{
    public function index(Request $request): View
    {
        $tenant = $request->attributes->get('tenant');
        $today = now($tenant->timezone)->toDateString();
        $tab = $request->query('tab', 'promos');
        abort_unless(in_array($tab, ['promos', 'vouchers', 'loyalty', 'pin'], true), 404);

        $promoController = app(PromoController::class);
        $promos = DB::table('promotions')->where('tenant_id', $tenant->id)->orderByDesc('is_active')->orderByDesc('created_at')->get()->map(function ($promo) use ($today, $promoController) {
            $promo->state = ! $promo->is_active ? 'Nonaktif' : ($promo->ends_on && $promo->ends_on < $today ? 'Berakhir' : ($promo->starts_on && $promo->starts_on > $today ? 'Terjadwal' : 'Berlaku'));
            $promo->summary = $promoController->summary($promo);

            return $promo;
        });

        $promo = null;
        if ($promoId = $request->query('promo')) {
            $promo = DB::table('promotions')->where('tenant_id', $tenant->id)->where('id', $promoId)->first();
            abort_unless($promo, 404);
            $promo->tiers_text = collect(json_decode((string) $promo->tiers, true) ?: [])->map(fn ($tier) => rtrim(rtrim((string) $tier['min_quantity'], '0'), '.').'='.rtrim(rtrim((string) $tier['price'], '0'), '.'))->implode("\n");
            $promo->bundle_rows = array_pad(json_decode((string) $promo->bundle_items, true) ?: [], 4, ['product_id' => '', 'quantity' => 1]);
        }

        $vouchers = DB::table('loyalty_vouchers')->where('tenant_id', $tenant->id)->orderByDesc('is_active')->orderByDesc('created_at')->get()->map(function ($voucher) use ($today) {
            $voucher->state = ! $voucher->is_active ? 'Nonaktif' : ($voucher->ends_on && $voucher->ends_on < $today ? 'Berakhir' : ($voucher->starts_on && $voucher->starts_on > $today ? 'Terjadwal' : ($voucher->usage_limit !== null && $voucher->used_count >= $voucher->usage_limit ? 'Habis' : 'Berlaku')));

            return $voucher;
        });

        $loyaltySettings = LoyaltyEngine::settings($tenant);
        $topCustomers = DB::table('customers')->where('tenant_id', $tenant->id)->where('loyalty_spend', '>', 0)->orderByDesc('loyalty_spend')->limit(10)->get(['id', 'name', 'loyalty_points', 'loyalty_spend']);
        $outstandingPoints = (int) DB::table('customers')->where('tenant_id', $tenant->id)->sum('loyalty_points');

        return view('pricing.index', [
            'tab' => $tab,
            'promos' => $promos,
            'promo' => $promo,
            'vouchers' => $vouchers,
            'settings' => DiscountApproval::settings($tenant),
            'hasPin' => DB::table('users')->where('id', auth()->id())->whereNotNull('discount_pin_hash')->exists(),
            'loyaltySettings' => $loyaltySettings,
            'topCustomers' => $topCustomers,
            'outstandingPoints' => $outstandingPoints,
        ] + $promoController->formOptions($tenant->id));
    }
}
