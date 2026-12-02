<?php

namespace App\Http\Controllers;

use App\Support\LoyaltyEngine;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class LoyaltyController extends Controller
{
    public function index(Request $request): View
    {
        $tenant = $request->attributes->get('tenant');
        $today = now($tenant->timezone)->toDateString();
        $vouchers = DB::table('loyalty_vouchers')->where('tenant_id', $tenant->id)->orderByDesc('is_active')->orderByDesc('created_at')->get()->map(function ($voucher) use ($today) {
            $voucher->state = ! $voucher->is_active ? 'Nonaktif' : ($voucher->ends_on && $voucher->ends_on < $today ? 'Berakhir' : ($voucher->starts_on && $voucher->starts_on > $today ? 'Terjadwal'
                : ($voucher->usage_limit !== null && $voucher->used_count >= $voucher->usage_limit ? 'Habis' : 'Berlaku')));

            return $voucher;
        });
        $topCustomers = DB::table('customers')->where('tenant_id', $tenant->id)->where('loyalty_spend', '>', 0)->orderByDesc('loyalty_spend')->limit(10)->get(['id', 'name', 'loyalty_points', 'loyalty_spend']);
        $settings = LoyaltyEngine::settings($tenant);
        $outstandingPoints = (int) DB::table('customers')->where('tenant_id', $tenant->id)->sum('loyalty_points');

        return view('loyalty.index', compact('settings', 'vouchers', 'topCustomers', 'outstandingPoints'));
    }

    public function updateSettings(Request $request): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $data = $request->validate([
            'enabled' => ['nullable', 'boolean'], 'earn_per' => ['required', 'numeric', 'min:1', 'max:100000000'], 'redeem_value' => ['required', 'numeric', 'min:1', 'max:1000000'],
            'min_redeem' => ['required', 'integer', 'min:1', 'max:1000000'], 'max_redeem_percent' => ['required', 'numeric', 'min:1', 'max:100'], 'expiry_months' => ['required', 'integer', 'min:0', 'max:120'],
            'tiers' => ['required', 'array', 'min:1', 'max:6'], 'tiers.*.name' => ['nullable', 'string', 'max:40'], 'tiers.*.min_spend' => ['nullable', 'numeric', 'min:0'], 'tiers.*.multiplier' => ['nullable', 'numeric', 'min:0', 'max:10'],
        ]);
        $tiers = collect($data['tiers'])->filter(fn ($tier) => trim((string) ($tier['name'] ?? '')) !== '')
            ->map(fn ($tier) => ['name' => trim($tier['name']), 'min_spend' => (float) ($tier['min_spend'] ?? 0), 'multiplier' => (float) ($tier['multiplier'] ?? 1)])->sortBy('min_spend')->values()->all();
        if ($tiers === [] || $tiers[0]['min_spend'] > 0) {
            throw ValidationException::withMessages(['tiers' => 'Tier paling bawah harus mulai dari belanja Rp 0.']);
        }
        $settings = json_decode((string) $tenant->settings, true) ?: [];
        $settings['loyalty'] = ['enabled' => $request->boolean('enabled'), 'earn_per' => (float) $data['earn_per'], 'redeem_value' => (float) $data['redeem_value'], 'min_redeem' => (int) $data['min_redeem'],
            'max_redeem_percent' => (float) $data['max_redeem_percent'], 'expiry_months' => (int) $data['expiry_months'], 'tiers' => $tiers];
        DB::table('tenants')->where('id', $tenant->id)->update(['settings' => json_encode($settings), 'updated_at' => now()]);
        $this->audit($request, 'loyalty.settings_updated', null, ['enabled' => $request->boolean('enabled')]);

        return back()->with('success', 'Pengaturan loyalitas disimpan.');
    }

    public function storeVoucher(Request $request): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $values = $this->voucherValues($request);
        if (DB::table('loyalty_vouchers')->where('tenant_id', $tenant->id)->where('code', $values['code'])->exists()) {
            throw ValidationException::withMessages(['code' => 'Kode voucher sudah dipakai.']);
        }
        $id = (string) Str::uuid();
        DB::table('loyalty_vouchers')->insert($values + ['id' => $id, 'tenant_id' => $tenant->id, 'used_count' => 0, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->audit($request, 'loyalty.voucher_created', $id, ['code' => $values['code']]);

        return back()->with('success', 'Voucher '.$values['code'].' dibuat.');
    }

    public function toggleVoucher(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $voucher = DB::table('loyalty_vouchers')->where('tenant_id', $tenant->id)->where('id', $id)->first();
        abort_unless($voucher, 404);
        DB::table('loyalty_vouchers')->where('id', $id)->update(['is_active' => ! $voucher->is_active, 'updated_at' => now()]);
        $this->audit($request, 'loyalty.voucher_toggled', $id, ['is_active' => ! $voucher->is_active]);

        return back()->with('success', 'Status voucher diperbarui.');
    }

    /**
     * Pratinjau kasir: voucher, tukar poin, dan perkiraan poin yang didapat.
     */
    public function preview(Request $request): JsonResponse
    {
        $tenant = $request->attributes->get('tenant');
        $data = $request->validate([
            'customer_id' => ['nullable', 'uuid'], 'base' => ['required', 'numeric', 'min:0', 'max:99999999999'],
            'redeem_points' => ['nullable', 'integer', 'min:0', 'max:100000000'], 'voucher_code' => ['nullable', 'string', 'max:40'],
        ]);
        $settings = LoyaltyEngine::settings($tenant);
        $quote = LoyaltyEngine::quote($tenant, $data['customer_id'] ?? null, (float) $data['base'], (int) ($data['redeem_points'] ?? 0), $data['voucher_code'] ?? null);

        return response()->json([
            'enabled' => $settings['enabled'], 'redeem_value' => $settings['redeem_value'], 'min_redeem' => $settings['min_redeem'], 'balance' => $quote['balance'], 'tier' => $quote['tier'],
            'voucher_amount' => $quote['voucher_amount'], 'points' => $quote['points'], 'points_amount' => $quote['points_amount'], 'earn_points' => $quote['earn_points'], 'errors' => (object) $quote['errors'],
        ]);
    }

    public function customer(Request $request, string $id): View
    {
        $tenant = $request->attributes->get('tenant');
        $customer = DB::table('customers')->where('tenant_id', $tenant->id)->where('id', $id)->first();
        abort_unless($customer, 404);
        $settings = LoyaltyEngine::settings($tenant);
        $tier = LoyaltyEngine::tierFor($settings, (float) $customer->loyalty_spend);
        $nextTier = collect($settings['tiers'])->first(fn ($item) => $item['min_spend'] > (float) $customer->loyalty_spend);
        $sales = DB::table('sales')->where('tenant_id', $tenant->id)->where('customer_id', $id)->orderByDesc('sold_at')->limit(30)
            ->get(['id', 'sale_number', 'sold_at', 'status', 'grand_total', 'returned_total', 'loyalty_points_earned', 'loyalty_points_redeemed']);
        $stats = DB::table('sales')->where('tenant_id', $tenant->id)->where('customer_id', $id)->where('status', 'completed')
            ->selectRaw('count(*) as visits, coalesce(sum(grand_total - returned_total), 0) as revenue, max(sold_at) as last_visit')->first();
        $topItems = DB::table('sale_items')->join('sales', 'sales.id', '=', 'sale_items.sale_id')->where('sales.tenant_id', $tenant->id)->where('sales.customer_id', $id)->where('sales.status', 'completed')
            ->groupBy('sale_items.name_snapshot')->orderByRaw('sum(sale_items.quantity) desc')->limit(8)->get(['sale_items.name_snapshot as name', DB::raw('sum(sale_items.quantity) as quantity')]);
        $ledger = DB::table('loyalty_ledger')->where('tenant_id', $tenant->id)->where('customer_id', $id)->orderByDesc('created_at')->limit(40)->get();
        $available = LoyaltyEngine::availablePoints($tenant->id, $id, now($tenant->timezone));
        $expiringSoon = (int) DB::table('loyalty_ledger')->where('tenant_id', $tenant->id)->where('customer_id', $id)->where('remaining', '>', 0)
            ->whereBetween('expires_at', [now($tenant->timezone), now($tenant->timezone)->addDays(30)])->sum('remaining');

        return view('loyalty.customer', compact('customer', 'settings', 'tier', 'nextTier', 'sales', 'stats', 'topItems', 'ledger', 'available', 'expiringSoon'));
    }

    public function adjust(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        abort_unless(DB::table('customers')->where('tenant_id', $tenant->id)->where('id', $id)->exists(), 404);
        $data = $request->validate(['points' => ['required', 'integer', 'not_in:0', 'between:-1000000,1000000'], 'reason' => ['required', 'string', 'min:3', 'max:200']]);
        DB::transaction(fn () => LoyaltyEngine::adjust($tenant, $id, (int) $data['points'], $data['reason'], now($tenant->timezone)));
        $this->audit($request, 'loyalty.points_adjusted', $id, ['points' => (int) $data['points'], 'reason' => $data['reason']]);

        return back()->with('success', 'Poin pelanggan disesuaikan.');
    }

    /**
     * @return array<string, mixed>
     */
    private function voucherValues(Request $request): array
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:40', 'regex:/^[A-Za-z0-9_-]+$/'], 'name' => ['required', 'string', 'max:160'], 'discount_kind' => ['required', 'in:fixed,percent'],
            'discount_value' => ['required', 'numeric', 'gt:0', 'max:99999999999'], 'min_purchase' => ['nullable', 'numeric', 'min:0'], 'max_discount' => ['nullable', 'numeric', 'gt:0'],
            'usage_limit' => ['nullable', 'integer', 'min:1', 'max:10000000'], 'once_per_customer' => ['nullable', 'boolean'], 'starts_on' => ['nullable', 'date'], 'ends_on' => ['nullable', 'date', 'after_or_equal:starts_on'],
        ]);
        if ($data['discount_kind'] === 'percent' && (float) $data['discount_value'] > 100) {
            throw ValidationException::withMessages(['discount_value' => 'Persen maksimal 100.']);
        }

        return ['code' => strtoupper(trim($data['code'])), 'name' => $data['name'], 'discount_kind' => $data['discount_kind'], 'discount_value' => (float) $data['discount_value'],
            'min_purchase' => (float) ($data['min_purchase'] ?? 0), 'max_discount' => $data['discount_kind'] === 'percent' ? ($data['max_discount'] ?? null) : null,
            'usage_limit' => $data['usage_limit'] ?? null, 'once_per_customer' => $request->boolean('once_per_customer'), 'starts_on' => $data['starts_on'] ?? null, 'ends_on' => $data['ends_on'] ?? null];
    }

    /**
     * @param  array<string, mixed>  $after
     */
    private function audit(Request $request, string $action, ?string $subjectId, array $after): void
    {
        $tenant = $request->attributes->get('tenant');
        DB::table('audit_logs')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'outlet_id' => $request->attributes->get('outlet')->id ?? null, 'actor_user_id' => auth()->id(),
            'action' => $action, 'subject_type' => 'loyalty', 'subject_id' => $subjectId, 'after' => json_encode($after), 'occurred_at' => now($tenant->timezone)]);
    }
}
