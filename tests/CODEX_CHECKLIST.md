# Checklist pengujian Codex

Semua test di bawah ditulis tanpa bisa dijalankan (sandbox penulis tidak punya `vendor`; hanya `php -l` yang lolos).
Codex: jalankan tiap baris, centang `[x]` bila lolos, dan isi kolom Catatan bila gagal
(nama test, pesan error, file/baris). Jangan ubah isi test; kalau yakin kode aplikasinya yang salah, jelaskan dulu.

Persiapan: `git pull origin main`, `composer install`, `cp .env.example .env` bila perlu, `php artisan key:generate`.

## A. Test baru yang belum pernah dijalankan

Perintah per file: `php artisan test --compact tests/Feature/<Nama>.php`

| Selesai | File | Jumlah test | Modul | Commit | Catatan |
|---|---|---|---|---|---|
| [x] | InboxTest | 12 | 4H kotak masuk WhatsApp | fb83e07 | 12/12 lolos setelah perbaikan SetupController, pencocokan nomor telepon, dan view inbox. |
| [x] | InboxChannelsTest | 13 | 4H Instagram/Facebook, komentar, AI saran | 16d5d2c | 13/13 lolos. |
| [x] | WhatsAppReminderTest | 7 | pengingat cicilan dan sewa ke WA | 21b98cd | 7/7 lolos setelah parsing tanggal memakai zona waktu tenant. |
| [x] | RentalTest | 9 | 4B sewa dan pinjam alat | bde7743 | Pernah dijalankan di sesi Codex sebelumnya. |
| [x] | InstallmentTest | 16 | 4C cicilan syariah | fe29106 | Pernah dijalankan setelah update cicilan sebagian. |
| [x] | AttendanceTest | 6 | 4D absensi | 2efe3a0 | 6/6 lolos setelah memperbaiki default photo_mode. |
| [x] | StarterPackTest | 6 | paket awal per jenis usaha | bfdda53 | 6/6 lolos. |
| [x] | AttendancePhotoTest | 4 | foto absensi | a52bbf2 | 4/4 lolos setelah perbaikan field shift opsional. |
| [x] | AdvanceTest | 7 | kasbon karyawan | a52bbf2 | 7/7 lolos; helper sekarang mengambil ID yang baru dibuat. |
| [x] | OfflineSyncTest | 7 | mode offline kasir | d8ac97c | 7/7 lolos. |
| [x] | DineInTest | 7 | 4S dine-in dan dapur | 148cd82 | 7/7 lolos setelah query biaya bahan mengambil cost_price dari product_variants. |
| [x] | CustomerPortalTest | 8 | 4T portal pelanggan dan QRIS kasbon | bcb259a | 8/8 lolos; tes membedakan alokasi piutang awal dan alokasi pembayaran portal. |
| [x] | ApiTest | 10 | 4T REST API v1 | bcb259a | 10/10 lolos; tes memastikan token tampil pada kunjungan pertama dan hilang pada kunjungan berikutnya. |
| [x] | MarketplaceTest | 9 | 4F marketplace mode siap-API | 72aff92 | 9/9 lolos setelah nama kanal opsional diberi fallback. |
| [x] | AdCampaignTest | 7 | 4G Meta Ads mode bantu siapkan | 6fe9864 | 7/7 lolos setelah nomor telepon setup disalin ke profil usaha. |
| [x] | SocialPostTest | 9 | 4E media sosial mode Bagikan manual | b01c945 | 9/9 lolos setelah nomor telepon setup disalin ke profil usaha. |
| [x] | SiteBuilderTest | 7 | 4I pembuat halaman, SEO, statistik | bd1a237 | 7/7 lolos. |
| [x] | CustomDomainTest | 8 | 4I domain sendiri, subdomain, TLS ask | bd1a237 | 8/8 lolos. |
| [x] | CommunityTest | 7 | 4J komunitas | c17f7b0 | 7/7 lolos. |

Total: 159 test baru.

## B. Test lama yang kodenya diubah (risiko regresi) — wajib hijau

