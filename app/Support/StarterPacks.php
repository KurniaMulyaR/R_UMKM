<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Starter packs per business type: units, product categories, extra expense accounts, a document footer
 * and WhatsApp quick replies. Applying a pack only ever adds what is missing and never overwrites the owner's data.
 */
class StarterPacks
{
    /** Expense accounts added by packs live in this range so they never clash with the fixed categories (6010-6090). */
    public const EXPENSE_CODE_MIN = 6100;

    public const EXPENSE_CODE_MAX = 6189;

    /**
     * @return array<string, array{label: string, summary: string, units: array<int, array{0: string, 1: string, 2: int}>, categories: array<int, string>, expense_accounts: array<string, string>, document_footer: ?string, quick_replies: array<string, string>, modules: array<int, string>}>
     */
    public static function all(): array
    {
        $common = [
            'Sapaan' => 'Halo {nama}, terima kasih sudah menghubungi {toko}. Ada yang bisa kami bantu?',
            'Cara bayar' => 'Pembayaran bisa tunai, transfer bank, atau QRIS. Nominal pastinya kami kabari setelah pesanan dikonfirmasi.',
        ];

        return [
            'grocery' => [
                'label' => 'Warung, kelontong & koperasi',
                'summary' => 'Satuan dus/kg/liter, kategori sembako, dan akun biaya angkut serta keamanan.',
                'units' => [['Dus', 'dus', 0], ['Lusin', 'lsn', 0], ['Bal', 'bal', 0], ['Pak', 'pak', 0], ['Botol', 'btl', 0], ['Sachet', 'sct', 0], ['Kilogram', 'kg', 3], ['Gram', 'g', 0], ['Liter', 'L', 2]],
                'categories' => ['Sembako', 'Minuman', 'Makanan Ringan', 'Rokok', 'Bumbu Dapur', 'Susu & Bayi', 'Sabun & Kebersihan', 'Peralatan Rumah Tangga', 'Gas & Galon', 'Pulsa & Token'],
                'expense_accounts' => ['6110' => 'Ongkos angkut belanja', '6120' => 'Retribusi & keamanan lingkungan'],
                'document_footer' => 'Barang yang sudah dibeli tidak dapat dikembalikan kecuali ada kesepakatan. Terima kasih sudah berbelanja.',
                'quick_replies' => $common + ['Pesan antar' => 'Pesanan Kakak kami siapkan dulu ya. Mohon kirim alamat lengkap untuk pengantaran.', 'Cek stok' => 'Kami cek stoknya dulu ya, Kak. Mohon tunggu sebentar.'],
                'modules' => ['Kasbon pelanggan dan batas kredit', 'Harga grosir dan satuan ganda (dus/pcs)', 'Tanggal kedaluwarsa untuk makanan dan minuman'],
            ],
            'food' => [
                'label' => 'Makanan & minuman (FnB)',
                'summary' => 'Satuan porsi/gelas, kategori menu, dan akun biaya gas serta komisi aplikasi.',
                'units' => [['Porsi', 'porsi', 0], ['Gelas', 'gls', 0], ['Cup', 'cup', 0], ['Bungkus', 'bks', 0], ['Kilogram', 'kg', 3], ['Gram', 'g', 0], ['Liter', 'L', 2], ['Mililiter', 'ml', 0]],
                'categories' => ['Makanan Utama', 'Minuman', 'Camilan', 'Paket Hemat', 'Tambahan & Topping', 'Bahan Baku', 'Kemasan'],
                'expense_accounts' => ['6110' => 'Gas & bahan bakar masak', '6120' => 'Komisi aplikasi pesan-antar', '6130' => 'Kebersihan & sanitasi'],
                'document_footer' => 'Terima kasih sudah memesan. Silakan datang kembali!',
                'quick_replies' => $common + ['Pesan menu' => 'Silakan kirim menu dan jumlah yang dipesan, serta apakah makan di tempat atau dibawa pulang.', 'Pesanan diproses' => 'Pesanan Kakak sedang kami siapkan. Kami kabari kalau sudah siap diambil atau diantar.'],
                'modules' => ['Menu dengan varian dan tambahan', 'Catatan pesanan dan makan di tempat/bawa pulang', 'Stok bahan baku'],
            ],
            'electronics' => [
                'label' => 'Elektronik & alat rumah tangga',
                'summary' => 'Satuan unit/set, kategori elektronik, akun biaya servis garansi, dan teks garansi di nota.',
                'units' => [['Unit', 'unit', 0], ['Set', 'set', 0], ['Meter', 'm', 2], ['Dus', 'dus', 0]],
                'categories' => ['Televisi & Audio', 'Kulkas & Mesin Cuci', 'AC & Kipas Angin', 'Peralatan Dapur Listrik', 'Lampu & Kelistrikan', 'Kabel & Aksesori', 'Jasa Servis & Pemasangan'],
                'expense_accounts' => ['6110' => 'Ongkos kirim & pemasangan', '6120' => 'Biaya klaim garansi & servis'],
                'document_footer' => 'Simpan nota ini sebagai bukti garansi. Garansi tidak berlaku bila segel rusak atau kerusakan akibat kelalaian pemakaian.',
                'quick_replies' => $common + ['Garansi' => 'Garansi produk sesuai kartu garansi dan nota. Mohon simpan nota dan bawa kartu garansi saat klaim.', 'Cicilan' => 'Kami melayani pembelian cicilan. Kirim nama barang yang diminati, nanti kami hitungkan simulasinya.'],
                'modules' => ['Nomor seri/IMEI dan masa garansi per produk', 'Cicilan syariah untuk barang harga tinggi', 'Penawaran harga'],
            ],
            'phone' => [
                'label' => 'Toko HP & aksesori',
                'summary' => 'Kategori smartphone, aksesori, pulsa, dan servis, plus teks garansi dan IMEI di nota.',
                'units' => [['Unit', 'unit', 0], ['Voucher', 'vcr', 0]],
                'categories' => ['Smartphone Baru', 'HP Bekas', 'Casing & Pelindung', 'Charger & Kabel', 'Earphone & Speaker', 'Tempered Glass', 'Pulsa & Paket Data', 'Voucher Game', 'Servis HP'],
                'expense_accounts' => ['6110' => 'Sparepart & biaya servis garansi', '6120' => 'Komisi & referral'],
                'document_footer' => 'Nomor IMEI tercatat di nota ini. Garansi tidak berlaku bila segel rusak, terkena air, atau terbentur keras.',
                'quick_replies' => $common + ['Garansi & IMEI' => 'Nomor IMEI HP tercatat di nota. Garansi mengikuti kartu garansi; mohon bawa HP dan nota saat klaim.', 'Tukar tambah' => 'Untuk tukar tambah, silakan bawa HP lama ke toko agar kami cek kondisinya dulu.'],
                'modules' => ['Nomor seri/IMEI dan masa garansi per produk', 'Cicilan syariah', 'Produk jasa tanpa stok (pulsa, servis)'],
            ],
            'building' => [
                'label' => 'Toko bangunan',
                'summary' => 'Satuan sak/batang/lembar/m3, kategori material, dan akun biaya bongkar muat serta sewa kendaraan.',
                'units' => [['Sak', 'sak', 0], ['Batang', 'btg', 0], ['Lembar', 'lbr', 0], ['Meter', 'm', 2], ['Meter persegi', 'm2', 2], ['Meter kubik', 'm3', 2], ['Kilogram', 'kg', 3], ['Dus', 'dus', 0], ['Kaleng', 'klg', 0], ['Roll', 'roll', 0], ['Rit', 'rit', 0]],
                'categories' => ['Semen & Perekat', 'Besi & Baja', 'Kayu & Triplek', 'Cat & Pelapis', 'Keramik & Lantai', 'Pipa & Sanitasi', 'Listrik', 'Atap & Plafon', 'Perkakas', 'Paku & Baut', 'Pasir & Batu'],
                'expense_accounts' => ['6110' => 'Bongkar muat & angkut', '6120' => 'Sewa kendaraan pengiriman'],
                'document_footer' => 'Mohon periksa jumlah dan kondisi barang sebelum meninggalkan toko. Barang yang sudah dipotong atau dicampur tidak dapat dikembalikan.',
                'quick_replies' => $common + ['Penawaran' => 'Kirim daftar kebutuhan material, nanti kami buatkan penawaran harga resmi.', 'Ongkir material' => 'Biaya kirim material dihitung dari jarak dan muatan. Mohon kirim alamat proyek dan daftar kebutuhannya.'],
                'modules' => ['Penawaran harga dan konversi ke penjualan', 'Piutang proyek dengan batas kredit', 'Sewa alat (scaffolding, molen)', 'Harga grosir dan satuan ganda'],
            ],
            'catering' => [
                'label' => 'Katering',
                'summary' => 'Satuan porsi/box/paket, kategori menu pesanan, dan akun biaya gas, tenaga lepas, serta antar.',
                'units' => [['Porsi', 'porsi', 0], ['Box', 'box', 0], ['Paket', 'paket', 0], ['Pax', 'pax', 0], ['Kilogram', 'kg', 3], ['Liter', 'L', 2]],
                'categories' => ['Nasi Box', 'Prasmanan', 'Tumpeng', 'Snack Box', 'Kue & Jajanan Pasar', 'Minuman', 'Sewa Perlengkapan', 'Bahan Baku'],
                'expense_accounts' => ['6110' => 'Gas & bahan bakar masak', '6120' => 'Sewa peralatan & tenaga lepas', '6130' => 'Transport pengantaran'],
                'document_footer' => 'Terima kasih atas kepercayaan Anda. Perubahan pesanan mohon dikabarkan sedini mungkin.',
                'quick_replies' => $common + ['Syarat pesan' => 'Untuk pesanan katering kami butuh: tanggal acara, jumlah porsi, pilihan menu, dan alamat pengantaran.', 'Uang muka' => 'Pesanan dikonfirmasi setelah uang muka dibayar. Besarannya kami infokan di penawaran.'],
                'modules' => ['Penawaran harga untuk pesanan acara', 'Piutang dan uang muka pelanggan', 'Stok bahan baku dan kedaluwarsa'],
            ],
            'workshop' => [
                'label' => 'Bengkel',
                'summary' => 'Kategori oli, sparepart, dan jasa servis, plus akun biaya perkakas dan limbah, dan teks garansi servis.',
                'units' => [['Liter', 'L', 2], ['Botol', 'btl', 0], ['Set', 'set', 0], ['Unit', 'unit', 0], ['Jam', 'jam', 1]],
                'categories' => ['Oli & Pelumas', 'Sparepart Mesin', 'Sparepart Kelistrikan', 'Ban & Velg', 'Aki', 'Aksesori', 'Jasa Servis', 'Jasa Ganti & Pasang'],
                'expense_accounts' => ['6110' => 'Perkakas & peralatan bengkel', '6120' => 'Limbah oli & kebersihan', '6130' => 'Komisi montir'],
                'document_footer' => 'Mohon periksa kendaraan sebelum meninggalkan bengkel. Simpan nota ini untuk klaim garansi servis.',
                'quick_replies' => $common + ['Estimasi servis' => 'Untuk estimasi biaya, mohon sebutkan jenis kendaraan, tahun, dan keluhannya ya.', 'Servis selesai' => 'Kendaraan Kakak sudah selesai diservis dan bisa diambil. Terima kasih sudah mempercayakan ke {toko}.'],
                'modules' => ['Produk jasa tanpa stok untuk tarif servis', 'Piutang pelanggan langganan', 'Penawaran estimasi biaya', 'Absensi dan lembur montir'],
            ],
            'other' => [
                'label' => 'Usaha lainnya & jasa',
                'summary' => 'Kategori dasar produk, jasa, dan paket, dengan satuan jam dan paket.',
                'units' => [['Jam', 'jam', 1], ['Paket', 'paket', 0], ['Kilogram', 'kg', 3]],
                'categories' => ['Produk', 'Jasa', 'Paket'],
                'expense_accounts' => [],
                'document_footer' => null,
                'quick_replies' => $common,
                'modules' => ['Produk jasa tanpa stok', 'Penawaran harga', 'Sewa alat bila usaha menyewakan barang'],
            ],
        ];
    }

