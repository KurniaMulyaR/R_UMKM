<?php

namespace App\Http\Controllers;

use App\Support\AdPlanner;
use App\Support\CsvTable;
use App\Support\DineIn;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AdCampaignController extends Controller
{
    private const SPEND_ALIASES = [
        'day' => 'date', 'reporting_starts' => 'date', 'tanggal' => 'date', 'amount_spent_(idr)' => 'amount', 'amount_spent' => 'amount', 'biaya' => 'amount', 'spend' => 'amount',
        'tayangan' => 'impressions', 'link_clicks' => 'clicks', 'klik' => 'clicks', 'hasil' => 'results',
    ];

    public function index(Request $request): View
    {
        $tenant = $request->attributes->get('tenant');
        $campaigns = DB::table('ad_campaigns')->where('tenant_id', $tenant->id)->orderByDesc('created_at')->get()->map(function ($campaign) {
            $campaign->spend = (float) DB::table('ad_spend_entries')->where('campaign_id', $campaign->id)->sum('amount');

            return $campaign;
        });

        return view('ads.index', ['campaigns' => $campaigns]);
    }

    public function create(Request $request): View
    {
        $tenant = $request->attributes->get('tenant');
        $products = DB::table('product_variants')->join('products', 'products.id', '=', 'product_variants.product_id')->where('product_variants.tenant_id', $tenant->id)
            ->where('product_variants.is_active', true)->where('products.is_active', true)->whereNull('products.deleted_at')->orderBy('products.name')
            ->get(['product_variants.id', 'products.name', 'product_variants.name as variant_name']);
        $today = Carbon::now($tenant->timezone);

        return view('ads.create', [
            'products' => $products, 'presets' => AdPlanner::presets(), 'defaultPreset' => AdPlanner::presetKeyFor($tenant->business_type),
            'today' => $today->toDateString(), 'defaultEnd' => $today->copy()->addDays(6)->toDateString(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'], 'objective' => ['required', 'in:'.implode(',', array_keys(AdPlanner::OBJECTIVES))],
            'product_variant_id' => ['nullable', 'uuid'], 'voucher_code' => ['nullable', 'string', 'max:40'],
            'daily_budget' => ['required', 'numeric', 'min:10000', 'max:100000000'], 'starts_on' => ['required', 'date'], 'ends_on' => ['required', 'date', 'after_or_equal:starts_on'],
            'target_area' => ['nullable', 'string', 'max:160'], 'age_min' => ['required', 'integer', 'min:13', 'max:65'], 'age_max' => ['required', 'integer', 'min:13', 'max:65', 'gte:age_min'],
            'interests' => ['nullable', 'string', 'max:255'],
        ]);
        $variant = null;
        if (! empty($data['product_variant_id'])) {
            $variant = DB::table('product_variants')->join('products', 'products.id', '=', 'product_variants.product_id')->where('product_variants.tenant_id', $tenant->id)
                ->where('product_variants.id', $data['product_variant_id'])->first(['product_variants.id', 'products.name', 'products.base_unit_id']);
            abort_unless($variant, 404);
        }
        $voucher = null;
        if (! empty($data['voucher_code'])) {
            $voucher = strtoupper(trim($data['voucher_code']));
            if (! DB::table('loyalty_vouchers')->where('tenant_id', $tenant->id)->where('code', $voucher)->exists()) {
                throw ValidationException::withMessages(['voucher_code' => 'Kode voucher belum ada. Buat dulu di menu Loyalitas atau kosongkan.']);
            }
        }
        $price = $variant ? DineIn::retailPrice($tenant->id, $outlet->id, $variant->id, $variant->base_unit_id, now($tenant->timezone)) : null;
        $creative = AdPlanner::creative($tenant->name, $variant->name ?? null, $price, $data['objective'], $voucher);

        $id = (string) Str::uuid();
        DB::table('ad_campaigns')->insert([
            'id' => $id, 'tenant_id' => $tenant->id, 'outlet_id' => $outlet->id, 'product_variant_id' => $variant->id ?? null, 'created_by_user_id' => auth()->id(),
            'name' => $data['name'], 'objective' => $data['objective'], 'status' => 'draft', 'tracking_code' => $this->uniqueCode($tenant->id), 'voucher_code' => $voucher,
            'daily_budget' => $data['daily_budget'], 'starts_on' => $data['starts_on'], 'ends_on' => $data['ends_on'], 'target_area' => $data['target_area'] ?? null,
            'age_min' => $data['age_min'], 'age_max' => $data['age_max'], 'interests' => $data['interests'] ?? null,
            'headline' => $creative['headline'], 'creative_text' => $creative['text'], 'created_at' => now(), 'updated_at' => now(),
        ]);

        return redirect()->route('ads.show', $id)->with('success', 'Rencana iklan dibuat. Periksa materinya lalu buka Ads Manager.');
    }

    public function show(Request $request, string $id): View
    {
        $tenant = $request->attributes->get('tenant');
        $campaign = $this->campaign($request, $id);
        $entries = DB::table('ad_spend_entries')->where('campaign_id', $campaign->id)->orderByDesc('spend_date')->get();
        $spend = (float) $entries->sum('amount');
        $from = Carbon::parse($campaign->starts_on, $tenant->timezone)->startOfDay();
        $to = Carbon::parse($campaign->ends_on, $tenant->timezone)->endOfDay();

        $attributed = 0.0;
        if ($campaign->voucher_code) {
            $attributed = (float) DB::table('sales')->where('tenant_id', $tenant->id)->where('voucher_code', $campaign->voucher_code)->whereIn('status', ['completed', 'partially_returned'])
                ->whereBetween('sold_at', [$from, $to])->sum(DB::raw('grand_total - returned_total'));
        }
        $chats = (int) DB::table('inbox_messages')->join('inbox_conversations', 'inbox_conversations.id', '=', 'inbox_messages.conversation_id')->where('inbox_messages.tenant_id', $tenant->id)
            ->where('inbox_messages.direction', 'in')->where('inbox_messages.body', 'like', '%'.$campaign->tracking_code.'%')->whereBetween('inbox_messages.created_at', [$from, $to])
            ->distinct()->count('inbox_messages.conversation_id');
        $periodSales = (float) DB::table('sales')->where('tenant_id', $tenant->id)->whereIn('status', ['completed', 'partially_returned'])->whereBetween('sold_at', [$from, $to])->sum(DB::raw('grand_total - returned_total'));
        $days = max(1, $from->diffInDays($to) + 1);
        $previous = (float) DB::table('sales')->where('tenant_id', $tenant->id)->whereIn('status', ['completed', 'partially_returned'])
            ->whereBetween('sold_at', [$from->copy()->subDays($days), $from->copy()->subSecond()])->sum(DB::raw('grand_total - returned_total'));
        $daysRunning = $entries->count();

        $link = AdPlanner::whatsappLink($tenant->phone, ($campaign->headline ? 'Halo, saya tertarik: '.$campaign->headline.'. ' : 'Halo, saya tertarik. ').'Kode: '.$campaign->tracking_code);

        return view('ads.show', [
            'campaign' => $campaign, 'entries' => $entries, 'spend' => $spend, 'attributed' => $attributed, 'chats' => $chats, 'periodSales' => $periodSales, 'previousSales' => $previous,
            'results' => (int) $entries->sum('results'), 'estimate' => AdPlanner::estimate((float) $campaign->daily_budget, $days, $campaign->objective),
            'advice' => AdPlanner::advice($spend, $attributed, $chats, $daysRunning), 'whatsappLink' => $link, 'adsManagerUrl' => AdPlanner::ADS_MANAGER_URL,
        ]);
    }

    public function updateStatus(Request $request, string $id): RedirectResponse
    {
        $campaign = $this->campaign($request, $id);
        $data = $request->validate(['status' => ['required', 'in:ready,running,paused,stopped'], 'meta_campaign_ref' => ['nullable', 'string', 'max:80']]);
        $allowed = ['draft' => ['ready'], 'ready' => ['running', 'stopped'], 'running' => ['paused', 'stopped'], 'paused' => ['running', 'stopped'], 'stopped' => []];
        if (! in_array($data['status'], $allowed[$campaign->status] ?? [], true)) {
            throw ValidationException::withMessages(['status' => 'Perubahan status ini tidak diizinkan dari status saat ini.']);
        }
        DB::table('ad_campaigns')->where('id', $campaign->id)->update(['status' => $data['status'], 'meta_campaign_ref' => $data['meta_campaign_ref'] ?? $campaign->meta_campaign_ref, 'updated_at' => now()]);
        $this->audit($request, 'ad_campaign.'.$data['status'], $campaign->id, ['name' => $campaign->name]);

        return back()->with('success', 'Status diperbarui. Jeda atau hentikan juga di Ads Manager agar biaya berhenti.');
    }

    public function storeSpend(Request $request, string $id): RedirectResponse
    {
        $campaign = $this->campaign($request, $id);
        $data = $request->validate([
            'spend_date' => ['required', 'date'], 'amount' => ['required', 'numeric', 'min:0', 'max:100000000'],
            'impressions' => ['nullable', 'integer', 'min:0'], 'clicks' => ['nullable', 'integer', 'min:0'], 'results' => ['nullable', 'integer', 'min:0'],
        ]);
        $this->upsertSpend($campaign, $data['spend_date'], (float) $data['amount'], (int) ($data['impressions'] ?? 0), (int) ($data['clicks'] ?? 0), (int) ($data['results'] ?? 0));

        return back()->with('success', 'Biaya iklan dicatat.');
    }

    public function importSpend(Request $request, string $id): RedirectResponse
    {
        $campaign = $this->campaign($request, $id);
        $request->validate(['file' => ['required', 'file', 'mimes:csv,txt', 'max:2048']]);
        $table = CsvTable::read($request->file('file')->getRealPath(), self::SPEND_ALIASES);
        foreach (['date', 'amount'] as $column) {
            if (! in_array($column, $table['header'], true)) {
                throw ValidationException::withMessages(['file' => 'Kolom wajib tidak ditemukan: '.$column.'.']);
            }
        }
        $count = 0;
        $skipped = 0;
        foreach ($table['rows'] as $row) {
            $cells = $row['cells'];
            try {
                $date = Carbon::parse($cells['date'])->toDateString();
            } catch (\Throwable) {
                $skipped++;

                continue;
            }
            $amount = CsvTable::number($cells['amount'] ?? '');
            if ($amount === null || $amount < 0) {
                $skipped++;

                continue;
            }
            $this->upsertSpend($campaign, $date, $amount, (int) CsvTable::number($cells['impressions'] ?? '0'), (int) CsvTable::number($cells['clicks'] ?? '0'), (int) CsvTable::number($cells['results'] ?? '0'));
            $count++;
        }

        return back()->with('success', "{$count} hari biaya diimpor, {$skipped} baris dilewati.");
    }

    public function destroy(Request $request, string $id): RedirectResponse
    {
        $campaign = $this->campaign($request, $id);
        abort_unless($campaign->status === 'draft', 422, 'Hanya rencana berstatus draf yang bisa dihapus.');
        DB::table('ad_campaigns')->where('id', $campaign->id)->delete();

        return redirect()->route('ads.index')->with('success', 'Rencana iklan dihapus.');
    }

    private function upsertSpend(object $campaign, string $date, float $amount, int $impressions, int $clicks, int $results): void
    {
        $existing = DB::table('ad_spend_entries')->where('campaign_id', $campaign->id)->where('spend_date', $date)->first();
        $values = ['amount' => $amount, 'impressions' => $impressions, 'clicks' => $clicks, 'results' => $results, 'updated_at' => now()];
        if ($existing) {
            DB::table('ad_spend_entries')->where('id', $existing->id)->update($values);

            return;
        }
        DB::table('ad_spend_entries')->insert($values + ['id' => (string) Str::uuid(), 'tenant_id' => $campaign->tenant_id, 'campaign_id' => $campaign->id, 'spend_date' => $date, 'created_at' => now()]);
    }

    private function uniqueCode(string $tenantId): string
    {
        do {
            $code = AdPlanner::trackingCode();
        } while (DB::table('ad_campaigns')->where('tenant_id', $tenantId)->where('tracking_code', $code)->exists());

        return $code;
    }

    private function campaign(Request $request, string $id): object
    {
        $campaign = DB::table('ad_campaigns')->where('tenant_id', $request->attributes->get('tenant')->id)->where('id', $id)->first();
        abort_unless($campaign, 404);

        return $campaign;
    }

    /** @param array<string, mixed> $after */
    private function audit(Request $request, string $action, string $subjectId, array $after): void
    {
        DB::table('audit_logs')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $request->attributes->get('tenant')->id, 'outlet_id' => $request->attributes->get('outlet')->id, 'actor_user_id' => auth()->id(),
            'action' => $action, 'subject_type' => 'ad_campaign', 'subject_id' => $subjectId, 'after' => json_encode($after), 'ip_address' => $request->ip(), 'occurred_at' => now(),
        ]);
    }
}