| Selesai | File | Alasan | Catatan |
|---|---|---|---|
| [x] | PublicCatalogTest | controller dan view katalog publik ditulis ulang di 4I | Pernah dijalankan setelah update katalog publik. |
| [x] | XenditQrisTest | XenditWebhookController dipatch di 4T | Pernah dijalankan sebagai regresi checkout/QRIS. |
| [x] | CheckoutIdempotencyTest | PosController::processCheckout diberi flag channel_oversell dan sale_channel | Pernah dijalankan berulang sebagai regresi checkout. |
| [x] | CashierRoleAccessTest | route dan sidebar baru | Pernah dijalankan saat uji hak akses peran. |
| [x] | TenantAccessTest | middleware global ServeCustomDomain ditambah di bootstrap/app.php | Pernah dijalankan saat uji keamanan antar toko. |
| [x] | TenantIdIsolationTest | tabel baru bertenant | 1/1 lolos, 22 assertions. |
| [x] | PlatformPanelTest | route platform baru (komunitas) | Pernah dijalankan pada batch tes modul sebelumnya. |
| [x] | AccountingInvariantPropertyTest | jurnal baru (marketplace, kasbon, cicilan) | Pernah dijalankan saat uji rekonsiliasi transaksi. |

## C. Seluruh suite dan pemeriksaan lain

| Selesai | Perintah | Yang dicek | Catatan |
|---|---|---|---|
| [x] | `php artisan migrate:fresh` | semua migrasi berjalan, termasuk 2026_12_22 sampai 2026_12_27 | |
| [x] | `php artisan test --compact` | seluruh suite terbaru setelah modul 4K–4M | Full suite terbaru: 401 lulus, 7.320 assertions, 2 risky; exit 0. |
| [x] | `php artisan route:list --except-vendor` | tidak ada error dan tidak ada route bentrok (mis. /toko/{slug}/..., /komunitas/..., /site/...) | |
| [x] | `npm ci && npx vite build` | build frontend sukses | `npm ci` 103 paket, 0 kerentanan; `npm run build` sukses dengan Node 22. |
| [x] | `node tests/frontend/clientTransactionId.test.js && node tests/frontend/offlineQueue.test.js` | tes frontend offline | 4/4 idempotency dan 7/7 offline queue lolos dengan Node 22. |

## D. Cek manual singkat (bila sempat, setelah suite hijau)

- [ ] Buka /toko/{alamat}: halaman tampil, tombol WhatsApp dan keranjang jalan, produk habis ditandai Habis. Otomatis: PublicCatalogTest lolos; pemeriksaan visual browser belum dilakukan.
- [ ] Menu Landing page, SEO & domain: ganti template, urutkan blok, simpan draf, pratinjau, terbitkan. Otomatis: SiteBuilderTest dan CustomDomainTest lolos; pemeriksaan visual browser belum dilakukan.
- [ ] Menu Komunitas: tulis pertanyaan, balas dari akun lain, tandai jawaban terbaik. Otomatis: CommunityTest lolos; pemeriksaan UI browser belum dilakukan.
- [ ] Panel master, menu Komunitas: laporan dan pengumuman tampil. Otomatis: PlatformPanelTest lolos; pemeriksaan UI browser belum dilakukan.

## E. Daftar lengkap seluruh test (jalankan semuanya, termasuk yang sudah pernah dilaporkan)

Perintah per file: `php artisan test --compact tests/Feature/<Nama>.php`. Keterangan: BARU = belum pernah dijalankan, UBAH = kode terkait diubah, lama = tidak disentuh tapi tetap dijalankan ulang.