    /** @return array<string, string> */
    public static function labels(): array
    {
        return array_map(fn (array $pack) => $pack['label'], self::all());
    }

    /**
     * What applying the pack would add for this business (nothing is written).
     *
     * @return array{units: array<int, string>, categories: array<int, string>, expense_accounts: array<string, string>, quick_replies: array<string, string>, document_footer: ?string}
     */
    public static function plan(string $tenantId, string $key): array
    {
        $pack = self::all()[$key] ?? throw new InvalidArgumentException('Paket awal tidak dikenal.');
        $unitNames = DB::table('units')->where('tenant_id', $tenantId)->get(['name', 'symbol']);
        $takenUnits = $unitNames->flatMap(fn ($unit) => [mb_strtolower($unit->name), mb_strtolower($unit->symbol)])->all();
        $takenCategories = DB::table('product_categories')->where('tenant_id', $tenantId)->pluck('name')->map(fn ($name) => mb_strtolower($name))->all();
        $takenCodes = DB::table('chart_of_accounts')->where('tenant_id', $tenantId)->pluck('code')->all();
        $takenReplies = DB::table('inbox_quick_replies')->where('tenant_id', $tenantId)->pluck('title')->map(fn ($title) => mb_strtolower($title))->all();
        $settings = json_decode((string) DB::table('tenants')->where('id', $tenantId)->value('settings'), true) ?: [];

        return [
            'units' => collect($pack['units'])->filter(fn (array $unit) => ! in_array(mb_strtolower($unit[0]), $takenUnits, true) && ! in_array(mb_strtolower($unit[1]), $takenUnits, true))->map(fn (array $unit) => $unit[0])->values()->all(),
            'categories' => collect($pack['categories'])->reject(fn (string $name) => in_array(mb_strtolower($name), $takenCategories, true))->values()->all(),
            'expense_accounts' => collect($pack['expense_accounts'])->reject(fn (string $name, string $code) => in_array($code, $takenCodes, true))->all(),
            'quick_replies' => collect($pack['quick_replies'])->reject(fn (string $body, string $title) => in_array(mb_strtolower($title), $takenReplies, true))->all(),
            'document_footer' => empty($settings['document_footer']) ? $pack['document_footer'] : null,
        ];
    }

