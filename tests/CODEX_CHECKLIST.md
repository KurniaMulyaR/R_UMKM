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

## Ringkasan hasil (diisi Codex)

- Lolos: 
- Gagal (nama test, error, dugaan penyebab): 
- Catatan lain: 
