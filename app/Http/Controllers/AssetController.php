<?php

namespace App\Http\Controllers;

use App\Models\AccountingPeriod;
use App\Support\AssetDepreciation;
use App\Support\AssetRegistry;
use App\Support\CsvDownload;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AssetController extends Controller
{
    public const CATEGORIES = ['equipment' => 'Peralatan', 'vehicle' => 'Kendaraan', 'electronics' => 'Elektronik',        'furniture' => 'Perabot', 'building' => 'Bangunan', 'other' => 'Lainnya'];

    /** Umur pakai bawaan (bulan) untuk mode cepat; akuntan boleh mengubahnya per aset. */
    public const DEFAULT_LIFE_MONTHS = ['equipment' => 60, 'vehicle' => 96, 'electronics' => 48, 'furniture' => 96, 'building' => 240, 'other' => 60];

    public function index(Request $request): View
    {
        $tenant = $request->attributes->get('tenant');
        $today = Carbon::now($tenant->timezone)->startOfDay();
        $showDeleted = $request->boolean('show_deleted');
        $assetQuery = DB::table('business_assets')->where('tenant_id', $tenant->id);
        $showDeleted ? $assetQuery->where('status', 'deleted') : $assetQuery->where('status', '!=', 'deleted');
        $stats = $this->maintenanceStats($tenant->id, $today);
        $rentals = $this->rentalSummary($tenant->id);
        $assets = $assetQuery->orderByRaw("CASE status WHEN 'disposed' THEN 1 ELSE 0 END")->orderBy('name')->get()->map(function ($asset) use ($today, $stats, $rentals) {
            $asset->rental = $rentals[$asset->id] ?? null;
            $asset->maintenance_total = $stats[$asset->id]['total'] ?? 0;
            $asset->recent_repairs = $stats[$asset->id]['recent'] ?? 0;
            $asset->maintenance_count = DB::table('asset_maintenance_records')->where('business_asset_id', $asset->id)->count();
            $asset->has_financial_history = (bool) $asset->acquisition_journal_entry_id || DB::table('asset_depreciation_entries')->where('business_asset_id', $asset->id)->exists();

            return $this->present($asset, $today);
        });
        $active = $assets->where('status', 'active');
        $summary = ['count' => $active->count(),            'cost' => (float) $active->sum('purchase_cost'),            'bookValue' => (float) $active->sum('book_value'),            'dueSoon' => $active->filter(fn ($asset) => $asset->maintenance_state !== 'ok' || $asset->reminders !== [])->count()];
        $deletedCount = DB::table('business_assets')->where('tenant_id', $tenant->id)->where('status', 'deleted')->count();

        return view('assets.index', ['employees' => $this->activeEmployees($tenant->id), 'fiscalGroups' => DB::table('asset_fiscal_groups')->orderBy('life_years')->get(), 'threshold' => AssetRegistry::capitalizationThreshold($tenant->id), 'mode' => AssetRegistry::mode($tenant->id), 'assets' => $assets, 'summary' => $summary, 'categories' => self::CATEGORIES, 'showDeleted' => $showDeleted, 'deletedCount' => $deletedCount]);
    }

    /** @return \Illuminate\Support\Collection<int, object> */
    private function activeEmployees(string $tenantId)
    {
        return DB::table('employees')->where('tenant_id', $tenantId)->where('status', 'active')->orderBy('name')->get(['id', 'name', 'position']);
    }

    public function storeAttachment(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $asset = DB::table('business_assets')->where('tenant_id', $tenant->id)->where('id', $id)->first();
        abort_unless($asset && $asset->status !== 'deleted', 404);
        $data = $request->validate([
            'kind' => ['required', 'in:photo,receipt,other'],
            'file' => ['required', 'file', 'max:5120', 'mimes:jpg,jpeg,png,webp,pdf'],
        ]);
        $file = $request->file('file');
        if ($data['kind'] === 'photo' && $file->getClientOriginalExtension() !== '' && strtolower($file->extension()) === 'pdf') {
            throw ValidationException::withMessages(['file' => 'Foto aset harus berupa gambar (JPG, PNG, atau WebP).']);
        }
        if (DB::table('asset_attachments')->where('business_asset_id', $id)->count() >= 20) {
            throw ValidationException::withMessages(['file' => 'Maksimal 20 lampiran per aset.']);
        }
        $attachmentId = (string) Str::uuid();
        $path = $file->storeAs('assets/'.$tenant->id.'/'.$id, $attachmentId.'.'.$file->extension(), 'local');
        $now = now($tenant->timezone);
        DB::table('asset_attachments')->insert(['id' => $attachmentId, 'tenant_id' => $tenant->id, 'business_asset_id' => $id, 'kind' => $data['kind'], 'original_name' => Str::limit($file->getClientOriginalName(), 180, ''), 'path' => $path, 'mime' => (string) $file->getMimeType(), 'size' => (int) $file->getSize(), 'created_by_user_id' => auth()->id(), 'created_at' => $now, 'updated_at' => $now]);

        return back()->with('success', 'Lampiran disimpan.');
    }

    public function attachment(Request $request, string $id, string $attachmentId): StreamedResponse
    {
        $tenant = $request->attributes->get('tenant');
        $attachment = DB::table('asset_attachments')->where('tenant_id', $tenant->id)->where('business_asset_id', $id)->where('id', $attachmentId)->first();
        abort_unless($attachment && Storage::disk('local')->exists($attachment->path), 404);

        return Storage::disk('local')->response($attachment->path, $attachment->original_name, ['Cache-Control' => 'private, max-age=3600', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function destroyAttachment(Request $request, string $id, string $attachmentId): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $attachment = DB::table('asset_attachments')->where('tenant_id', $tenant->id)->where('business_asset_id', $id)->where('id', $attachmentId)->first();
        abort_unless($attachment, 404);
        DB::table('asset_attachments')->where('id', $attachmentId)->delete();
        Storage::disk('local')->delete($attachment->path);

        return back()->with('success', 'Lampiran dihapus.');
    }

    /**
     * Ringkasan sewa per aset yang ditautkan ke unit sewa: pendapatan sewa selesai, sewa berjalan, dan penyewa saat ini.
     *
     * @return array<string, array{unit_code: string, revenue: float, rentals: int, current: ?string}>
     */
    private function rentalSummary(string $tenantId, ?string $assetId = null): array
    {
        $units = DB::table('rental_units')->where('tenant_id', $tenantId)->whereNotNull('business_asset_id')->when($assetId, fn ($query) => $query->where('business_asset_id', $assetId))->get(['id', 'unit_code', 'business_asset_id']);
        $summary = [];
        foreach ($units as $unit) {
            $lines = DB::table('rental_lines')->join('rentals', 'rentals.id', '=', 'rental_lines.rental_id')->where('rental_lines.rental_unit_id', $unit->id)->whereIn('rentals.status', ['active', 'completed'])
                ->get(['rentals.status', 'rentals.renter_name', 'rentals.rental_number', 'rental_lines.line_fee', 'rental_lines.late_charge', 'rental_lines.condition_charge']);
            $active = $lines->firstWhere('status', 'active');
            $summary[$unit->business_asset_id] = [
                'unit_code' => $unit->unit_code,
                'revenue' => round((float) $lines->where('status', 'completed')->sum(fn ($line) => (float) $line->line_fee + (float) $line->late_charge + (float) $line->condition_charge), 2),
                'rentals' => $lines->where('status', 'completed')->count(),
                'current' => $active ? $active->renter_name.' ('.$active->rental_number.')' : null,
            ];
        }

        return $summary;
    }

    public function damageReports(Request $request): View
    {
        $tenant = $request->attributes->get('tenant');
        $status = $request->query('status', 'active');
        $reports = DB::table('asset_damage_reports')->join('business_assets', 'business_assets.id', '=', 'asset_damage_reports.business_asset_id')->leftJoin('employees', 'employees.id', '=', 'asset_damage_reports.reported_by_employee_id')
            ->where('asset_damage_reports.tenant_id', $tenant->id)
            ->when($status === 'active', fn ($query) => $query->whereIn('asset_damage_reports.status', ['open', 'in_service']))
            ->when($status === 'closed', fn ($query) => $query->whereIn('asset_damage_reports.status', ['resolved']))
            ->orderByDesc('asset_damage_reports.created_at')->limit(200)
            ->get(['asset_damage_reports.*', 'business_assets.name as asset_name', 'business_assets.code as asset_code', 'employees.name as employee_name']);

        return view('assets.damage', ['reports' => $reports, 'status' => $status]);
    }

    public function damagePhoto(Request $request, string $reportId): StreamedResponse
    {
        $tenant = $request->attributes->get('tenant');
        $report = DB::table('asset_damage_reports')->where('tenant_id', $tenant->id)->where('id', $reportId)->first();
        abort_unless($report && $report->photo_path && Storage::disk('local')->exists($report->photo_path), 404);

        return Storage::disk('local')->response($report->photo_path, null, ['Cache-Control' => 'private, max-age=3600', 'X-Content-Type-Options' => 'nosniff']);
    }

    /** Laporan jadi tugas servis: aset ditandai jatuh tempo perawatan hari ini sehingga muncul di pengingat. */
    public function takeDamage(Request $request, string $reportId): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $now = now($tenant->timezone);
        DB::transaction(function () use ($tenant, $reportId, $now) {
            $report = DB::table('asset_damage_reports')->where('tenant_id', $tenant->id)->where('id', $reportId)->lockForUpdate()->first();
            abort_unless($report && $report->status === 'open', 404);
            DB::table('asset_damage_reports')->where('id', $reportId)->update(['status' => 'in_service', 'taken_at' => $now, 'handled_by_user_id' => auth()->id(), 'updated_at' => $now]);
            DB::table('business_assets')->where('id', $report->business_asset_id)->where('tenant_id', $tenant->id)->whereIn('status', ['active', 'inactive'])->update(['next_maintenance_due' => $now->toDateString(), 'updated_at' => $now]);
        });

        return back()->with('success', 'Laporan dijadikan tugas servis. Catat biaya servis dari halaman aset setelah selesai.');
    }

    public function resolveDamage(Request $request, string $reportId): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $data = $request->validate(['resolution_note' => ['nullable', 'string', 'max:500']]);
        $now = now($tenant->timezone);
        $updated = DB::table('asset_damage_reports')->where('tenant_id', $tenant->id)->where('id', $reportId)->whereIn('status', ['open', 'in_service'])
            ->update(['status' => 'resolved', 'resolution_note' => $data['resolution_note'] ?? null, 'resolved_at' => $now, 'handled_by_user_id' => auth()->id(), 'updated_at' => $now]);
        abort_unless($updated === 1, 404);

        return back()->with('success', 'Laporan ditandai selesai.');
    }

    public function remindWhatsapp(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $asset = DB::table('business_assets')->where('tenant_id', $tenant->id)->where('id', $id)->whereIn('status', ['active', 'inactive'])->first();
        abort_unless($asset !== null, 404);
        $employee = $asset->responsible_employee_id ? DB::table('employees')->where('tenant_id', $tenant->id)->where('id', $asset->responsible_employee_id)->first() : null;
        $setting = \App\Support\InboxSettings::find($tenant->id);
        try {
            if (! $employee) {
                throw new \RuntimeException('Aset ini belum punya penanggung jawab.');
            }
            if (! $asset->next_maintenance_due) {
                throw new \RuntimeException('Aset ini belum punya jadwal perawatan.');
            }
            if ($setting === null) {
                throw new \RuntimeException('WhatsApp resmi belum diatur di Pengaturan WhatsApp.');
            }
            \App\Support\WhatsAppReminder::send($setting, $tenant->id, null, $employee->name, (string) $employee->phone, $setting->reminder_asset_template ?: 'pengingat_servis_aset',
                \App\Support\WhatsAppReminder::assetParams($tenant, $employee, $asset, Carbon::now($tenant->timezone)->startOfDay()), $request->user()->id);
        } catch (\RuntimeException $exception) {
            return back()->withErrors(['phone' => $exception->getMessage()]);
        }

        return back()->with('success', 'Pengingat servis terkirim ke '.$employee->name.' lewat WhatsApp.');
    }

    public function report(Request $request): View|StreamedResponse
    {
        $tenant = $request->attributes->get('tenant');
        $today = Carbon::now($tenant->timezone)->startOfDay();
        $year = max(2000, min((int) $request->query('year', $today->year), $today->year + 1));
        $stats = $this->maintenanceStats($tenant->id, $today);
        $groups = DB::table('asset_fiscal_groups')->get()->keyBy('code');
        $yearCosts = DB::table('asset_maintenance_records')->where('tenant_id', $tenant->id)->whereBetween('performed_at', [$year.'-01-01', $year.'-12-31'])
            ->selectRaw('business_asset_id, SUM(cost) as total')->groupBy('business_asset_id')->pluck('total', 'business_asset_id');
        $postedByAsset = DB::table('asset_depreciation_entries')->where('tenant_id', $tenant->id)->where('period', 'like', $year.'-%')
            ->selectRaw('business_asset_id, SUM(amount) as total')->groupBy('business_asset_id')->pluck('total', 'business_asset_id');
        $rentals = $this->rentalSummary($tenant->id);
        $employeeNames = DB::table('employees')->where('tenant_id', $tenant->id)->pluck('name', 'id');
        $assets = DB::table('business_assets')->where('tenant_id', $tenant->id)->where('status', '!=', 'deleted')->orderBy('name')->get()->map(function ($asset) use ($rentals, $employeeNames, $today, $stats, $groups, $yearCosts, $postedByAsset, $year) {
            $asset->maintenance_total = $stats[$asset->id]['total'] ?? 0;
            $asset->recent_repairs = $stats[$asset->id]['recent'] ?? 0;
            $asset = $this->present($asset, $today);
            $asset->responsible_name = $employeeNames[$asset->responsible_employee_id] ?? null;
            $asset->rental = $rentals[$asset->id] ?? null;
            $asset->year_maintenance = (float) ($yearCosts[$asset->id] ?? 0);
            $asset->year_commercial = (float) ($postedByAsset[$asset->id] ?? 0);
            $group = $asset->fiscal_group ? $groups->get($asset->fiscal_group) : null;
            $asset->year_fiscal = $group
                ? AssetDepreciation::fiscalForYear((float) $asset->purchase_cost, $asset->purchase_date, (array) $group, $asset->depreciation_method ?? 'straight_line', $year)
                : null;

            return $asset;
        });
        $live = $assets->whereIn('status', ['active', 'inactive']);
        $monthly = DB::table('asset_depreciation_entries')->where('tenant_id', $tenant->id)->where('period', 'like', $year.'-%')
            ->selectRaw('period, SUM(amount) as total')->groupBy('period')->orderBy('period')->pluck('total', 'period');

        if ($request->query('format') === 'csv') {
            return CsvDownload::stream('laporan-aset-'.$year.'.csv', ['kode', 'nama', 'kategori', 'status', 'penanggung_jawab', 'tanggal_beli', 'harga_perolehan', 'umur_terpakai', 'nilai_buku', 'penyusutan_komersial_'.$year, 'penyusutan_fiskal_'.$year, 'biaya_perawatan_'.$year, 'pendapatan_sewa'],
                $assets->map(fn ($asset) => [$asset->code, $asset->name, self::CATEGORIES[$asset->category] ?? $asset->category, $asset->rental && $asset->rental['current'] ? 'disewakan' : $asset->status, $asset->responsible_name ?? '', $asset->purchase_date,
                    (float) $asset->purchase_cost, $asset->age_label, (float) $asset->book_value, (float) $asset->year_commercial, $asset->year_fiscal === null ? '' : (float) $asset->year_fiscal, (float) $asset->year_maintenance, $asset->rental ? (float) $asset->rental['revenue'] : '']));
        }

        return view('assets.report', [
            'year' => $year,
            'assets' => $assets,
            'nearEnd' => $live->filter(fn ($asset) => $asset->life_used_percent >= 85)->sortByDesc('life_used_percent')->values(),
            'idle' => $live->where('status', 'inactive')->values(),
            'maintenanceRanking' => $assets->filter(fn ($asset) => $asset->year_maintenance > 0)->sortByDesc('year_maintenance')->values(),
            'monthly' => $monthly,
            'totals' => ['cost' => (float) $live->sum('purchase_cost'), 'bookValue' => (float) $live->sum('book_value'), 'commercial' => (float) $assets->sum('year_commercial'), 'fiscal' => (float) $assets->sum('year_fiscal'), 'unclassified' => $assets->whereNull('year_fiscal')->where('status', '!=', 'disposed')->count()],
            'categories' => self::CATEGORIES,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        if ($request->boolean('quick')) {
            $category = array_key_exists((string) $request->input('category'), self::CATEGORIES) ? (string) $request->input('category') : 'other';
            $request->merge(['category' => $category, 'useful_life_months' => $request->input('useful_life_months') ?: self::DEFAULT_LIFE_MONTHS[$category], 'salvage_value' => 0, 'funding' => 'none']);
        }
        $data = $request->validate([ 'responsible_employee_id' => ['nullable', \Illuminate\Validation\Rule::exists('employees', 'id')->where('tenant_id', $tenant->id)], 'fiscal_group' => ['nullable', 'exists:asset_fiscal_groups,code'], 'depreciation_method' => ['nullable', 'in:straight_line,declining_balance'], 'warranty_until' => ['nullable', 'date'], 'vehicle_tax_due' => ['nullable', 'date'], 'vehicle_permit_due' => ['nullable', 'date'], 'name' => ['required', 'string', 'max:160'], 'category' => ['required', 'in:'.implode(',', array_keys(self::CATEGORIES))],            'serial_number' => ['nullable', 'string', 'max:128'], 'location' => ['nullable', 'string', 'max:160'],            'purchase_date' => ['required', 'date', 'before_or_equal:today'], 'purchase_cost' => ['required', 'numeric', 'min:0', 'max:99999999999999'],            'useful_life_months' => ['required', 'integer', 'min:1', 'max:600'], 'salvage_value' => ['nullable', 'numeric', 'min:0', 'lte:purchase_cost'],            'maintenance_interval_days' => ['nullable', 'integer', 'min:1', 'max:3650'], 'notes' => ['nullable', 'string', 'max:2000'],            'funding' => ['required', 'in:none,cash,bank_transfer,owner_equity']]);
        $this->assertDepreciationChoice($data);
        $threshold = AssetRegistry::capitalizationThreshold($tenant->id);
        if ($threshold > 0 && (float) $data['purchase_cost'] < $threshold) {
            throw ValidationException::withMessages(['purchase_cost' => 'Harga di bawah batas kapitalisasi (Rp '.number_format($threshold, 0, ',', '.').'). Catat sebagai pengeluaran biasa, bukan aset.']);
        }
        $now = now($tenant->timezone);
        $interval = $data['maintenance_interval_days'] ?? null;
        $assetId = (string) Str::uuid();
        DB::table('business_assets')->insert(['id' => $assetId, 'tenant_id' => $tenant->id, 'outlet_id' => $outlet->id, 'code' => $this->nextCode($tenant->id),            'responsible_employee_id' => $data['responsible_employee_id'] ?? null, 'fiscal_group' => $data['fiscal_group'] ?? null, 'depreciation_method' => $data['depreciation_method'] ?? 'straight_line', 'warranty_until' => $data['warranty_until'] ?? null, 'vehicle_tax_due' => $data['vehicle_tax_due'] ?? null, 'vehicle_permit_due' => $data['vehicle_permit_due'] ?? null, 'name' => $data['name'], 'category' => $data['category'], 'serial_number' => $data['serial_number'] ?? null,            'location' => $data['location'] ?? null, 'purchase_date' => $data['purchase_date'], 'purchase_cost' => $data['purchase_cost'],            'useful_life_months' => $data['useful_life_months'], 'salvage_value' => $data['salvage_value'] ?? 0,            'maintenance_interval_days' => $interval,            'next_maintenance_due' => $interval ? Carbon::parse($data['purchase_date'])->addDays($interval)->toDateString() : null,            'status' => 'active', 'notes' => $data['notes'] ?? null, 'created_by_user_id' => auth()->id(),            'created_at' => $now, 'updated_at' => $now]);
        if ($data['funding'] !== 'none') {
            DB::transaction(fn () => $this->postAcquisition($tenant, $outlet, $assetId, $data['funding'], $now), attempts: 3);
        }

        return redirect()->route('assets.index')->with('success', $data['funding'] === 'none' ? 'Aset berhasil dicatat tanpa jurnal perolehan.' : 'Aset dicatat dan jurnal perolehan diposting.');
    }

    public function acquisition(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $data = $request->validate(['funding' => ['required', 'in:cash,bank_transfer,owner_equity']]);
        DB::transaction(fn () => $this->postAcquisition($tenant, $outlet, $id, $data['funding'], now($tenant->timezone)), attempts: 3);

        return back()->with('success', 'Jurnal perolehan aset diposting.');
    }

    public function update(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $data = $request->validate([ 'responsible_employee_id' => ['nullable', \Illuminate\Validation\Rule::exists('employees', 'id')->where('tenant_id', $tenant->id)], 'fiscal_group' => ['nullable', 'exists:asset_fiscal_groups,code'], 'depreciation_method' => ['nullable', 'in:straight_line,declining_balance'], 'warranty_until' => ['nullable', 'date'], 'vehicle_tax_due' => ['nullable', 'date'], 'vehicle_permit_due' => ['nullable', 'date'], 'name' => ['required', 'string', 'max:160'], 'category' => ['required', 'in:'.implode(',', array_keys(self::CATEGORIES))],            'serial_number' => ['nullable', 'string', 'max:128'], 'location' => ['nullable', 'string', 'max:160'],            'purchase_date' => ['required', 'date', 'before_or_equal:today'], 'purchase_cost' => ['required', 'numeric', 'min:0', 'max:99999999999999'],            'useful_life_months' => ['required', 'integer', 'min:1', 'max:600'], 'salvage_value' => ['nullable', 'numeric', 'min:0', 'lte:purchase_cost'],            'maintenance_interval_days' => ['nullable', 'integer', 'min:1', 'max:3650'], 'notes' => ['nullable', 'string', 'max:2000']]);
        $this->assertDepreciationChoice($data);
        DB::transaction(function () use ($tenant, $id, $data) {
            $asset = DB::table('business_assets')->where('tenant_id', $tenant->id)->where('id', $id)->lockForUpdate()->first();
            abort_unless($asset && ! in_array($asset->status, ['disposed', 'deleted'], true), 404);
            if (($data['depreciation_method'] ?? 'straight_line') !== ($asset->depreciation_method ?? 'straight_line') && DB::table('asset_depreciation_entries')->where('business_asset_id', $asset->id)->exists()) {
                throw ValidationException::withMessages(['depreciation_method' => 'Metode penyusutan tidak bisa diubah setelah ada jurnal penyusutan.']);
            }
            $hasFinancialHistory = $asset->acquisition_journal_entry_id || DB::table('asset_depreciation_entries')->where('business_asset_id', $asset->id)->exists();
            if ($hasFinancialHistory && ($data['purchase_date'] !== $asset->purchase_date || abs((float) $data['purchase_cost'] - (float) $asset->purchase_cost) > 0.004 || (int) $data['useful_life_months'] !== (int) $asset->useful_life_months || abs((float) ($data['salvage_value'] ?? 0) - (float) $asset->salvage_value) > 0.004)) {
                throw ValidationException::withMessages(['purchase_cost' => 'Tanggal dan nilai perolehan tidak bisa diubah setelah jurnal perolehan atau penyusutan dicatat.']);
            }            $interval = $data['maintenance_interval_days'] ?? null;
            $dueDate = $asset->next_maintenance_due;
            if ($interval != $asset->maintenance_interval_days) {
                if (! $interval) {
                    $dueDate = null;
                } else {
                    $lastService = DB::table('asset_maintenance_records')->where('business_asset_id', $asset->id)->max('performed_at');
                    $dueDate = Carbon::parse($lastService ?: $data['purchase_date'])->addDays((int) $interval)->toDateString();
                }
            }            DB::table('business_assets')->where('id', $asset->id)->update(['responsible_employee_id' => $data['responsible_employee_id'] ?? null, 'fiscal_group' => $data['fiscal_group'] ?? null, 'depreciation_method' => $data['depreciation_method'] ?? 'straight_line', 'fiscal_group' => $data['fiscal_group'] ?? null, 'depreciation_method' => $data['depreciation_method'] ?? 'straight_line', 'warranty_until' => $data['warranty_until'] ?? null, 'vehicle_tax_due' => $data['vehicle_tax_due'] ?? null, 'vehicle_permit_due' => $data['vehicle_permit_due'] ?? null, 'name' => $data['name'], 'category' => $data['category'], 'serial_number' => $data['serial_number'] ?? null,                'location' => $data['location'] ?? null, 'purchase_date' => $data['purchase_date'],                'purchase_cost' => $data['purchase_cost'], 'useful_life_months' => $data['useful_life_months'],                'salvage_value' => $data['salvage_value'] ?? 0, 'maintenance_interval_days' => $interval,                'next_maintenance_due' => $dueDate, 'notes' => $data['notes'] ?? null, 'updated_at' => now($tenant->timezone)]);
            DB::table('audit_logs')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'outlet_id' => $asset->outlet_id,                'actor_user_id' => auth()->id(), 'action' => 'asset.updated', 'subject_type' => 'business_asset', 'subject_id' => $asset->id,                'after' => json_encode(['name' => $data['name'], 'category' => $data['category']]), 'occurred_at' => now($tenant->timezone)]);
        }, attempts: 3);

        return back()->with('success', 'Data aset berhasil diperbarui.');
    }

    public function toggleStatus(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $asset = DB::table('business_assets')->where('tenant_id', $tenant->id)->where('id', $id)->first();
        abort_unless($asset && in_array($asset->status, ['active', 'inactive'], true), 422, 'Aset dilepas atau dihapus tidak bisa diaktifkan/nonaktifkan.');
        $status = $asset->status === 'active' ? 'inactive' : 'active';
        DB::table('business_assets')->where('id', $id)->update(['status' => $status, 'updated_at' => now($tenant->timezone)]);

        return back()->with('success', $status === 'active' ? 'Aset diaktifkan kembali.' : 'Aset dinonaktifkan.');
    }

    public function destroy(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $asset = DB::table('business_assets')->where('tenant_id', $tenant->id)->where('id', $id)->first();
        abort_unless($asset && ! in_array($asset->status, ['disposed', 'deleted'], true), 404);
        if ($asset->acquisition_journal_entry_id || DB::table('asset_depreciation_entries')->where('business_asset_id', $id)->exists()) {
            throw ValidationException::withMessages(['asset' => 'Aset sudah memiliki catatan akuntansi dan tidak bisa dihapus. Nonaktifkan atau lepas aset agar histori tetap aman.']);
        }        DB::table('business_assets')->where('tenant_id', $tenant->id)->where('id', $id)->update(['status' => 'deleted', 'next_maintenance_due' => null, 'updated_at' => now($tenant->timezone)]);

        return redirect()->route('assets.index')->with('success', 'Aset dihapus dari daftar aktif. Histori maintenance tetap tersimpan dan aset bisa dipulihkan.');
    }

    public function restore(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $updated = DB::table('business_assets')->where('tenant_id', $tenant->id)->where('id', $id)->where('status', 'deleted')->update(['status' => 'inactive', 'updated_at' => now($tenant->timezone)]);
        abort_unless($updated > 0, 422, 'Aset ini tidak ada di daftar dihapus.');

        return redirect()->route('assets.index')->with('success', 'Aset dipulihkan dalam status nonaktif.');
    }

    /**     * Dr Aset Tetap (1500); Cr kas, bank, atau Modal Pemilik (aset disetor pemilik).     */
    private function postAcquisition(object $tenant, object $outlet, string $assetId, string $funding, $now): void
    {
        $asset = DB::table('business_assets')->where('tenant_id', $tenant->id)->where('id', $assetId)->lockForUpdate()->first();
        abort_unless($asset && ! in_array($asset->status, ['disposed', 'deleted'], true), 404);
        abort_if($asset->acquisition_journal_entry_id, 422, 'Jurnal perolehan aset ini sudah diposting.');
        $cost = round((float) $asset->purchase_cost, 2);
        if ($cost <= 0) {
            throw ValidationException::withMessages(['funding' => 'Harga beli nol tidak perlu dijurnal.']);
        }        AccountingPeriod::assertOpen($tenant->id, $asset->purchase_date);
        if ($funding === 'owner_equity') {
            $creditAccount = $this->systemAccount($tenant->id, '3010', 'Modal Pemilik', 'equity', 'credit', $now);
        } else {
            $cashAccount = DB::table('cash_accounts')->where('tenant_id', $tenant->id)->where('outlet_id', $outlet->id)->where('type', $funding === 'cash' ? 'cash' : 'bank')->where('is_active', true)->first();
            if (! $cashAccount || ! $cashAccount->chart_account_id) {
                throw ValidationException::withMessages(['funding' => 'Akun kas atau bank belum disiapkan.']);
            }            $creditAccount = (object) ['id' => $cashAccount->chart_account_id];
        }        $fixedAssets = $this->systemAccount($tenant->id, '1500', 'Aset Tetap', 'asset', 'debit', $now);
        $entryId = (string) Str::uuid();
        $openShift = $funding === 'cash' ? DB::table('cash_shifts')->where('tenant_id', $tenant->id)->where('outlet_id', $outlet->id)->where('cashier_user_id', auth()->id())->where('status', 'open')->first() : null;
        DB::table('journal_entries')->insert(['id' => $entryId, 'tenant_id' => $tenant->id, 'outlet_id' => $outlet->id, 'entry_number' => 'ACQ-'.$asset->code,            'entry_date' => $asset->purchase_date, 'status' => 'posted', 'description' => 'Perolehan aset '.$asset->name,            'source_type' => 'asset_acquisition', 'source_id' => $asset->id, 'idempotency_key' => 'asset-acquisition:'.$asset->id, 'cash_shift_id' => $openShift?->id,            'posted_at' => $now, 'posted_by_user_id' => auth()->id(), 'created_by_user_id' => auth()->id(), 'created_at' => $now, 'updated_at' => $now]);
        foreach ([[$fixedAssets->id, $cost, 0], [$creditAccount->id, 0, $cost]] as [$accountId, $debit, $credit]) {
            DB::table('journal_lines')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'journal_entry_id' => $entryId, 'account_id' => $accountId,                'description' => 'Perolehan '.$asset->code, 'debit' => $debit, 'credit' => $credit, 'created_at' => $now, 'updated_at' => $now]);
        }        DB::table('business_assets')->where('id', $asset->id)->update(['acquisition_journal_entry_id' => $entryId, 'updated_at' => $now]);
    }

    /**     * Posting penyusutan garis lurus per bulan (Dr Beban Penyusutan, Cr Akumulasi Penyusutan).     * Mulai bulan setelah pembelian, berhenti di bulan pelepasan, dan bulan yang terlewat ikut disusulkan.     */
    public function postDepreciation(Request $request): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $data = $request->validate(['period' => ['required', 'regex:/^\d{4}-\d{2}$/']]);
        $target = Carbon::createFromFormat('Y-m-d', $data['period'].'-01', $tenant->timezone)->startOfMonth();
        if ($target->gt(Carbon::now($tenant->timezone)->startOfMonth())) {
            throw ValidationException::withMessages(['period' => 'Penyusutan tidak bisa diposting untuk bulan yang belum berjalan.']);
        }        $posted = DB::transaction(function () use ($tenant, $outlet, $target) {
            $now = now($tenant->timezone);
            $expense = $this->systemAccount($tenant->id, '6080', 'Beban Penyusutan', 'expense', 'debit', $now);
            $accumulated = $this->systemAccount($tenant->id, '1590', 'Akumulasi Penyusutan', 'asset', 'credit', $now);
            $count = 0;
            $declineRates = DB::table('asset_fiscal_groups')->whereNotNull('declining_balance_rate')->pluck('declining_balance_rate', 'code')->map(fn ($rate) => (float) $rate / 100)->all();
            $assets = DB::table('business_assets')->where('tenant_id', $tenant->id)->where('status', '!=', 'deleted')->lockForUpdate()->get();
            foreach ($assets as $asset) {
                $depreciable = round(max(0.0, (float) $asset->purchase_cost - (float) $asset->salvage_value), 2);
                if ($depreciable <= 0) {
                    continue;
                }                $postedTotal = (float) DB::table('asset_depreciation_entries')->where('business_asset_id', $asset->id)->sum('amount');
                $postedPeriods = DB::table('asset_depreciation_entries')->where('business_asset_id', $asset->id)->pluck('period')->all();
                $cursor = Carbon::parse($asset->purchase_date, $tenant->timezone)->startOfMonth()->addMonth();
                $last = $asset->disposed_at ? Carbon::parse($asset->disposed_at, $tenant->timezone)->startOfMonth() : $target->copy();
                $last = $last->min($target);
                for (; $cursor->lte($last); $cursor->addMonth()) {
                    $period = $cursor->format('Y-m');
                    if (in_array($period, $postedPeriods, true)) {
                        continue;
                    }                    $amount = AssetDepreciation::monthly((string) ($asset->depreciation_method ?? 'straight_line'), (float) $asset->purchase_cost, (float) $asset->salvage_value, (int) $asset->useful_life_months, $postedTotal, isset($declineRates[$asset->fiscal_group ?? '']) ? $declineRates[$asset->fiscal_group] : null);
                    if ($amount <= 0) {
                        break;
                    }                    $entryId = (string) Str::uuid();
                    $entryDate = $cursor->copy()->endOfMonth()->min($now)->toDateString();
                    AccountingPeriod::assertOpen($tenant->id, $entryDate);
                    DB::table('journal_entries')->insert(['id' => $entryId, 'tenant_id' => $tenant->id, 'outlet_id' => $outlet->id, 'entry_number' => 'DEP-'.$asset->code.'-'.$period,                        'entry_date' => $entryDate, 'status' => 'posted', 'description' => 'Penyusutan '.$asset->name.' '.$period,                        'source_type' => 'asset_depreciation', 'source_id' => $asset->id, 'idempotency_key' => 'asset-depreciation:'.$asset->id.':'.$period,                        'posted_at' => $now, 'posted_by_user_id' => auth()->id(), 'created_by_user_id' => auth()->id(), 'created_at' => $now, 'updated_at' => $now]);
                    foreach ([[$expense->id, $amount, 0], [$accumulated->id, 0, $amount]] as [$accountId, $debit, $credit]) {
                        DB::table('journal_lines')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'journal_entry_id' => $entryId, 'account_id' => $accountId,                            'description' => 'Penyusutan '.$asset->code.' '.$period, 'debit' => $debit, 'credit' => $credit, 'created_at' => $now, 'updated_at' => $now]);
                    }                    DB::table('asset_depreciation_entries')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'business_asset_id' => $asset->id, 'period' => $period,                        'amount' => $amount, 'journal_entry_id' => $entryId, 'created_by_user_id' => auth()->id(), 'created_at' => $now, 'updated_at' => $now]);
                    $postedTotal += $amount;
                    $count++;
                }
            }

            return $count;
        }, attempts: 3);

        return back()->with('success', $posted > 0 ? $posted.' jurnal penyusutan diposting.' : 'Tidak ada penyusutan baru untuk diposting.');
    }

    public function show(Request $request, string $id): View
    {
        $tenant = $request->attributes->get('tenant');
        $asset = DB::table('business_assets')->where('tenant_id', $tenant->id)->where('id', $id)->first();
        abort_unless($asset !== null, 404);
        $records = DB::table('asset_maintenance_records')->where('tenant_id', $tenant->id)->where('business_asset_id', $id)->orderByDesc('performed_at')->orderByDesc('created_at')->get();
        $today = Carbon::now($tenant->timezone)->startOfDay();
        $stats = $this->maintenanceStats($tenant->id, $today, $id);
        $asset->maintenance_total = $stats[$id]['total'] ?? 0;
        $asset->recent_repairs = $stats[$id]['recent'] ?? 0;

        return view('assets.show', ['damageReports' => DB::table('asset_damage_reports')->where('tenant_id', $tenant->id)->where('business_asset_id', $id)->whereIn('status', ['open', 'in_service'])->orderByDesc('created_at')->get(), 'rental' => $this->rentalSummary($tenant->id, $id)[$id] ?? null, 'employees' => $this->activeEmployees($tenant->id), 'attachments' => DB::table('asset_attachments')->where('tenant_id', $tenant->id)->where('business_asset_id', $id)->orderBy('created_at')->get(), 'responsible' => $asset->responsible_employee_id ? DB::table('employees')->where('tenant_id', $tenant->id)->where('id', $asset->responsible_employee_id)->value('name') : null, 'asset' => $this->present($asset, $today), 'records' => $records,            'depreciations' => DB::table('asset_depreciation_entries')->where('business_asset_id', $id)->orderByDesc('period')->get(),            'categories' => self::CATEGORIES, 'maintenanceCost' => (float) $records->sum('cost')]);
    }

    public function storeMaintenance(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $asset = DB::table('business_assets')->where('tenant_id', $tenant->id)->where('id', $id)->first();
        abort_unless($asset && ! in_array($asset->status, ['disposed', 'deleted'], true), 404);
        $data = $request->validate(['performed_at' => ['required', 'date', 'before_or_equal:today'], 'description' => ['required', 'string', 'max:500'],            'cost' => ['nullable', 'numeric', 'min:0', 'max:99999999999999'], 'performed_by' => ['nullable', 'string', 'max:160'],
            'paid_from' => ['nullable', 'in:cash,bank_transfer,none']]);
        $now = now($tenant->timezone);
        $cost = round((float) ($data['cost'] ?? 0), 2);
        $paidFrom = $data['paid_from'] ?? 'none';
        DB::transaction(function () use ($tenant, $outlet, $asset, $data, $now, $cost, $paidFrom) {
            $recordId = (string) Str::uuid();
            $journalId = null;
            if ($cost > 0 && $paidFrom !== 'none') {
                AccountingPeriod::assertOpen($tenant->id, $data['performed_at']);
                $expense = $this->systemAccount($tenant->id, '6070', 'Perawatan & perbaikan', 'expense', 'debit', $now);
                $journalId = $this->postJournal($tenant, $outlet, 'MNT-'.$asset->code.'-'.Str::upper(Str::random(5)), $data['performed_at'], 'Perawatan '.$asset->name.': '.Str::limit($data['description'], 120, ''), 'asset_maintenance', $recordId, 'asset-maintenance:'.$recordId,
                    [[$expense->id, $cost, 0], [$this->cashAccountId($tenant->id, $outlet->id, $paidFrom), 0, $cost]], $now, $paidFrom === 'cash');
            }
            DB::table('asset_maintenance_records')->insert(['id' => $recordId, 'tenant_id' => $tenant->id, 'business_asset_id' => $asset->id, 'performed_at' => $data['performed_at'],                'description' => $data['description'], 'cost' => $cost, 'performed_by' => $data['performed_by'] ?? null, 'journal_entry_id' => $journalId,
                'created_by_user_id' => auth()->id(), 'created_at' => $now, 'updated_at' => $now]);
            if ($asset->maintenance_interval_days) {
                $next = Carbon::parse($data['performed_at'])->addDays($asset->maintenance_interval_days)->toDateString();
                if (! $asset->next_maintenance_due || $next > $asset->next_maintenance_due || $asset->next_maintenance_due <= $data['performed_at']) {
                    DB::table('business_assets')->where('id', $asset->id)->update(['next_maintenance_due' => $next, 'updated_at' => $now]);
                }
            }
        }, attempts: 3);

        return back()->with('success', $cost > 0 && $paidFrom !== 'none' ? 'Riwayat perawatan dicatat dan biayanya masuk pembukuan.' : 'Riwayat perawatan dicatat.');
    }

    public function dispose(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500'], 'type' => ['nullable', 'in:sold,broken,lost,donated'], 'disposed_at' => ['nullable', 'date', 'before_or_equal:today'],
            'proceeds' => ['nullable', 'numeric', 'min:0', 'max:99999999999999'], 'proceeds_to' => ['nullable', 'in:cash,bank_transfer']]);
        $proceeds = round((float) ($data['proceeds'] ?? 0), 2);
        $type = $data['type'] ?? null;
        if ($proceeds > 0 && $type !== 'sold') {
            throw ValidationException::withMessages(['proceeds' => 'Hasil penjualan hanya diisi untuk aset yang dijual.']);
        }
        DB::transaction(function () use ($tenant, $outlet, $id, $data, $proceeds, $type) {
            $now = now($tenant->timezone);
            $asset = DB::table('business_assets')->where('tenant_id', $tenant->id)->where('id', $id)->lockForUpdate()->first();
            abort_unless($asset && ! in_array($asset->status, ['disposed', 'deleted'], true), 422, 'Aset ini sudah dilepas.');
            $date = $data['disposed_at'] ?? $now->toDateString();
            if ($date < $asset->purchase_date) {
                throw ValidationException::withMessages(['disposed_at' => 'Tanggal pelepasan tidak boleh sebelum tanggal beli.']);
            }
            $journalId = null;
            $cost = round((float) $asset->purchase_cost, 2);
            if ($asset->acquisition_journal_entry_id && $cost > 0) {
                $journalId = $this->postDisposal($tenant, $outlet, $asset, $date, $type, $proceeds, $data['proceeds_to'] ?? 'bank_transfer', $now);
            } elseif ($proceeds > 0) {
                throw ValidationException::withMessages(['proceeds' => 'Posting jurnal perolehan aset dulu sebelum mencatat hasil penjualan.']);
            }
            DB::table('business_assets')->where('id', $asset->id)->update(['status' => 'disposed', 'disposed_at' => $date, 'disposal_reason' => $data['reason'], 'disposal_type' => $type, 'disposal_proceeds' => $proceeds,
                'disposal_journal_entry_id' => $journalId, 'next_maintenance_due' => null, 'updated_at' => $now]);
        }, attempts: 3);

        return back()->with('success', 'Aset dilepas.'.(DB::table('business_assets')->where('id', $id)->value('disposal_journal_entry_id') ? ' Jurnal laba/rugi pelepasan sudah diposting.' : ''));
    }

    /**
     * Jurnal pelepasan: Dr Akumulasi Penyusutan, Dr Kas/Bank (hasil jual), Dr Rugi atau Cr Laba pelepasan, Cr Aset Tetap.
     * Penyusutan sampai bulan pelepasan harus sudah diposting agar nilai buku di jurnal benar.
     */
    private function postDisposal(object $tenant, object $outlet, object $asset, string $date, ?string $type, float $proceeds, string $proceedsTo, $now): string
    {
        $purchaseMonth = Carbon::parse($asset->purchase_date, $tenant->timezone)->startOfMonth();
        $disposalMonth = Carbon::parse($date, $tenant->timezone)->startOfMonth();
        $depreciable = round(max(0.0, (float) $asset->purchase_cost - (float) $asset->salvage_value), 2);
        $entries = DB::table('asset_depreciation_entries')->where('business_asset_id', $asset->id);
        if ((clone $entries)->where('period', '>', $disposalMonth->format('Y-m'))->exists()) {
            throw ValidationException::withMessages(['disposed_at' => 'Penyusutan sudah diposting setelah tanggal itu. Pilih tanggal pelepasan yang lebih akhir.']);
        }
        $lastRequired = $purchaseMonth->copy()->addMonths((int) $asset->useful_life_months)->min($disposalMonth);
        $accumulatedSoFar = round((float) (clone $entries)->sum('amount'), 2);
        $lastPosted = (clone $entries)->max('period');
        if ($depreciable > 0 && $purchaseMonth->lt($disposalMonth) && $accumulatedSoFar < $depreciable - 0.01 && ($lastPosted === null || $lastPosted < $lastRequired->format('Y-m'))) {
            throw ValidationException::withMessages(['disposed_at' => 'Posting penyusutan sampai bulan '.$lastRequired->format('Y-m').' dulu dari halaman daftar aset, lalu lepas asetnya.']);
        }
        AccountingPeriod::assertOpen($tenant->id, $date);
        $cost = round((float) $asset->purchase_cost, 2);
        $accumulated = round((float) (clone $entries)->sum('amount'), 2);
        $book = round($cost - $accumulated, 2);
        $lines = [];
        $lines[] = [$this->systemAccount($tenant->id, '1590', 'Akumulasi Penyusutan', 'asset', 'credit', $now)->id, $accumulated, 0];
        if ($proceeds > 0) {
            $lines[] = [$this->cashAccountId($tenant->id, $outlet->id, $proceedsTo), $proceeds, 0];
        }
        $difference = round($proceeds - $book, 2);
        if ($difference < 0) {
            $lines[] = [$this->systemAccount($tenant->id, '6085', 'Rugi Pelepasan Aset', 'expense', 'debit', $now)->id, -$difference, 0];
        } elseif ($difference > 0) {
            $lines[] = [$this->systemAccount($tenant->id, '4050', 'Laba Pelepasan Aset', 'revenue', 'credit', $now)->id, 0, $difference];
        }
        $lines[] = [$this->systemAccount($tenant->id, '1500', 'Aset Tetap', 'asset', 'debit', $now)->id, 0, $cost];

        return $this->postJournal($tenant, $outlet, 'DSP-'.$asset->code, $date, 'Pelepasan aset '.$asset->name.' ('.(['sold' => 'dijual', 'broken' => 'rusak', 'lost' => 'hilang', 'donated' => 'dihibahkan'][$type ?? ''] ?? 'dilepas').')', 'asset_disposal', $asset->id, 'asset-disposal:'.$asset->id, $lines, $now, $proceeds > 0 && $proceedsTo === 'cash');
    }

    /** @param  list<array{0: string, 1: float, 2: float}>  $lines  [account_id, debit, credit] */
    private function postJournal(object $tenant, object $outlet, string $number, string $date, string $description, string $sourceType, string $sourceId, string $key, array $lines, $now, bool $linkOpenShift): string
    {
        $entryId = (string) Str::uuid();
        $shift = $linkOpenShift ? DB::table('cash_shifts')->where('tenant_id', $tenant->id)->where('outlet_id', $outlet->id)->where('cashier_user_id', auth()->id())->where('status', 'open')->first() : null;
        DB::table('journal_entries')->insert(['id' => $entryId, 'tenant_id' => $tenant->id, 'outlet_id' => $outlet->id, 'entry_number' => $number, 'entry_date' => $date, 'status' => 'posted', 'description' => $description,
            'source_type' => $sourceType, 'source_id' => $sourceId, 'idempotency_key' => $key, 'cash_shift_id' => $shift?->id, 'posted_at' => $now, 'posted_by_user_id' => auth()->id(), 'created_by_user_id' => auth()->id(), 'created_at' => $now, 'updated_at' => $now]);
        foreach ($lines as [$accountId, $debit, $credit]) {
            DB::table('journal_lines')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'journal_entry_id' => $entryId, 'account_id' => $accountId, 'description' => $description, 'debit' => $debit, 'credit' => $credit, 'created_at' => $now, 'updated_at' => $now]);
        }

        return $entryId;
    }

    private function cashAccountId(string $tenantId, string $outletId, string $funding): string
    {
        $account = DB::table('cash_accounts')->where('tenant_id', $tenantId)->where('outlet_id', $outletId)->where('type', $funding === 'cash' ? 'cash' : 'bank')->where('is_active', true)->first();
        if (! $account || ! $account->chart_account_id) {
            throw ValidationException::withMessages(['paid_from' => 'Akun kas atau bank belum disiapkan.']);
        }

        return (string) $account->chart_account_id;
    }

    /**     * Umur dan nilai buku garis lurus dihitung saat ditampilkan; belum ada jurnal penyusutan.     */
    private function present(object $asset, Carbon $today): object
    {
        $purchased = Carbon::parse($asset->purchase_date, $today->timezone)->startOfDay();
        $end = $asset->disposed_at ? Carbon::parse($asset->disposed_at, $today->timezone)->startOfDay() : $today;
        $months = max(0, (int) $purchased->diffInMonths($end));
        $depreciable = max(0.0, (float) $asset->purchase_cost - (float) $asset->salvage_value);
        $ratio = min(1.0, $months / max(1, (int) $asset->useful_life_months));
        $asset->age_months = $months;
        $asset->age_label = intdiv($months, 12) > 0 ? intdiv($months, 12).' th '.($months % 12).' bln' : $months.' bln';
        $estimatedAccumulated = round($depreciable * $ratio, 2);
        if (($asset->depreciation_method ?? 'straight_line') === 'declining_balance') {
            $estimatedAccumulated = 0.0;
            for ($month = 0; $month < min($months, 1200); $month++) {
                $estimatedAccumulated += AssetDepreciation::monthly('declining_balance', (float) $asset->purchase_cost, (float) $asset->salvage_value, (int) $asset->useful_life_months, $estimatedAccumulated);
            }
            $estimatedAccumulated = round($estimatedAccumulated, 2);
        }
        $asset->book_value = round((float) $asset->purchase_cost - $estimatedAccumulated, 2);
        $asset->accumulated = $estimatedAccumulated;
        $asset->life_used_percent = (int) round($ratio * 100);
        $total = (float) ($asset->maintenance_total ?? 0);
        $asset->replace_hint = $asset->status !== 'disposed' && (float) $asset->purchase_cost > 0 && $total >= (float) $asset->purchase_cost * 0.7;
        $asset->frequent_repairs = $asset->status !== 'disposed' && (int) ($asset->recent_repairs ?? 0) >= 3;
        $asset->reminders = [];
        foreach (['warranty_until' => ['Garansi pemasok habis', 30], 'vehicle_tax_due' => ['Pajak kendaraan', 30], 'vehicle_permit_due' => ['STNK/KIR', 30]] as $column => [$label, $window]) {
            if ($asset->status === 'disposed' || ! $asset->{$column}) {
                continue;
            }
            $due = Carbon::parse($asset->{$column}, $today->timezone)->startOfDay();
            if ($due->lte($today->copy()->addDays($window))) {
                $asset->reminders[] = ['label' => $label, 'date' => $due->toDateString(), 'state' => $due->lt($today) ? 'overdue' : 'soon'];
            }
        }
        $asset->maintenance_state = 'ok';
        if ($asset->status !== 'disposed' && $asset->next_maintenance_due) {
            $due = Carbon::parse($asset->next_maintenance_due, $today->timezone)->startOfDay();
            $asset->maintenance_state = $due->lt($today) ? 'overdue' : ($due->lte($today->copy()->addDays(14)) ? 'soon' : 'ok');
        }

        return $asset;
    }

    /** Bangunan hanya boleh garis lurus (PMK 72 Tahun 2023). */
    private function assertDepreciationChoice(array $data): void
    {
        $method = $data['depreciation_method'] ?? 'straight_line';
        $group = ! empty($data['fiscal_group']) ? DB::table('asset_fiscal_groups')->where('code', $data['fiscal_group'])->first() : null;
        if ($method === 'declining_balance' && (($data['category'] ?? '') === 'building' || ($group && $group->is_building))) {
            throw ValidationException::withMessages(['depreciation_method' => 'Bangunan hanya boleh memakai garis lurus.']);
        }
    }

    public function saveSettings(Request $request): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $data = $request->validate(['capitalization_threshold' => ['required_without:mode', 'nullable', 'numeric', 'min:0', 'max:99999999999'], 'mode' => ['nullable', 'in:simple,accountant']]);
        if (isset($data['capitalization_threshold'])) {
            AssetRegistry::setCapitalizationThreshold($tenant->id, (float) $data['capitalization_threshold']);
        }
        if (isset($data['mode'])) {
            AssetRegistry::setMode($tenant->id, $data['mode']);
        }

        return back()->with('success', 'Pengaturan aset disimpan.');
    }

    /**
     * Total biaya perawatan dan jumlah servis berbiaya 180 hari terakhir per aset.
     *
     * @return array<string, array{total: float, recent: int}>
     */
    private function maintenanceStats(string $tenantId, Carbon $today, ?string $assetId = null): array
    {
        $since = $today->copy()->subDays(180)->toDateString();
        $rows = DB::table('asset_maintenance_records')->where('tenant_id', $tenantId)->when($assetId !== null, fn ($query) => $query->where('business_asset_id', $assetId))
            ->groupBy('business_asset_id')->selectRaw('business_asset_id, SUM(cost) as total, SUM(CASE WHEN performed_at >= ? AND cost > 0 THEN 1 ELSE 0 END) as recent', [$since])->get();

        return $rows->mapWithKeys(fn ($row) => [$row->business_asset_id => ['total' => (float) $row->total, 'recent' => (int) $row->recent]])->all();
    }

    private function systemAccount(string $tenantId, string $code, string $name, string $type, string $normal, $now): object
    {
        return AssetRegistry::account($tenantId, $code, $name, $type, $normal, $now);
    }

    private function nextCode(string $tenantId): string
    {
        return AssetRegistry::nextCode($tenantId);
    }
}
