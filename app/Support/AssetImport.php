<?php

namespace App\Support;

use App\Http\Controllers\AssetController;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Impor daftar aset dari CSV (Excel/Google Sheets). Impor hanya mengisi daftar aset; jurnal perolehan tidak dibuat
 * karena aset lama biasanya sudah tercatat di pembukuan. Jurnal bisa dibuat per aset dari halaman aset.
 */
class AssetImport
{
    public const COLUMNS = ['nama', 'kategori', 'tanggal_beli', 'harga', 'umur_bulan', 'nilai_sisa', 'lokasi', 'serial', 'penanggung_jawab', 'kelompok_fiskal', 'metode', 'catatan'];

    public const ALIASES = ['name' => 'nama', 'nama_aset' => 'nama', 'category' => 'kategori', 'tanggal' => 'tanggal_beli', 'tgl_beli' => 'tanggal_beli', 'purchase_date' => 'tanggal_beli',
        'harga_beli' => 'harga', 'harga_perolehan' => 'harga', 'cost' => 'harga', 'umur' => 'umur_bulan', 'umur_pakai' => 'umur_bulan', 'umur_manfaat_bulan' => 'umur_bulan', 'salvage' => 'nilai_sisa',
        'location' => 'lokasi', 'serial_number' => 'serial', 'no_seri' => 'serial', 'nomor_seri' => 'serial', 'pj' => 'penanggung_jawab', 'karyawan' => 'penanggung_jawab',
        'fiscal_group' => 'kelompok_fiskal', 'kelompok' => 'kelompok_fiskal', 'method' => 'metode', 'metode_penyusutan' => 'metode', 'notes' => 'catatan', 'keterangan' => 'catatan'];

    /** @var array<string, string> */
    public const PREVIEW_COLUMNS = ['name' => 'Nama', 'category_label' => 'Kategori', 'purchase_date' => 'Tanggal beli', 'purchase_cost' => 'Harga', 'useful_life_months' => 'Umur (bln)', 'location' => 'Lokasi', 'responsible_name' => 'Penanggung jawab'];

    public static function template(): string
    {
        return "nama,kategori,tanggal_beli,harga,umur_bulan,nilai_sisa,lokasi,serial,penanggung_jawab,kelompok_fiskal,metode,catatan\nFreezer 2 Pintu,Peralatan,2025-03-10,6000000,60,0,Dapur,SN12345,,group1,garis lurus,\n";
    }

