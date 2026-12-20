# Checklist pengujian Codex

Semua test di bawah ditulis tanpa bisa dijalankan (sandbox penulis tidak punya `vendor`; hanya `php -l` yang lolos).
Codex: jalankan tiap baris, centang `[x]` bila lolos, dan isi kolom Catatan bila gagal
(nama test, pesan error, file/baris). Jangan ubah isi test; kalau yakin kode aplikasinya yang salah, jelaskan dulu.

Persiapan: `git pull origin main`, `composer install`, `cp .env.example .env` bila perlu, `php artisan key:generate`.

## A. Test baru yang belum pernah dijalankan

Perintah per file: `php artisan test --compact tests/Feature/<Nama>.php`

| Selesai | File | Jumlah test | Modul | Commit | Catatan |
|---|---|---|---|---|---|
| [ ] | InboxTest | 12 | 4H kotak masuk WhatsApp | fb83e07 | |
| [ ] | InboxChannelsTest | 13 | 4H Instagram/Facebook, komentar, AI saran | 16d5d2c | |
| [ ] | WhatsAppReminderTest | 7 | pengingat cicilan dan sewa ke WA | 21b98cd | |
| [ ] | RentalTest | 9 | 4B sewa dan pinjam alat | bde7743 | |
| [ ] | InstallmentTest | 16 | 4C cicilan syariah | fe29106 | |
| [ ] | AttendanceTest | 6 | 4D absensi | 2efe3a0 | |
| [ ] | StarterPackTest | 6 | paket awal per jenis usaha | bfdda53 | |
| [ ] | AttendancePhotoTest | 4 | foto absensi | a52bbf2 | |
| [ ] | AdvanceTest | 7 | kasbon karyawan | a52bbf2 | |
| [ ] | OfflineSyncTest | 7 | mode offline kasir | d8ac97c | |
| [ ] | DineInTest | 7 | 4S dine-in dan dapur | 148cd82 | |
| [ ] | CustomerPortalTest | 8 | 4T portal pelanggan dan QRIS kasbon | bcb259a | |
| [ ] | ApiTest | 10 | 4T REST API v1 | bcb259a | |
| [ ] | MarketplaceTest | 9 | 4F marketplace mode siap-API | 72aff92 | |
| [ ] | AdCampaignTest | 7 | 4G Meta Ads mode bantu siapkan | 6fe9864 | |
| [ ] | SocialPostTest | 9 | 4E media sosial mode Bagikan manual | b01c945 | |
| [ ] | SiteBuilderTest | 7 | 4I pembuat halaman, SEO, statistik | bd1a237 | |
| [ ] | CustomDomainTest | 8 | 4I domain sendiri, subdomain, TLS ask | bd1a237 | |
| [ ] | CommunityTest | 7 | 4J komunitas | c17f7b0 | |

Total: 159 test baru.

## B. Test lama yang kodenya diubah (risiko regresi) — wajib hijau

| Selesai | File | Alasan | Catatan |
|---|---|---|---|
| [ ] | PublicCatalogTest | controller dan view katalog publik ditulis ulang di 4I | |
| [ ] | XenditQrisTest | XenditWebhookController dipatch di 4T | |
| [ ] | CheckoutIdempotencyTest | PosController::processCheckout diberi flag channel_oversell dan sale_channel | |
| [ ] | CashierRoleAccessTest | route dan sidebar baru | |
| [ ] | TenantAccessTest | middleware global ServeCustomDomain ditambah di bootstrap/app.php | |
| [ ] | TenantIdIsolationTest | tabel baru bertenant | |
| [ ] | PlatformPanelTest | route platform baru (komunitas) | |
| [ ] | AccountingInvariantPropertyTest | jurnal baru (marketplace, kasbon, cicilan) | |

## C. Seluruh suite dan pemeriksaan lain

| Selesai | Perintah | Yang dicek | Catatan |
|---|---|---|---|
| [ ] | `php artisan migrate:fresh` | semua migrasi berjalan, termasuk 2026_12_22 sampai 2026_12_27 | |
| [ ] | `php artisan test --compact` | seluruh suite (62 file Feature + Unit) hijau | |
| [ ] | `php artisan route:list --except-vendor` | tidak ada error dan tidak ada route bentrok (mis. /toko/{slug}/..., /komunitas/..., /site/...) | |
| [ ] | `npm ci && npx vite build` | build frontend sukses | |
| [ ] | `node tests/frontend/clientTransactionId.test.js && node tests/frontend/offlineQueue.test.js` | tes frontend offline | |

## D. Cek manual singkat (bila sempat, setelah suite hijau)

- [ ] Buka /toko/{alamat}: halaman tampil, tombol WhatsApp dan keranjang jalan, produk habis ditandai Habis.
- [ ] Menu Landing page, SEO & domain: ganti template, urutkan blok, simpan draf, pratinjau, terbitkan.
- [ ] Menu Komunitas: tulis pertanyaan, balas dari akun lain, tandai jawaban terbaik.
- [ ] Panel master, menu Komunitas: laporan dan pengumuman tampil.

## E. Daftar lengkap seluruh test (jalankan semuanya, termasuk yang sudah pernah dilaporkan)

