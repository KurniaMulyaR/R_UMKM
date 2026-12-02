<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * Persetujuan diskon manual dengan PIN owner/manager. Pengaturan di tenants.settings['discount_pin']:
 * enabled (bool) dan limit_percent (diskon manual sampai persen ini dari belanja setelah promo tidak perlu PIN; 0 = semua diskon manual perlu PIN).
 */
class DiscountApproval
{
    public const APPROVER_ROLES = ['owner', 'manager'];

    /**
     * @return array{enabled: bool, limit_percent: float}
     */
    public static function settings(object $tenant): array
    {
        $all = json_decode((string) ($tenant->settings ?? ''), true) ?: [];
        $config = is_array($all['discount_pin'] ?? null) ? $all['discount_pin'] : [];

        return ['enabled' => (bool) ($config['enabled'] ?? false), 'limit_percent' => min(100.0, max(0.0, (float) ($config['limit_percent'] ?? 0)))];
    }

    public static function requiresApproval(object $tenant, ?string $roleKey, float $manualDiscount, float $base): bool
    {
        $settings = self::settings($tenant);
        if (! $settings['enabled'] || $manualDiscount <= 0 || in_array($roleKey, self::APPROVER_ROLES, true)) {
            return false;
        }

        return $manualDiscount > round($base * $settings['limit_percent'] / 100, 2) + 0.004;
    }

    /**
     * Cari owner/manager aktif yang PIN-nya cocok. Percobaan salah dibatasi per usaha dan kasir.
     */
    public static function verifyPin(object $tenant, string $pin): ?string
    {
        $key = 'discount-pin:'.$tenant->id.':'.(auth()->id() ?? 'guest');
        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages(['approval_pin' => 'Terlalu banyak PIN salah. Coba lagi beberapa menit lagi.']);
        }
        $approvers = DB::table('tenant_user')->join('users', 'users.id', '=', 'tenant_user.user_id')
            ->join('tenant_user_roles', 'tenant_user_roles.tenant_user_id', '=', 'tenant_user.id')->join('roles', 'roles.id', '=', 'tenant_user_roles.role_id')
            ->where('tenant_user.tenant_id', $tenant->id)->where('tenant_user.status', 'active')->whereIn('roles.key', self::APPROVER_ROLES)->whereNotNull('users.discount_pin_hash')
            ->distinct()->get(['users.id', 'users.discount_pin_hash']);
        foreach ($approvers as $approver) {
            if (Hash::check($pin, $approver->discount_pin_hash)) {
                RateLimiter::clear($key);

                return $approver->id;
            }
        }
        RateLimiter::hit($key, 600);

        return null;
    }

    /**
     * Pastikan diskon manual boleh dipakai. Mengembalikan id penyetuju bila PIN dipakai.
     *
     * @param  array<string, mixed>  $data
     */
    public static function assertApproved(object $tenant, array $data, float $manualDiscount, float $base): ?string
    {
        $preApproved = $data['discount_approved_by'] ?? null;
        if ($preApproved) {
            return (string) $preApproved;
        }
        $role = request()->attributes->get('role_key');
        if (! self::requiresApproval($tenant, is_string($role) ? $role : null, $manualDiscount, $base)) {
            return null;
        }
        $pin = trim((string) ($data['approval_pin'] ?? ''));
        if ($pin === '') {
            throw ValidationException::withMessages(['approval_pin' => 'Diskon ini perlu PIN persetujuan manager.']);
        }
        $approver = self::verifyPin($tenant, $pin);
        if (! $approver) {
            throw ValidationException::withMessages(['approval_pin' => 'PIN persetujuan salah.']);
        }

        return $approver;
    }
}