    /**
     * @param  list<array{line: int, cells: array<string, string>}>  $rows
     * @return list<array{line: int, data: array<string, mixed>, errors: list<string>, notes: list<string>}>
     */
    public static function parse(object $tenant, array $header, array $rows): array
    {
        foreach (['nama', 'tanggal_beli', 'harga', 'umur_bulan'] as $required) {
            if (! in_array($required, $header, true)) {
                throw ValidationException::withMessages(['file' => 'Kolom "'.$required.'" tidak ditemukan. Unduh templat untuk melihat judul kolom yang benar.']);
            }
        }
        $categories = [];
        foreach (AssetController::CATEGORIES as $key => $label) {
            $categories[mb_strtolower($key)] = $key;
            $categories[mb_strtolower($label)] = $key;
        }
        $groups = DB::table('asset_fiscal_groups')->get()->keyBy('code');
        $groupByName = $groups->mapWithKeys(fn ($group) => [mb_strtolower($group->name) => $group->code]);
        $employees = DB::table('employees')->where('tenant_id', $tenant->id)->where('status', 'active')->get(['id', 'name']);
        $threshold = AssetRegistry::capitalizationThreshold($tenant->id);
        $result = [];
        foreach ($rows as $row) {
            $cells = $row['cells'];
            $errors = [];
            $name = trim($cells['nama'] ?? '');
            if ($name === '' || mb_strlen($name) > 160) {
                $errors[] = $name === '' ? 'Nama wajib diisi.' : 'Nama maksimal 160 karakter.';
            }
            $categoryInput = mb_strtolower(trim($cells['kategori'] ?? ''));
            $category = $categoryInput === '' ? 'other' : ($categories[$categoryInput] ?? null);
            if ($category === null) {
                $errors[] = 'Kategori "'.$cells['kategori'].'" tidak dikenal. Pilihan: '.implode(', ', AssetController::CATEGORIES).'.';
            }
            $date = self::date($cells['tanggal_beli'] ?? '');
            if ($date === null) {
                $errors[] = 'Tanggal beli "'.($cells['tanggal_beli'] ?? '').'" tidak valid. Pakai format 2025-03-10 atau 10/03/2025.';
            } elseif ($date > Carbon::now($tenant->timezone)->toDateString()) {
                $errors[] = 'Tanggal beli tidak boleh di masa depan.';
            }
            $cost = CsvTable::number($cells['harga'] ?? '');
            if ($cost === null || $cost < 0) {
                $errors[] = 'Harga "'.($cells['harga'] ?? '').'" tidak valid.';
            } elseif ($threshold > 0 && $cost < $threshold) {
                $errors[] = 'Harga di bawah batas kapitalisasi (Rp '.number_format($threshold, 0, ',', '.').'); catat sebagai pengeluaran biasa.';
            }
            $life = CsvTable::number($cells['umur_bulan'] ?? '');
            if ($life === null || $life < 1 || $life > 600 || floor($life) !== $life) {
                $errors[] = 'Umur (bulan) harus bilangan bulat 1 sampai 600.';
            }
            $salvage = trim($cells['nilai_sisa'] ?? '') === '' ? 0.0 : CsvTable::number($cells['nilai_sisa']);
            if ($salvage === null || $salvage < 0 || ($cost !== null && $salvage > $cost)) {
                $errors[] = 'Nilai sisa tidak valid atau melebihi harga.';
            }
            $notes = [];
            $responsibleId = null;
            $responsibleName = trim($cells['penanggung_jawab'] ?? '');
            if ($responsibleName !== '') {
                $matches = $employees->filter(fn ($employee) => mb_strtolower($employee->name) === mb_strtolower($responsibleName));
                if ($matches->count() === 1) {
                    $responsibleId = $matches->first()->id;
                } else {
                    $notes[] = 'Penanggung jawab "'.$responsibleName.'" '.($matches->count() > 1 ? 'cocok dengan lebih dari satu karyawan' : 'tidak ditemukan').'; dikosongkan.';
                    $responsibleName = '';
                }
            }
            $groupInput = mb_strtolower(trim($cells['kelompok_fiskal'] ?? ''));
            $group = null;
            if ($groupInput !== '') {
                $group = $groups->has($groupInput) ? $groupInput : ($groupByName[$groupInput] ?? null);
                if ($group === null) {
                    $errors[] = 'Kelompok fiskal "'.$cells['kelompok_fiskal'].'" tidak dikenal (pakai group1, group2, group3, group4, atau building).';
                }
            }
            $methodInput = mb_strtolower(trim($cells['metode'] ?? ''));
            $method = in_array($methodInput, ['', 'garis lurus', 'garis_lurus', 'straight_line'], true) ? 'straight_line' : (in_array($methodInput, ['saldo menurun', 'saldo_menurun', 'declining_balance'], true) ? 'declining_balance' : null);
            if ($method === null) {
                $errors[] = 'Metode "'.$cells['metode'].'" tidak dikenal (garis lurus atau saldo menurun).';
            } elseif ($method === 'declining_balance' && ($category === 'building' || ($group !== null && $groups->get($group)?->is_building))) {
                $errors[] = 'Bangunan hanya boleh garis lurus.';
            }
            foreach (['lokasi' => 160, 'serial' => 128, 'catatan' => 2000] as $key => $max) {
                if (mb_strlen($cells[$key] ?? '') > $max) {
                    $errors[] = 'Kolom '.$key.' maksimal '.$max.' karakter.';
                }
            }
            $result[] = ['line' => $row['line'], 'errors' => $errors, 'notes' => $notes, 'data' => [
                'name' => $name, 'category' => $category, 'category_label' => $category ? AssetController::CATEGORIES[$category] : '', 'purchase_date' => $date ?? '', 'purchase_cost' => $cost, 'useful_life_months' => $life === null ? null : (int) $life,
                'salvage_value' => $salvage, 'location' => trim($cells['lokasi'] ?? ''), 'serial_number' => trim($cells['serial'] ?? ''), 'responsible_employee_id' => $responsibleId, 'responsible_name' => $responsibleName,
                'fiscal_group' => $group, 'depreciation_method' => $method ?? 'straight_line', 'notes' => trim($cells['catatan'] ?? ''),
            ]];
        }

        return $result;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array{created: int}
     */
    public static function commit(object $tenant, object $outlet, array $rows): array
    {
        $now = now($tenant->timezone);
        foreach ($rows as $row) {
            $data = $row['data'];
            DB::table('business_assets')->insert(['id' => (string) \Illuminate\Support\Str::uuid(), 'tenant_id' => $tenant->id, 'outlet_id' => $outlet->id, 'code' => AssetRegistry::nextCode($tenant->id),
                'name' => $data['name'], 'category' => $data['category'], 'serial_number' => $data['serial_number'] ?: null, 'location' => $data['location'] ?: null, 'responsible_employee_id' => $data['responsible_employee_id'],
                'fiscal_group' => $data['fiscal_group'], 'depreciation_method' => $data['depreciation_method'], 'purchase_date' => $data['purchase_date'], 'purchase_cost' => $data['purchase_cost'],
                'useful_life_months' => $data['useful_life_months'], 'salvage_value' => $data['salvage_value'] ?? 0, 'status' => 'active', 'notes' => $data['notes'] ?: null,
                'created_by_user_id' => auth()->id(), 'created_at' => $now, 'updated_at' => $now]);
        }

        return ['created' => count($rows)];
    }

    private static function date(string $value): ?string
    {
        $value = trim($value);
        foreach (['Y-m-d', 'd/m/Y', 'd-m-Y', 'd/m/y'] as $format) {
            $parsed = \DateTimeImmutable::createFromFormat('!'.$format, $value);
            if ($parsed !== false && $parsed->format($format) === $value) {
                return $parsed->format('Y-m-d');
            }
        }

        return null;
    }
}