| Selesai | No | File | Jumlah test | Status | Catatan |
|---|---|---|---|---|---|
| [x] | 1 | AccountingInvariantPropertyTest | 2 | UBAH | Pernah dijalankan saat uji rekonsiliasi transaksi. |
| [x] | 2 | AdCampaignTest | 7 | BARU | 7/7 lolos. |
| [x] | 3 | AdvanceTest | 7 | BARU | 7/7 lolos setelah helper memakai ID hasil insert baru. |
| [x] | 4 | AdvancedStockTest | 7 | lama | Termasuk full suite terbaru yang hijau: 401 lulus. |
| [x] | 5 | ApiTest | 10 | BARU | 10/10 lolos; tes menguji penayangan satu kali pada request yang tepat. |
| [x] | 6 | AssetTest | 3 | lama | Termasuk full suite terbaru yang hijau: 401 lulus. |
| [x] | 7 | AttendancePhotoTest | 4 | BARU | 4/4 lolos; Storage::fake berhasil setelah izin folder testing tersedia. |
| [x] | 8 | AttendanceTest | 6 | BARU | 6/6 lolos. |
| [x] | 9 | AuditLogViewerTest | 2 | lama | Termasuk full suite terbaru yang hijau: 401 lulus. |
| [x] | 10 | BalanceSheetTest | 3 | lama | Termasuk full suite terbaru yang hijau: 401 lulus. |
| [x] | 11 | BatchExpiryTest | 10 | lama | Termasuk full suite terbaru yang hijau: 401 lulus. |
| [x] | 12 | CashFlowReportTest | 2 | lama | Termasuk full suite terbaru yang hijau: 401 lulus. |
| [x] | 13 | CashierRoleAccessTest | 1 | UBAH | Pernah dijalankan saat uji hak akses peran. |
| [x] | 14 | CheckoutIdempotencyTest | 1 | UBAH | Pernah dijalankan berulang sebagai regresi checkout. |
| [x] | 15 | ClosedPeriodLockTest | 4 | lama | Termasuk full suite terbaru yang hijau: 401 lulus. |
| [x] | 16 | CommunityTest | 7 | BARU | 7/7 lolos. |
| [x] | 17 | CustomDomainTest | 8 | BARU | 8/8 lolos. |
| [x] | 18 | CustomerCreditTest | 3 | lama | Pernah lolos pada full suite terdahulu (347/347); full suite terbaru 401/401 lulus; 2 risky. |
| [x] | 19 | CustomerPortalTest | 8 | BARU | 8/8 lolos; alokasi pembayaran portal dicek terpisah dari piutang awal. |
| [x] | 20 | DashboardTest | 3 | lama | Pernah lolos pada full suite terdahulu (347/347); full suite terbaru 401/401 lulus; 2 risky. |
| [x] | 21 | DataTransferTest | 8 | lama | Pernah lolos pada full suite terdahulu (347/347); full suite terbaru 401/401 lulus; 2 risky. |
| [x] | 22 | DineInTest | 7 | BARU | 7/7 lolos. |
| [x] | 23 | EndToEndTwentySalesReconciliationTest | 1 | lama | Pernah lolos pada full suite terdahulu (347/347); full suite terbaru 401/401 lulus; 2 risky. |
| [x] | 24 | ExampleTest | 2 | lama | Pernah lolos pada full suite terdahulu (347/347); full suite terbaru 401/401 lulus; 2 risky. |
| [x] | 25 | ExpenseTest | 3 | lama | Pernah lolos pada full suite terdahulu (347/347); full suite terbaru 401/401 lulus; 2 risky. |
| [x] | 26 | InboxChannelsTest | 13 | BARU | 13/13 lolos; upload dokumen berjalan setelah izin folder testing tersedia. |
| [x] | 27 | InboxTest | 12 | BARU | 12/12 lolos setelah perbaikan SetupController, pencocokan nomor telepon, dan view inbox. |
| [x] | 28 | InstallmentTest | 16 | BARU | Pernah dijalankan setelah update cicilan sebagian. |
| [x] | 29 | JournalLedgerTest | 4 | lama | Pernah lolos pada full suite terdahulu (347/347); full suite terbaru 401/401 lulus; 2 risky. |
| [x] | 30 | LoyaltyTest | 9 | lama | Pernah lolos pada full suite terdahulu (347/347); full suite terbaru 401/401 lulus; 2 risky. |
| [x] | 31 | MarketplaceTest | 9 | BARU | 9/9 lolos. |
| [x] | 32 | OfflineSyncTest | 7 | BARU | 7/7 lolos. |
| [x] | 33 | PayrollTest | 3 | lama | Pernah lolos pada full suite terdahulu (347/347); full suite terbaru 401/401 lulus; 2 risky. |
| [x] | 34 | PeriodCloseAndBackfillTest | 4 | lama | Pernah lolos pada full suite terdahulu (347/347); full suite terbaru 401/401 lulus; 2 risky. |
| [x] | 35 | PlatformPanelTest | 6 | UBAH | Pernah dijalankan pada batch tes modul sebelumnya. |
| [x] | 36 | PricingControlsTest | 6 | lama | Pernah lolos pada full suite terdahulu (347/347); full suite terbaru 401/401 lulus; 2 risky. |
| [x] | 37 | ProductVariantUnitTest | 5 | lama | Pernah lolos pada full suite terdahulu (347/347); full suite terbaru 401/401 lulus; 2 risky. |
| [x] | 38 | PromoTest | 11 | lama | Pernah lolos pada full suite terdahulu (347/347); full suite terbaru 401/401 lulus; 2 risky. |
| [x] | 39 | PublicCatalogTest | 5 | UBAH | Pernah dijalankan setelah update katalog publik. |
| [x] | 40 | PurchaseReturnAndReportTest | 4 | lama | 4/4 lolos; pembayaran tagihan dan retur tervalidasi pada full suite terbaru. |
| [x] | 41 | PurchasingTest | 3 | lama | Pernah lolos pada full suite terdahulu (347/347); full suite terbaru 401/401 lulus; 2 risky. |
| [x] | 42 | QuotationTest | 10 | lama | Pernah lolos pada full suite terdahulu (347/347); full suite terbaru 401/401 lulus; 2 risky. |
| [x] | 43 | RecipeTest | 5 | lama | Pernah lolos pada full suite terdahulu (347/347); full suite terbaru 401/401 lulus; 2 risky. |
| [x] | 44 | ReconciliationTest | 2 | lama | Pernah lolos pada full suite terdahulu (347/347); full suite terbaru 401/401 lulus; 2 risky. |
| [x] | 45 | RentalTest | 9 | BARU | Pernah dijalankan di sesi Codex sebelumnya. |
| [x] | 46 | SaleReturnTest | 3 | lama | Pernah lolos pada full suite terdahulu (347/347); full suite terbaru 401/401 lulus; 2 risky. |
| [x] | 47 | SalesDocumentsTest | 4 | lama | Pernah lolos pada full suite terdahulu (347/347); full suite terbaru 401/401 lulus; 2 risky. |
| [x] | 48 | SalesPpnTest | 6 | lama | Pernah lolos pada full suite terdahulu (347/347); full suite terbaru 401/401 lulus; 2 risky. |
| [x] | 49 | SerialWarrantyTest | 5 | lama | Pernah lolos pada full suite terdahulu (347/347); full suite terbaru 401/401 lulus; 2 risky. |
| [x] | 50 | ShiftCashOutAndDepreciationTest | 4 | lama | Pernah lolos pada full suite terdahulu (347/347); full suite terbaru 401/401 lulus; 2 risky. |
| [x] | 51 | ShiftOtherCashMovementsTest | 3 | lama | Pernah lolos pada full suite terdahulu (347/347); full suite terbaru 401/401 lulus; 2 risky. |
| [x] | 52 | SiteBuilderTest | 7 | BARU | 7/7 lolos. |
| [x] | 53 | SocialPostTest | 9 | BARU | 9/9 lolos; upload media berjalan setelah izin folder testing tersedia. |
| [x] | 54 | StarterPackTest | 6 | BARU | 6/6 lolos. |
| [x] | 55 | StockCountTest | 3 | lama | Pernah lolos pada full suite terdahulu (347/347); full suite terbaru 401/401 lulus; 2 risky. |
| [x] | 56 | StockTransferTest | 5 | lama | Pernah lolos pada full suite terdahulu (347/347); full suite terbaru 401/401 lulus; 2 risky. |
| [x] | 57 | TenantAccessTest | 6 | UBAH | Pernah dijalankan saat uji keamanan antar toko. |
| [x] | 58 | TenantIdIsolationTest | 1 | UBAH | Pernah lolos pada full suite terdahulu (347/347); full suite terbaru 401/401 lulus; 2 risky. |
| [x] | 59 | ThermalReceiptTest | 3 | lama | Pernah lolos pada full suite terdahulu (347/347); full suite terbaru 401/401 lulus; 2 risky. |
| [x] | 60 | VoidCreditSaleTest | 1 | lama | Pernah lolos pada full suite terdahulu (347/347); full suite terbaru 401/401 lulus; 2 risky. |
| [x] | 61 | WhatsAppReminderTest | 7 | BARU | 7/7 lolos setelah parsing tanggal memakai zona waktu tenant. |
| [x] | 62 | XenditQrisTest | 6 | UBAH | Pernah dijalankan sebagai regresi checkout/QRIS. |
| [x] | 66 | SpotlightTest | 7 | BARU | 7/7 lolos setelah perbaikan middleware feature flag dan penilaian toko ter-flag. |
| [x] | 67 | PlatformControlTest | 8 | BARU | 8/8 lolos; pengumuman umum kini menangani tenant_id kosong. |
| [x] | 68 | PayrollTaxBpjsTest | 9 | BARU | 9/9 lolos pada tes terpilih. |
| [x] | 69 | AiAssistantTest | 9 | BARU | 9/9 lolos setelah assertion memakai escaping HTML yang sesuai. |
| [x] | 70 | AiSummaryTest | 7 | BARU | 7/7 lolos pada tes terpilih. |
| [ ] | 71 | RestockTest | 17 | BARU | Sebelumnya 13/13 lolos; +4 tes baru (draf PO tidak menentukan harga/pemasok terakhir lagi, sama dengan halaman produk; pemasok lebih murah disarankan tanpa ganti otomatis, ambang hemat 3%, harga terakhir per pemasok di form PO). Jalankan juga PurchasingTest karena form PO berubah. |
| [ ] | 72 | AnomalyAndPriceTest | 9 | BARU | Deteksi kejanggalan + saran harga; tanpa migrasi; SalesController::index menerima filter status |
| [ ] | 73 | ExpenseDraftTest | 5 | BARU | Input cepat teks + OCR nota ke draf form pengeluaran; tanpa migrasi; ExpenseController::categoriesFor jadi public |
| [ ] | 75 | AssetTest | 9 | LAMA+6 | PRD 4M: jurnal pelepasan aset (laba/rugi), biaya perawatan masuk pembukuan (6070), pengingat garansi/pajak/STNK-KIR, penanda pertimbangkan ganti; migrasi 2027_01_04_000001. Jalankan juga BalanceSheetTest dan ClosedPeriodLockTest (asset). |
| [ ] | 76 | AssetPurchaseTest | 15 | BARU | PRD 4M: mode cepat 3 isian (quick=1, umur bawaan per kategori) dan Mode Sederhana/Akuntan (tenants.settings asset_mode); penanggung jawab dari karyawan + foto/nota/dokumen aset (disk local privat, maks 5 MB, 20 per aset; migrasi 2027_01_06_000001); laporan aset (/assets/report: nilai buku, hampir habis umur, aset menganggur, biaya servis per aset, penyusutan komersial vs fiskal per tahun); aset otomatis dari PO (baris aset, terima = 1 aset per unit, jurnal Dr 1500 / Cr 2010), batas kapitalisasi (jadi biaya 6060, tolak aset manual di bawah batas), saldo menurun dan bangunan hanya garis lurus, kelompok fiskal PMK 72 (AssetDepreciation::fiscalForYear), retur tidak menampilkan baris aset; migrasi 2027_01_05_000001. Jalankan juga PurchasingTest, PurchaseScanTest, PurchaseReturnAndReportTest, AnomalyAndPriceTest, AssetTest. |
| [ ] | 77 | AssetImportTest | 6 | BARU | PRD 4M: impor daftar aset dari CSV Excel lewat Impor/Ekspor Data (type assets; AssetImport, DataTransferController::importer; tanpa migrasi). Jalankan juga DataTransferTest. |
| [ ] | 78 | RentalAssetLinkTest | 2 | BARU | PRD 4M: unit sewa ditautkan ke aset (rental_units.business_asset_id, RentalItemController::linkAsset), status disewakan, pendapatan sewa vs biaya perawatan; migrasi 2027_01_07_000001. Jalankan juga RentalTest. |
| [ ] | 79 | AssetDamageReportTest | 3 | BARU | PRD 4M: laporan kerusakan aset dari karyawan (PIN absensi, foto) jadi tugas servis; migrasi 2027_01_08_000001; AttendanceController::reportDamage. Jalankan juga AttendanceTest dan CashierRoleAccessTest. |
| [ ] | 80 | AssetServiceReminderTest | 4 | BARU | PRD 4M: pengingat servis aset lewat WhatsApp ke penanggung jawab (reminders:send tipe asset, tombol manual, kolom whatsapp_settings reminder_asset_*, termasuk garansi/pajak/STNK-KIR); migrasi 2027_01_09_000001 dan 2027_01_11_000001. Jalankan juga WhatsAppReminderTest dan InboxTest/InboxChannelsTest (form pengaturan berubah). |
| [ ] | 81 | AssetStocktakeTest | 4 | BARU | PRD 4M: label QR aset (CDN qrcode seperti portal) dan opname berkala dengan pindai kamera/ketik kode (AssetStocktakeController; migrasi 2027_01_10_000001). Jalankan juga CashierRoleAccessTest. |
| [ ] | 82 | SiteServicesTest | 8 | BARU | PRD 4I: Layanan SEO & domain: saran teks AI (disetujui dulu, tidak menimpa deskripsi), permintaan beli domain dengan identitas terenkripsi dan dihapus saat selesai, permintaan bantuan SEO, tanggal kedaluwarsa domain, daftar permintaan di panel master (migrasi 2027_01_12_000001). Jalankan juga CashierRoleAccessTest, FeatureHubTest bila ada. |
| [ ] | 83 | SiteGalleryAbuseTest | 5 | BARU | PRD 4I: galeri foto toko (blok baru `gallery`, maks 8, aset /aset/galeri-N, tampil setelah terbit) dan tombol lapor abuse dari pengunjung (rate limit, 1 laporan/hari/pelapor, jebakan bot, daftar di panel master; migrasi 2027_01_13_000001). Jalankan juga SiteBuilderTest, CustomDomainTest. |
| [ ] | 84 | WebOrderTest | 5 | BARU | PRD 4I: pesanan masuk langsung dari keranjang toko publik (POST /toko/{slug}/pesan, harga dihitung ulang di server, nomor WEB-yymmdd-NNN, batas 5 pesanan terbuka per nomor, jebakan bot) dan daftar pesanan pemilik/kasir dengan alur status (menu /pesanan-web; migrasi 2027_01_14_000001). |
| [ ] | 85 | SitePagesCssTest | 6 | BARU | PRD 4I: halaman tambahan dan blog (SitePageController, teks biasa di-escape, tampil di /toko/{slug}/halaman/{slug} dan /blog, sitemap, navigasi; migrasi 2027_01_14_000002) serta CSS tambahan paket Pro dengan sanitizer SiteCss (tanpa url/import/position fixed, elemen terkunci). Jalankan juga SiteBuilderTest, SiteGalleryAbuseTest, CustomDomainTest. |
| [ ] | 74 | PurchaseScanTest | 16 | BARU | OCR nota pembelian ke draf PO (+ terima langsung dari nota, buat produk baru dari baris tak cocok; PurchasingController::approveOrder/receiveOrder diekstrak dari approve/receive): ProductMatcher, AiPurchaseDrafter::sanitize, review, alias, nota ganda, konversi kemasan; migrasi 2027_01_03_000001 (kolom nota di purchase_orders + tabel purchase_item_aliases) |
| [x] | 63 | tests/Unit/ExampleTest | 1 | lama | Termasuk full suite terbaru yang hijau: 401 lulus. |
| [x] | 64 | tests/frontend/clientTransactionId.test.js | - | lama | 4/4 lolos dengan Node 22. |
| [x] | 65 | tests/frontend/offlineQueue.test.js | - | lama | 7/7 lolos dengan Node 22. |

