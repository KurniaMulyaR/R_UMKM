<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Pembuatan aset di daftar aset dari modul lain (pembelian/PO), kode aset, akun sistem, dan batas kapitalisasi.
 */
class AssetRegistry
{
    public static function nextCode(string $tenantId): string
    {
        $next = (int) DB::table('business_assets')->where('tenant_id', $tenantId)->count() + 1;
        do {
            $code = 'AST-'.str_pad((string) $next++, 4, '0', STR_PAD_LEFT);
        } while (DB::table('business_assets')->where('tenant_id', $tenantId)->where('code', $code)->exists());

        return $code;
    }

    public static function account(string $tenantId, string $code, string $name, string $type, string $normal, $now): object
    {
        $account = DB::table('chart_of_accounts')->where('tenant_id', $tenantId)->where('code', $code)->first();
        if ($account) {
            return $account;
        }
        DB::table('chart_of_accounts')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'code' => $code, 'name' => $name, 'account_type' => $type,
            'normal_balance' => $normal, 'is_system' => true, 'allow_manual_posting' => false, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);

        return DB::table('chart_of_accounts')->where('tenant_id', $tenantId)->where('code', $code)->first();
    }

    /** Barang di bawah nilai ini langsung jadi biaya, bukan aset. 0 berarti tidak ada batas; angka bawaan ditentukan akuntan. */
    public static function capitalizationThreshold(string $tenantId): float
    {
        $settings = json_decode((string) DB::table('tenants')->where('id', $tenantId)->value('settings'), true) ?: [];

        return max(0.0, (float) ($settings['asset_capitalization_threshold'] ?? 0));
    }

    public static function setCapitalizationThreshold(string $tenantId, float $amount): void
    {
        $settings = json_decode((string) DB::table('tenants')->where('id', $tenantId)->value('settings'), true) ?: [];
        $settings['asset_capitalization_threshold'] = max(0.0, $amount);
        DB::table('tenants')->where('id', $tenantId)->update(['settings' => json_encode($settings), 'updated_at' => now()]);
    }

    /** Mode Sederhana menyembunyikan istilah akuntansi (penyusutan, kelompok fiskal); Mode Akuntan menampilkan semuanya. */
    public static function mode(string $tenantId): string
    {
        $settings = json_decode((string) DB::table('tenants')->where('id', $tenantId)->value('settings'), true) ?: [];

        return ($settings['asset_mode'] ?? 'simple') === 'accountant' ? 'accountant' : 'simple';
    }

    public static function setMode(string $tenantId, string $mode): void
    {
        $settings = json_decode((string) DB::table('tenants')->where('id', $tenantId)->value('settings'), true) ?: [];
        $settings['asset_mode'] = $mode === 'accountant' ? 'accountant' : 'simple';
        DB::table('tenants')->where('id', $tenantId)->update(['settings' => json_encode($settings), 'updated_at' => now()]);
    }

    /**
     * Buat satu aset dari pembelian. Jurnal perolehan dikaitkan oleh pemanggil (jurnal penerimaan barang).
     *
     * @param  array{name: string, category: string, purchase_date: string, purchase_cost: float, useful_life_months: int, supplier_id?: ?string}  $asset
     */
    public static function create(object $tenant, ?string $outletId, array $asset, $now): string
    {
        $id = (string) Str::uuid();
        DB::table('business_assets')->insert(['id' => $id, 'tenant_id' => $tenant->id, 'outlet_id' => $outletId, 'supplier_id' => $asset['supplier_id'] ?? null, 'code' => self::nextCode($tenant->id), 'name' => $asset['name'], 'category' => $asset['category'],
            'purchase_date' => $asset['purchase_date'], 'purchase_cost' => $asset['purchase_cost'], 'useful_life_months' => $asset['useful_life_months'], 'salvage_value' => 0, 'status' => 'active',
            'created_by_user_id' => auth()->id(), 'created_at' => $now, 'updated_at' => $now]);

        return $id;
    }
}