Perintah per file: `php artisan test --compact tests/Feature/<Nama>.php`. Keterangan: BARU = belum pernah dijalankan, UBAH = kode terkait diubah, lama = tidak disentuh tapi tetap dijalankan ulang.

| Selesai | No | File | Jumlah test | Status | Catatan |
|---|---|---|---|---|---|
| [ ] | 1 | AccountingInvariantPropertyTest | 2 | UBAH | |
| [ ] | 2 | AdCampaignTest | 7 | BARU | |
| [ ] | 3 | AdvanceTest | 7 | BARU | |
| [ ] | 4 | AdvancedStockTest | 7 | lama | |
| [ ] | 5 | ApiTest | 10 | BARU | |
| [ ] | 6 | AssetTest | 3 | lama | |
| [ ] | 7 | AttendancePhotoTest | 4 | BARU | |
| [ ] | 8 | AttendanceTest | 6 | BARU | |
| [ ] | 9 | AuditLogViewerTest | 2 | lama | |
| [ ] | 10 | BalanceSheetTest | 3 | lama | |
| [ ] | 11 | BatchExpiryTest | 10 | lama | |
| [ ] | 12 | CashFlowReportTest | 2 | lama | |
| [ ] | 13 | CashierRoleAccessTest | 1 | UBAH | |
| [ ] | 14 | CheckoutIdempotencyTest | 1 | UBAH | |
| [ ] | 15 | ClosedPeriodLockTest | 4 | lama | |
| [ ] | 16 | CommunityTest | 7 | BARU | |
| [ ] | 17 | CustomDomainTest | 8 | BARU | |
| [ ] | 18 | CustomerCreditTest | 3 | lama | |
| [ ] | 19 | CustomerPortalTest | 8 | BARU | |
| [ ] | 20 | DashboardTest | 3 | lama | |
| [ ] | 21 | DataTransferTest | 8 | lama | |
| [ ] | 22 | DineInTest | 7 | BARU | |
| [ ] | 23 | EndToEndTwentySalesReconciliationTest | 1 | lama | |
| [ ] | 24 | ExampleTest | 2 | lama | |
| [ ] | 25 | ExpenseTest | 3 | lama | |
| [ ] | 26 | InboxChannelsTest | 13 | BARU | |
| [ ] | 27 | InboxTest | 12 | BARU | |
| [ ] | 28 | InstallmentTest | 16 | BARU | |
| [ ] | 29 | JournalLedgerTest | 4 | lama | |
| [ ] | 30 | LoyaltyTest | 9 | lama | |
| [ ] | 31 | MarketplaceTest | 9 | BARU | |
| [ ] | 32 | OfflineSyncTest | 7 | BARU | |
| [ ] | 33 | PayrollTest | 3 | lama | |
| [ ] | 34 | PeriodCloseAndBackfillTest | 4 | lama | |
| [ ] | 35 | PlatformPanelTest | 6 | UBAH | |
| [ ] | 36 | PricingControlsTest | 6 | lama | |
| [ ] | 37 | ProductVariantUnitTest | 5 | lama | |
| [ ] | 38 | PromoTest | 11 | lama | |
| [ ] | 39 | PublicCatalogTest | 5 | UBAH | |
| [ ] | 40 | PurchaseReturnAndReportTest | 4 | lama | |
| [ ] | 41 | PurchasingTest | 3 | lama | |
| [ ] | 42 | QuotationTest | 10 | lama | |
| [ ] | 43 | RecipeTest | 5 | lama | |
| [ ] | 44 | ReconciliationTest | 2 | lama | |
| [ ] | 45 | RentalTest | 9 | BARU | |
| [ ] | 46 | SaleReturnTest | 3 | lama | |
| [ ] | 47 | SalesDocumentsTest | 4 | lama | |
| [ ] | 48 | SalesPpnTest | 6 | lama | |
| [ ] | 49 | SerialWarrantyTest | 5 | lama | |
| [ ] | 50 | ShiftCashOutAndDepreciationTest | 4 | lama | |
| [ ] | 51 | ShiftOtherCashMovementsTest | 3 | lama | |
| [ ] | 52 | SiteBuilderTest | 7 | BARU | |
| [ ] | 53 | SocialPostTest | 9 | BARU | |
| [ ] | 54 | StarterPackTest | 6 | BARU | |
| [ ] | 55 | StockCountTest | 3 | lama | |
| [ ] | 56 | StockTransferTest | 5 | lama | |
| [ ] | 57 | TenantAccessTest | 6 | UBAH | |
| [ ] | 58 | TenantIdIsolationTest | 1 | UBAH | |
| [ ] | 59 | ThermalReceiptTest | 3 | lama | |
| [ ] | 60 | VoidCreditSaleTest | 1 | lama | |
| [ ] | 61 | WhatsAppReminderTest | 7 | BARU | |
| [ ] | 62 | XenditQrisTest | 6 | UBAH | |
| [ ] | 63 | tests/Unit/ExampleTest | 1 | lama | |
| [ ] | 64 | tests/frontend/clientTransactionId.test.js | - | lama | node |
| [ ] | 65 | tests/frontend/offlineQueue.test.js | - | lama | node |

Total test Feature: 341 dalam 62 file.

## Ringkasan hasil (diisi Codex)

- Lolos: 
- Gagal (nama test, error, dugaan penyebab): 
- Catatan lain: 