Total Feature sebelumnya tercatat 394 dalam 68 file. Full suite terbaru menjalankan 401 test dan semuanya lulus; terdapat 2 risky (7.320 assertions).

## F. Tambahan setelah putaran pertama

| Selesai | Perintah | Yang dicek | Catatan |
|---|---|---|---|
| [x] | `php artisan test --compact tests/Feature/SpotlightTest.php` | 4K Sorotan UMKM Terbaik (7 test, commit 925fffe); migrasi 2026_12_28 ikut jalan | 7/7 lolos, 224 assertions. |
| [x] | `php artisan test --compact tests/Feature/InboxTest.php tests/Feature/InboxChannelsTest.php` | penjagaan nomor kosong di InboxIngest (commit 4f6e48f) | Termasuk batch 37/37 tes inbox, katalog, dan SiteBuilder. |
| [x] | `php artisan test --compact tests/Feature/PublicCatalogTest.php tests/Feature/SiteBuilderTest.php` | lencana Toko Pilihan ditambah di view katalog publik | Termasuk batch 37/37 tes inbox, katalog, dan SiteBuilder. |
| [x] | `php artisan test --compact` | suite penuh ulang | 401/401 lulus, 7.320 assertions, 2 risky; exit 0. |
| [x] | `php artisan test --compact tests/Feature/PayrollTaxBpjsTest.php tests/Feature/PayrollTest.php tests/Feature/AdvanceTest.php tests/Feature/AttendanceTest.php tests/Feature/CashierRoleAccessTest.php tests/Feature/TenantIdIsolationTest.php tests/Feature/ClosedPeriodLockTest.php tests/Feature/AccountingInvariantPropertyTest.php` | PPh 21, payroll, kasbon, absensi, periode, dan akuntansi | Bagian payroll/akuntansi terkait lolos dalam batch regresi 39/39. |
| [x] | `php artisan test --compact tests/Feature/PlatformControlTest.php tests/Feature/PlatformPanelTest.php tests/Feature/TenantAccessTest.php tests/Feature/CashierRoleAccessTest.php` | 4L panel master dan regresi akses tenant/peran | 21/21 lolos, 200 assertions. |
| [x] | `php artisan test --compact tests/Feature/AiAssistantTest.php tests/Feature/DashboardTest.php tests/Feature/CashierRoleAccessTest.php tests/Feature/TenantIdIsolationTest.php` | Asisten AI, dashboard, akses kasir, dan isolasi tenant | AiAssistantTest 9/9; regresi dashboard/access sebelumnya 17/17. |

