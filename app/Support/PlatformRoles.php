<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Peran panel master. Izin per area: 'r' baca, 'w' tulis. Peran kosong pada admin lama dianggap Super Admin.
 */
class PlatformRoles
{
    public const ROLES = [
        'super_admin' => 'Super Admin', 'support' => 'Dukungan', 'finance' => 'Keuangan', 'analyst' => 'Analis', 'readonly' => 'Read-only',
    ];

    public const AREAS = [
        'analytics' => 'Grafik agregat', 'health' => 'Kesehatan toko', 'tenants' => 'Daftar toko', 'plans' => 'Paket dan langganan', 'tenants_manage' => 'Tangguhkan toko',
        'flags' => 'Fitur dan pengumuman toko', 'logs' => 'Log audit dan aktivitas', 'security' => 'Log keamanan', 'tickets' => 'Tiket dukungan', 'community' => 'Moderasi komunitas',
        'spotlight' => 'Sorotan UMKM', 'privacy' => 'Data pribadi (PDP)', 'impersonate' => 'Masuk sebagai toko', 'staff' => 'Tim panel dan peran',
    ];

    /** @var array<string, array<string, string>> */
    private const MATRIX = [
        'support' => ['tenants' => 'r', 'impersonate' => 'rw', 'tickets' => 'rw', 'community' => 'rw', 'flags' => 'r', 'health' => 'r'],
        'finance' => ['tenants' => 'r', 'plans' => 'rw', 'analytics' => 'r', 'health' => 'r'],
        'analyst' => ['analytics' => 'r'],
    ];

    public static function roleOf(object $user): string
    {
        return isset(self::ROLES[$user->platform_role ?? '']) ? $user->platform_role : 'super_admin';
    }

    public static function allows(string $role, string $area, bool $write): bool
    {
        if ($role === 'super_admin') {
            return true;
        }
        if ($role === 'readonly') {
            return ! $write && $area !== 'staff';
        }
        $grant = self::MATRIX[$role][$area] ?? '';

        return $write ? str_contains($grant, 'w') : $grant !== '';
    }

    /** Area dari nama route panel; null bila tidak dikenal (ditolak kecuali Super Admin). */
    public static function areaFor(?string $routeName): ?string
    {
        return match (true) {
            $routeName === null => null,
            in_array($routeName, ['platform.tenants.plan', 'platform.tenants.quota'], true) => 'plans',
            in_array($routeName, ['platform.tenants.suspend', 'platform.tenants.activate', 'platform.tenants.export', 'platform.tenants.deletion', 'platform.tenants.deletion.cancel'], true) => 'tenants_manage',
            str_starts_with($routeName, 'platform.privacy') => 'privacy',
            str_starts_with($routeName, 'platform.impersonate') => 'impersonate',
            str_starts_with($routeName, 'platform.payroll') => 'plans',
            str_starts_with($routeName, 'platform.flags') || str_starts_with($routeName, 'platform.notices') => 'flags',
            str_starts_with($routeName, 'platform.tenants') => 'tenants',
            $routeName === 'platform.dashboard' || str_starts_with($routeName, 'platform.analytics') => 'analytics',
            str_starts_with($routeName, 'platform.health') || str_starts_with($routeName, 'platform.alerts') => 'health',
            $routeName === 'platform.logs' || str_starts_with($routeName, 'platform.activity') => 'logs',
            str_starts_with($routeName, 'platform.security') => 'security',
            str_starts_with($routeName, 'platform.tickets') => 'tickets',
            str_starts_with($routeName, 'platform.community') => 'community',
            str_starts_with($routeName, 'platform.spotlight') => 'spotlight',
            str_starts_with($routeName, 'platform.staff') => 'staff',
            default => null,
        };
    }

    public static function currentRole(): string
    {
        $user = auth()->user() ? DB::table('users')->where('id', auth()->id())->first(['platform_role']) : null;

        return $user ? self::roleOf($user) : 'readonly';
    }
}
