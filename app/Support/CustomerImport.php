<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CustomerImport
{
    public const COLUMNS = ['nama', 'hp', 'email', 'alamat', 'bank', 'rekening'];

    public const ALIASES = ['name' => 'nama', 'nama_pelanggan' => 'nama', 'nama_anggota' => 'nama', 'phone' => 'hp', 'telepon' => 'hp', 'no_hp' => 'hp', 'nomor_hp' => 'hp', 'address' => 'alamat',
        'nama_bank' => 'bank', 'bank_name' => 'bank', 'no_rekening' => 'rekening', 'nomor_rekening' => 'rekening', 'bank_account_number' => 'rekening'];

    /** @var array<string, string> */
    public const PREVIEW_COLUMNS = ['name' => 'Nama', 'phone' => 'HP', 'email' => 'Email', 'address' => 'Alamat', 'bank_name' => 'Bank', 'bank_account_number' => 'Rekening'];

    public static function template(): string
    {
        return "nama,hp,email,alamat,bank,rekening\nBudi Santoso,081234567890,budi@contoh.id,\"Jl. Mawar No. 5, Bekasi\",BCA,1234567890\n";
    }

    /**
     * @param  list<array{line: int, cells: array<string, string>}>  $rows
     * @return list<array{line: int, data: array<string, mixed>, errors: list<string>, notes: list<string>}>
     */
    public static function parse(object $tenant, array $header, array $rows): array
    {
        if (! in_array('nama', $header, true)) {
            throw ValidationException::withMessages(['file' => 'Kolom "nama" tidak ditemukan. Unduh templat untuk melihat judul kolom yang benar.']);
        }
        $taken = DB::table('customers')->where('tenant_id', $tenant->id)->whereNull('deleted_at')->whereNotNull('phone')->pluck('name', 'phone')->all();
        $result = [];
        foreach ($rows as $row) {
            $cells = $row['cells'];
            $errors = [];
            $name = trim($cells['nama'] ?? '');
            if ($name === '') {
                $errors[] = 'Nama wajib diisi.';
            } elseif (mb_strlen($name) > 160) {
                $errors[] = 'Nama maksimal 160 karakter.';
            }
            $phone = preg_replace('/[^\d+]/', '', (string) ($cells['hp'] ?? '')) ?? '';
            if ($phone !== '') {
                if (mb_strlen($phone) > 32 || mb_strlen($phone) < 6) {
                    $errors[] = 'Nomor HP "'.$cells['hp'].'" tidak valid.';
                } elseif (isset($taken[$phone])) {
                    $errors[] = 'Nomor HP '.$phone.' sudah dipakai '.($taken[$phone] ?: 'pelanggan lain').' atau muncul dua kali di file.';
                } else {
                    $taken[$phone] = $name;
                }
            }
            $email = trim($cells['email'] ?? '');
            if ($email !== '' && (! filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 190)) {
                $errors[] = 'Email "'.$email.'" tidak valid.';
            }
            foreach (['alamat' => 1000, 'bank' => 140, 'rekening' => 64] as $key => $max) {
                if (mb_strlen($cells[$key] ?? '') > $max) {
                    $errors[] = 'Kolom '.$key.' maksimal '.$max.' karakter.';
                }
            }
            $result[] = ['line' => $row['line'], 'errors' => $errors, 'notes' => [], 'data' => [
                'name' => $name, 'phone' => $phone, 'email' => $email, 'address' => trim($cells['alamat'] ?? ''), 'bank_name' => trim($cells['bank'] ?? ''), 'bank_account_number' => trim($cells['rekening'] ?? ''),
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
        $now = now();
        foreach ($rows as $row) {
            $data = $row['data'];
            if ($data['phone'] !== '' && DB::table('customers')->where('tenant_id', $tenant->id)->whereNull('deleted_at')->where('phone', $data['phone'])->exists()) {
                throw ValidationException::withMessages(['import' => 'Import dibatalkan: nomor HP '.$data['phone'].' baru saja dipakai pelanggan lain. Tidak ada data yang disimpan.']);
            }
            DB::table('customers')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'name' => $data['name'], 'phone' => $data['phone'] ?: null, 'email' => $data['email'] ?: null,
                'address' => $data['address'] ?: null, 'bank_name' => $data['bank_name'] ?: null, 'bank_account_number' => $data['bank_account_number'] ?: null, 'is_active' => true,
                'created_at' => $now, 'updated_at' => $now]);
        }

        return ['created' => count($rows)];
    }
}