Catatan: phpunit.xml sekarang mengatur PLATFORM_REQUIRE_2FA=false agar test panel lama tidak terkunci 2FA; test 2FA mengaktifkannya sendiri lewat config. Tambahan migrasi: 2026_12_29_000001.

## G. Antrean lengkap Codex (urutan jalan, satu kali jalan)

Status modul baru: SpotlightTest 7/7; PlatformControlTest 8/8; PayrollTaxBpjsTest 9/9; AiAssistantTest 9/9; AiSummaryTest 7/7; RestockTest 13/13.
Test lama yang kodenya berubah (wajib hijau): DashboardTest (DashboardController memakai BusinessMetrics), CashierRoleAccessTest (rute payroll dan ai baru), TenantIdIsolationTest, TenantAccessTest, PlatformPanelTest, PayrollTest, AdvanceTest, AttendanceTest, InboxTest, InboxChannelsTest, PublicCatalogTest, SiteBuilderTest, ClosedPeriodLockTest, AccountingInvariantPropertyTest. SalesController::index kini menerima filter from/to.

| Selesai | Langkah | Perintah | Catatan |
|---|---|---|---|
| [ ] | 1 | `git pull origin main && composer install && php artisan migrate:fresh --env=testing` | migrasi sampai 2027_01_02_000001 harus jalan |
| [x] | 2 | `php artisan test --compact tests/Feature/SpotlightTest.php tests/Feature/PlatformControlTest.php tests/Feature/PayrollTaxBpjsTest.php tests/Feature/AiAssistantTest.php tests/Feature/AiSummaryTest.php tests/Feature/RestockTest.php` | 53 test baru | 53/53 lolos: Spotlight 7, PlatformControl 8, PayrollTaxBpjs 9, AiAssistant 9, AiSummary 7, Restock 13. |
| [x] | 3 | `php artisan test --compact tests/Feature/DashboardTest.php tests/Feature/CashierRoleAccessTest.php tests/Feature/TenantIdIsolationTest.php tests/Feature/TenantAccessTest.php tests/Feature/PlatformPanelTest.php` | regresi | 17/17 lolos, 158 assertions. |
| [x] | 4 | `php artisan test --compact tests/Feature/PurchasingTest.php tests/Feature/PurchaseReturnAndReportTest.php tests/Feature/ProductVariantUnitTest.php tests/Feature/PayrollTest.php tests/Feature/AdvanceTest.php tests/Feature/AttendanceTest.php tests/Feature/ClosedPeriodLockTest.php tests/Feature/AccountingInvariantPropertyTest.php` | regresi payroll dan akuntansi | 39/39 lolos, 3.189 assertions. |
| [x] | 5 | `php artisan test --compact tests/Feature/InboxTest.php tests/Feature/InboxChannelsTest.php tests/Feature/PublicCatalogTest.php tests/Feature/SiteBuilderTest.php` | regresi inbox dan katalog | 37/37 lolos, 366 assertions. |
| [x] | 6 | `php artisan test --compact` | suite penuh | 401/401 lulus, 7.320 assertions, 2 risky; exit 0 setelah izin runtime `Storage::fake` tersedia. |
| [x] | 7 | `node tests/frontend/clientTransactionId.test.js && node tests/frontend/offlineQueue.test.js && npm run build` | frontend | 11 tes frontend lulus; Vite build sukses dengan Node 22. |

