<?php

namespace App\Http\Controllers;

use Illuminate\View\View;

class FeatureHubController extends Controller
{
    public function __invoke(): View
    {
        $modules = [
            [
                'group' => 'Operasional inti',
                'features' => [
                    ['name' => 'Kasir & pembayaran', 'status' => 'Sebagian', 'summary' => 'POS, diskon, split tender, tunai, transfer, kasbon, QRIS manual, dan QRIS Xendit otomatis (kunci per usaha). Scanner barcode (keyboard wedge, otomatis fokus) dan struk thermal 58/80 mm lewat cetak peramban dengan opsi cetak otomatis sudah ada. Printer ESC/POS langsung dan uji QRIS Xendit dengan kunci asli belum dikonfirmasi.'],
                    ['name' => 'Katalog produk & barcode', 'status' => 'Sebagian', 'summary' => 'Tambah/edit produk, harga, barcode, kategori, dan arsip. Varian per produk (stok dan harga sendiri) dan satuan jual dengan konversi (dus, pak, dll) tersedia, termasuk di kasir. Barcode per satuan dan impor massal belum ada.'],
                    ['name' => 'Promo & harga lanjutan', 'status' => 'Sebagian', 'summary' => 'Diskon persen/nominal per produk, kategori, atau semua, harga bertingkat per jumlah, beli X gratis Y, paket (bundle) lintas produk, harga per kelompok pelanggan (diskon persen dan harga khusus), persetujuan diskon manual dengan PIN owner/manager, periode berlaku, boleh-digabung, peringatan di bawah HPP, otomatis di kasir dan struk. Belum ada: bundle dengan satuan jual berbeda dan harga kelompok per satuan konversi.'],
                    ['name' => 'Loyalitas & CRM', 'status' => 'Sebagian', 'summary' => 'Poin belanja, tier pelanggan, tukar poin di kasir, voucher (nominal/persen, kuota, masa berlaku), poin hangus otomatis, dan riwayat belanja per pelanggan. Segmentasi dan campaign WhatsApp belum ada (v1.3).'],
                    ['name' => 'Persediaan & stok', 'status' => 'Sebagian', 'summary' => 'Stok awal, mutasi penjualan/pembelian/retur, dan opname dengan persetujuan serta jurnal selisih. Transfer antar-outlet (kirim, terima dengan selisih, batal) dan kelola outlet tersedia. Penyesuaian massal belum ada.'],
                    ['name' => 'Anggota & piutang', 'status' => 'Sebagian', 'summary' => 'Data anggota dan pelunasan kasbon dasar tersedia. Umur piutang anggota tersedia. Reminder penagihan belum ada.'],
                    ['name' => 'Shift kasir', 'status' => 'Ada', 'summary' => 'Buka/tutup shift dan hitung selisih kas dasar.'],
                    ['name' => 'Transaksi, void & retur', 'status' => 'Ada', 'summary' => 'Riwayat transaksi, void dengan jurnal pembalik, dan retur penjualan sebagian/penuh (stok, kasbon, refund, shift).'],
                    ['name' => 'Dashboard & laporan', 'status' => 'Sebagian', 'summary' => 'Ringkasan omzet, transaksi, laba kotor (sudah dikurangi retur) dengan pilihan periode hari ini/7/30 hari/bulan ini, stok menipis, piutang, hutang supplier, dan nilai persediaan. Laporan periodik terjadwal dan ekspor PDF/Excel belum ada.'],
                    ['name' => 'Tenant, outlet & hak akses', 'status' => 'Sebagian', 'summary' => 'Pengaturan usaha, banyak outlet dengan akses per staf, kelola staf (ubah peran, nonaktifkan, reset sandi), dan matriks hak akses per peran. Peran masih tetap; izin granular yang bisa diatur sendiri belum ada.'],
                    ['name' => 'Audit & event transaksi', 'status' => 'Sebagian', 'summary' => 'Audit log untuk transaksi inti dengan penampil (filter aksi, pengguna, tanggal) khusus owner. Pemrosesan event outbox terjadwal belum ada.'],
                ],
            ],
            [
                'group' => 'Pembelian, dokumen & keuangan',
                'features' => [
                    ['name' => 'Supplier, PO & penerimaan barang', 'status' => 'Ada', 'summary' => 'Master supplier, pesanan pembelian dengan persetujuan, penerimaan sebagian, dan biaya rata-rata bergerak. Retur pembelian belum ada.'],
                    ['name' => 'Tagihan & pembayaran supplier', 'status' => 'Ada', 'summary' => 'Tagihan otomatis saat barang diterima, pembayaran bertahap, retur pembelian termasuk refund atas tagihan yang sudah dibayar, dan laporan umur hutang.'],
                    ['name' => 'Invoice, surat jalan & kwitansi', 'status' => 'Sebagian', 'summary' => 'Invoice, surat jalan, dan kwitansi (dengan terbilang) bernomor otomatis, siap cetak/PDF dari detail transaksi. Pengiriman WhatsApp/email dan template logo belum ada.'],
                    ['name' => 'Penawaran harga & nota retur', 'status' => 'Ada', 'summary' => 'Penawaran bernomor QUO dengan masa berlaku, status terkirim/diterima/ditolak, cetak A4, dan konversi ke penjualan kredit. Nota retur penjualan dan retur ke pemasok siap cetak. Kirim lewat WhatsApp/email belum ada.'],
                    ['name' => 'Pengeluaran & rekonsiliasi kas/bank', 'status' => 'Ada', 'summary' => 'Biaya operasional per kategori terhubung shift dan jurnal, plus rekonsiliasi kas/bank/QRIS terhadap saldo rekening.'],
                    ['name' => 'COA, jurnal & tutup periode', 'status' => 'Ada', 'summary' => 'COA sistem + akun sendiri, jurnal otomatis dan manual, import jurnal CSV, buku besar, tutup/buka periode dengan kunci posting.'],
                    ['name' => 'Batch & kedaluwarsa (FEFO)', 'status' => 'Sebagian', 'summary' => 'Batch dan tanggal kedaluwarsa dicatat saat penerimaan barang; kasir mengambil batch paling cepat kedaluwarsa lebih dulu dan memblokir batch yang sudah lewat (bisa diizinkan pemilik). Void, retur, transfer, dan opname ikut menjaga batch. Daftar akan kedaluwarsa 7/30/60 hari dan pembuangan dengan jurnal. Belum ada peringatan di dashboard, dan retur kit/resep belum mengembalikan batch komponen.'],
                    ['name' => 'Paket / kit & gudang', 'status' => 'Sebagian', 'summary' => 'Produk kit memotong stok komponen saat terjual (void ikut mengembalikan). Gudang adalah lokasi tanpa kasir yang menerima stok lewat transfer. Retur kit belum mengembalikan komponen.'],
                    ['name' => 'Paket awal per jenis usaha', 'status' => 'Sebagian', 'summary' => 'Paket satuan, kategori produk, akun biaya, balasan cepat, dan catatan kaki dokumen untuk warung, makanan, elektronik, toko HP, toko bangunan, katering, dan bengkel. Dipasang saat setup atau kapan saja dari Pengaturan; bersifat menambah dan tidak menimpa data yang sudah ada. Contoh produk dan template laporan per jenis usaha belum ada.'],
                    ['name' => 'Import & ekspor data', 'status' => 'Sebagian', 'summary' => 'Import produk (dengan stok awal dan jurnal pembukaan) dan pelanggan dari CSV dengan pratinjau, validasi per baris, dan persetujuan sebelum disimpan. Ekspor produk, pelanggan, penjualan, laba rugi, neraca, dan umur piutang/utang ke CSV. Format Excel (.xlsx) dan PDF belum ada. Portal pelanggan dan REST API belum ada.'],
                    ['name' => 'Portal pelanggan', 'status' => 'Sebagian', 'summary' => 'Tautan token per penjualan kasbon (berlaku 30 hari, bisa dicabut) yang dibuka pelanggan tanpa login: rincian tagihan, riwayat bayar, dan bayar sisa kasbon lewat QRIS Xendit toko. Pembayaran tercatat otomatis ke piutang dan jurnal tepat satu kali walau webhook terkirim dua kali; nominal melebihi sisa piutang atau periode terkunci masuk status tinjau manual. Midtrans belum ada.'],
                    ['name' => 'REST API & token', 'status' => 'Sebagian', 'summary' => 'API v1 dengan token per toko dan akun (hash disimpan, tampil sekali), akses baca atau baca-tulis, batas permintaan per menit, cabut berlaku seketika. Endpoint produk, stok, pelanggan, penjualan (Idempotency-Key), ringkasan laporan, dan dokumen OpenAPI otomatis. Penjualan lewat API memakai shift kas terbuka milik akun token; aksi tulis dicatat di audit dengan nama token. Ekspor Excel/PDF belum ada.'],
                    ['name' => 'Integrasi marketplace (Shopee, Tokopedia, TikTok Shop)', 'status' => 'Sebagian', 'summary' => 'Kanal per marketplace dengan pemetaan SKU (otomatis atau manual), buffer stok per kanal atau per produk, harga kanal (markup atau harga khusus), ekspor CSV stok dan harga, impor pesanan CSV yang idempoten (order yang sama hanya jadi satu penjualan berkanal marketplace, stok boleh minus bila terlanjur laku), pencatatan pencairan dana (piutang kanal lunas, bank bertambah, selisih jadi biaya platform), surat jalan, dan laporan penjualan, HPP, biaya, serta margin bersih per kanal. Sambungan API otomatis (login resmi, webhook, sinkron stok berkala, antrean coba ulang) belum ada karena menunggu persetujuan pengembang Shopee dan Tokopedia/TikTok Shop; pembatalan dan retur memakai alur Batalkan dan Retur biasa.'],
                    ['name' => 'Laporan usaha', 'status' => 'Sebagian', 'summary' => 'Laba rugi, neraca, arus kas (ekspor CSV), buku besar, umur hutang dan piutang. Ekspor PDF/Excel untuk laporan lain belum ada. PPN penjualan opsional (eksklusif/inklusif) dengan laporan dan setoran PPN; belum ada PPN masukan pembelian dan e-Faktur.'],
                ],
            ],
            [
                'group' => 'Modul khusus usaha',
                'features' => [
                    ['name' => 'Sinkronisasi offline & perangkat', 'status' => 'Sebagian', 'summary' => 'Kasir tetap terbuka saat internet putus (halaman kasir disimpan di perangkat), transaksi tunai, transfer, QRIS manual, dan kasbon pelanggan diantrekan di perangkat lalu dikirim otomatis dengan ID transaksi yang sama sehingga tidak dobel. Waktu transaksi asli dipertahankan, stok boleh minus saat sinkron, dan transaksi yang ditolak server tampil untuk ditinjau. Tutup shift diblokir selama antrean belum bersih. Belum ada: promo, poin, dan harga pelanggan saat offline, QRIS otomatis, bukti transfer, registrasi perangkat, dan sinkron data master (produk, pelanggan) dua arah.'],
                    ['name' => 'Dine-in & dapur', 'status' => 'Sebagian', 'summary' => 'Denah meja per area, pesanan per meja dengan modifier (harga tambahan dan bahan tambahan) dan catatan, tiket dapur per stasiun (layar dapur dan cetak), pindah dan gabung meja, bayar semua atau dipisah per tagihan lewat alur kasir (stok bahan dan jurnal saat dibayar). Pembatalan item terkirim wajib alasan dan masuk audit log. Belum ada: opsi potong stok saat kirim ke dapur, pisah item per porsi, layar tablet realtime (memakai penyegaran 15 detik), dan pembayaran gabungan beberapa metode.'],
                    ['name' => 'Menu, resep & biaya bahan', 'status' => 'Sebagian', 'summary' => 'Resep per menu, biaya bahan dan margin per porsi, serta pemotongan bahan otomatis saat terjual (ikut kembali saat void). Belum ada produksi batch, modifier/topping, dan retur yang mengembalikan bahan.'],
                    ['name' => 'Nomor seri & garansi', 'status' => 'Sebagian', 'summary' => 'Nomor seri per unit, wajib diisi di kasir untuk produk berseri, masa garansi otomatis, pencarian, dan klaim garansi. Belum ada: retur per nomor seri, cetak di struk, nomor seri di pembelian.'],
                    ['name' => 'Aset & perawatan', 'status' => 'Sebagian', 'summary' => 'Register aset, umur, nilai buku garis lurus, jadwal dan riwayat perawatan, pelepasan, dan posting jurnal penyusutan bulanan sudah ada. Jurnal perolehan aset tersedia; pembelian aset tunai dan modal/prive tunai kini ikut hitungan kas tutup shift. Pembelian aset lewat PO dan jurnal pelepasan aset belum.'],
                    ['name' => 'Sewa alat', 'status' => 'Sebagian', 'summary' => 'Daftar alat dan unit, booking tanpa bentrok, serah terima dengan deposit, perpanjangan, pengembalian dengan denda terlambat dan biaya kondisi otomatis, jurnal pendapatan sewa dan titipan deposit, cetak bukti, laporan utilisasi. Belum ada: pengembalian sebagian, penggantian alat, biaya pembatalan, foto kondisi, pengingat WhatsApp.'],
                    ['name' => 'Pembiayaan/cicilan syariah', 'status' => 'Sebagian', 'summary' => 'Pengaturan tenor dan margin, simulasi, pengajuan dan persetujuan, akad murabahah dengan margin dikunci, serah barang lewat kasir, jadwal cicilan, kwitansi, pelunasan dipercepat, penjadwalan ulang tanpa denda, denda opsional ke dana sosial, dan jurnal margin ditangguhkan. Belum ada: pengingat WhatsApp, riwayat komunikasi, PDF akad, simulasi di katalog online.'],
                    ['name' => 'Karyawan & payroll', 'status' => 'Sebagian', 'summary' => 'Data karyawan, evaluasi gaji, payroll bulanan (bonus/potongan), jurnal gaji, dan slip. Absensi (masuk/pulang dengan PIN, lokasi opsional), cuti/izin/sakit dan lembur dengan persetujuan, rekap bulanan, dan pengisian bonus/potongan payroll dari absensi sudah ada. Foto selfie absensi (opsional atau wajib, disimpan privat) dan kasbon karyawan (jurnal piutang karyawan, cicilan otomatis dipotong dari payroll, pelunasan langsung) sudah ada. Belum ada PPh21/BPJS.'],
                ],
            ],
            [
                'group' => 'Digital, komunitas & platform',
                'features' => [
                    ['name' => 'Toko online, domain & SEO', 'status' => 'Sebagian', 'summary' => 'Katalog publik dengan meta SEO dasar dan alamat halaman yang bisa diatur. Belum ada: domain khusus, sitemap, analitik halaman.'],
                    ['name' => 'Marketplace & sosial media', 'status' => 'Belum dibangun', 'summary' => 'Pemetaan produk, sinkronisasi order/settlement, kampanye, dan publikasi konten.'],
                    ['name' => 'Iklan Meta Ads', 'status' => 'Belum dibangun', 'summary' => 'Buat dan pantau kampanye iklan Meta dari data produk dan penjualan, dengan batas anggaran dan persetujuan pemilik.'],
                    ['name' => 'Inbox terpadu & notifikasi WhatsApp', 'status' => 'Sebagian', 'summary' => 'Kotak masuk WhatsApp (Cloud API resmi), DM Instagram dan Messenger, serta komentar IG/Facebook: balas, kontak pelanggan otomatis, profil pelanggan, balasan cepat, label, penugasan, penanda terlambat dibalas, balasan otomatis di luar jam buka, template di luar 24 jam (WA) dan tag Human Agent (IG/FB), Private Reply, gambar dan berkas (kirim berkas baru untuk WA), sisipkan harga produk, tagihan dan status pesanan, saran balasan AI yang harus disetujui staf, notifikasi WhatsApp dan email ringkasan ke pemilik. Pengingat cicilan dan sewa lewat template WhatsApp resmi (manual per jadwal dan otomatis harian, berhenti dengan STOP). Belum ada: notifikasi push PWA dan realtime WebSocket (memakai polling 20 detik), kirim link bayar QRIS dari chat, aksi buat invoice langsung di chat. Kanal Instagram/Facebook perlu diuji pada tahap pilot setelah App Review.'],
                    ['name' => 'Landing page toko & template', 'status' => 'Sebagian', 'summary' => 'Halaman toko publik di /toko/alamat-usaha: slogan, jam buka, katalog produk pilihan, pencarian, kategori, keranjang pesan via WhatsApp. Belum ada: foto produk, template/tema, domain khusus.'],
                    ['name' => 'Layanan SEO & domain', 'status' => 'Belum dibangun', 'summary' => 'Pengaturan SEO halaman toko, pembelian atau penyambungan domain, dan SSL otomatis.'],
                    ['name' => 'Komunitas pengguna', 'status' => 'Belum dibangun', 'summary' => 'Forum berbagi ilmu memakai sistem, sumber belajar, moderasi, dan pelaporan konten.'],
                    ['name' => 'Campaign UMKM terbaik', 'status' => 'Belum dibangun', 'summary' => 'Seleksi usaha berpenghasilan baik dengan persetujuan pemilik, lalu kampanye profil dan cerita sukses.'],
                    ['name' => 'AI untuk audit & draf', 'status' => 'Belum dibangun', 'summary' => 'Analisis anomali dan pembuatan draf yang tetap memerlukan persetujuan manusia.'],
                    ['name' => 'Panel master pemilik platform', 'status' => 'Sebagian', 'summary' => 'Daftar usaha, paket, tangguhkan/aktifkan dengan alasan tercatat, tiket dukungan, dan log aksi platform (akses via php artisan platform:admin). Belum ada: login-sebagai, health score, biaya variabel, feature flag per usaha, kampanye.'],
                ],
            ],
        ];

        return view('features.index', compact('modules'));
    }
}