    /**
     * Adds whatever the plan lists and records the pack as applied. Returns how many items of each kind were added.
     *
     * @return array<string, int>
     */
    public static function apply(string $tenantId, string $key): array
    {
        $pack = self::all()[$key] ?? throw new InvalidArgumentException('Paket awal tidak dikenal.');

        return DB::transaction(function () use ($tenantId, $key, $pack): array {
            $plan = self::plan($tenantId, $key);
            $now = now();

            foreach ($pack['units'] as [$name, $symbol, $precision]) {
                if (in_array($name, $plan['units'], true)) {
                    DB::table('units')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'name' => $name, 'symbol' => $symbol, 'precision' => $precision, 'created_at' => $now, 'updated_at' => $now]);
                }
            }
            $sortOrder = (int) DB::table('product_categories')->where('tenant_id', $tenantId)->max('sort_order');
            foreach ($plan['categories'] as $name) {
                DB::table('product_categories')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'name' => $name, 'sort_order' => ++$sortOrder, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
            }
            foreach ($plan['expense_accounts'] as $code => $name) {
                DB::table('chart_of_accounts')->insert([
                    'id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'code' => (string) $code, 'name' => $name, 'account_type' => 'expense', 'normal_balance' => 'debit',
                    'is_system' => true, 'allow_manual_posting' => false, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
            foreach ($plan['quick_replies'] as $title => $body) {
                DB::table('inbox_quick_replies')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'title' => $title, 'body' => $body, 'created_at' => $now, 'updated_at' => $now]);
            }

            $settings = json_decode((string) DB::table('tenants')->where('id', $tenantId)->value('settings'), true) ?: [];
            if ($plan['document_footer'] !== null) {
                $settings['document_footer'] = $plan['document_footer'];
            }
            $settings['starter_packs'][$key] = $now->toDateString();
            DB::table('tenants')->where('id', $tenantId)->update(['settings' => json_encode($settings), 'updated_at' => $now]);

            return [
                'units' => count($plan['units']), 'categories' => count($plan['categories']), 'expense_accounts' => count($plan['expense_accounts']),
                'quick_replies' => count($plan['quick_replies']), 'document_footer' => $plan['document_footer'] !== null ? 1 : 0,
            ];
        });
    }
}