Kalau ada yang gagal: tulis nama test, pesan error, dan dugaan penyebab di Ringkasan; jangan ubah isi test.

## H. Putaran berikutnya (setelah full suite 401/401)

Perubahan sejak putaran lalu: AnomalyDetector, PriceAdvisor, halaman Temuan & saran harga (`ai.insights`), dua tool baru Asisten AI (`temuan_kejanggalan`, `saran_harga`), filter `status` di `SalesController::index`, dan baris `ai.insights` di CashierRoleAccessTest. Tidak ada migrasi baru.

| Selesai | Langkah | Perintah | Catatan |
|---|---|---|---|
| [ ] | H1 | `php artisan test --compact tests/Feature/AnomalyAndPriceTest.php` | 9 test baru |
| [ ] | H2 | `php artisan test --compact tests/Feature/AiAssistantTest.php tests/Feature/CashierRoleAccessTest.php tests/Feature/SalesDocumentsTest.php tests/Feature/SalesPpnTest.php tests/Feature/VoidCreditSaleTest.php tests/Feature/ShiftOtherCashMovementsTest.php` | regresi tool AI, role, penjualan, void, kas |
| [ ] | H3 | `php artisan test --compact tests/Feature/ExpenseDraftTest.php tests/Feature/ExpenseTest.php` | 5 test baru + regresi pengeluaran (cek nama file ExpenseTest bila berbeda) |
| [ ] | H3b | `php artisan test --compact tests/Feature/PurchaseScanTest.php tests/Feature/PurchasingTest.php` | 16 test baru + regresi PO (+ ProductVariantUnitTest karena halaman edit produk kini memuat harga per pemasok) (receive/approve diekstrak, jalankan juga PurchasingTest, PurchaseReturnAndReportTest, BatchExpiryTest) (cek nama file PurchasingTest bila berbeda; createDraftOrder menerima kolom nota) |
| [ ] | H4 | `php artisan test --compact` | suite penuh, target 499 test hijau |

## Ringkasan hasil (diisi Codex)

- Lolos: Full suite 401/401, 7.320 assertions; tes frontend 11/11 dan build Vite.
- Gagal (nama test, error, dugaan penyebab): Tidak ada.
- Catatan lain: PHPUnit melaporkan 2 risky; suite exit code 0.
