# Panduan Pengujian Aman (untuk manusia & agen AI)

Dokumen ini wajib dibaca sebelum melakukan pengujian yang menyentuh data tenant.
Tujuannya: pengujian berulang (create → uji → hapus → create lagi) tidak pernah
meninggalkan data rusak dan tidak pernah menghapus tenant yang salah.

## 1) Aturan wajib

1. **Jangan pernah** menjalankan `migrate:fresh`, `db:wipe`, atau `DROP DATABASE`
   pada database yang namanya tidak berakhiran `_test` / tidak mengandung `test`.
   Test suite sudah memaksa ini lewat `BuildsTenantTestDatabase`.
2. **Jangan menghapus tenant lewat SQL manual.** Satu-satunya jalur resmi:
   - UI: **Admin → Tenant → Detail → Hapus Tenant** (wajib mengetik kode tenant), atau
   - CLI: `php artisan tenancy:purge {code}`.
3. Untuk tenant demo, gunakan **satu perintah reset** (idempotent):
   `php artisan tenancy:recreate-demo`.
4. Sebelum aksi destruktif di luar tenant demo, **backup** kedua database:
   ```bash
   mysqldump ... siupk_platform  > backup/platform-$(date +%F).sql
   mysqldump ... siupk_shard     > backup/shard-$(date +%F).sql
   ```
5. Tenant yang bukan `demo` **tidak boleh** dihapus tanpa `--force` (allowlist
   `TENANCY_PURGE_ALLOWLIST`, default `demo`).

## 2) Reset cepat tenant demo

```bash
php artisan tenancy:recreate-demo
```

Efek:
- menghapus tenant `demo` (jika ada) melalui `TenantPurgeService`,
- membuat ulang tenant + COA + fiscal period + role + akun login,
- memasang domain `demo.siupknext.test`,
- mencetak kredensial di akhir.

Perintah ini aman diulang berkali-kali. Contoh output:

```
Tenant [demo] siap dipakai (row_id 12).
  URL      : http://demo.siupknext.test/login
  Username : demo.admin
  Password : Demo#2026! (semua akun role memakai password ini)
```

Nilai default bisa diubah lewat `.env`:
`TENANCY_DEMO_DOMAIN`, `TENANCY_DEMO_DISTRICT_CODE`, `TENANCY_DEMO_PASSWORD`,
`TENANCY_DEMO_NAME`. Jika `TENANCY_DEMO_PASSWORD` tidak diisi, default
`Demo#2026!` yang dipakai.

## 3) Menghapus tenant selain demo

```bash
# 1. Lihat ringkasan tanpa mengubah data
php artisan tenancy:purge {code} --dry-run

# 2. Hapus (interaktif, wajib konfirmasi)
php artisan tenancy:purge {code} --force
```

Arti flag:
| Flag | Fungsi |
|---|---|
| `--dry-run` | Hitung baris/tabel yang akan dihapus, tidak mengeksekusi |
| `--force` | Lewati allowlist + konfirmasi interaktif (wajib di production) |

Yang dihapus:
- semua baris shard yang punya kolom `tenant_id`,
- semua tabel modul per tenant berakhiran `_t{row_id}` (mis. `simp_*_t12`),
- baris `tenant_registry` berdasarkan `id` **dan** `code` (ini yang dulu tertinggal),
- semua baris platform yang punya `tenant_id` (users, invoices, subscriptions, dll.),
- baris `tenants` itu sendiri,
- cache `PublicSiteResolver` di-flush.

Setelah itu kode tenant bisa langsung dipakai lagi untuk membuat tenant baru.

## 4) Ekspektasi perilaku setelah tenant dihapus

| URL | Hasil |
|---|---|
| `http://<domain-tenant>/` | Halaman marketing vendor (`Home`) — bukan 500 |
| `http://<domain-tenant>/login` | **404** (domain tidak lagi milik tenant aktif) |
| `http://<domain-tenant>/dashboard` | 403/404 (middleware tenant menolak) |
| Domain pusat (`APP_URL`, `SITE_PLATFORM_HOSTS`) | Tetap 200 |

## 4b) Tentang test Playwright di `tests/e2e`

Folder `tests/e2e` adalah kumpulan audit lama dan **tidak semuanya aman**:

- `tenancy_live.spec.ts` default-nya menargetkan tenant **`asta`** dan melakukan
  perubahan (suspend/aktifkan, ganti password, dsb).
- Beberapa spec memakai `localhost:56586` (butuh `php artisan serve --port=56586`)
  dan akun seed lama (`dev`) yang belum tentu ada.

**Jangan** menjalankan `npx playwright test` secara membabi buta pada data nyata.
Untuk pengujian siklus hidup tenant, gunakan:

```bash
node scripts/uat-tenant-purge.mjs
```

atau override target ke tenant demo:

```bash
$env:E2E_TENANT_URL="http://demo.siupknext.test"
$env:E2E_TENANT_CODE="demo"
$env:E2E_TENANT_NAME="Demo"
```

Test backend resmi yang aman (memakai database `_test`):

```bash
php artisan test
```

## 4c) Live UAT ber-Chrome (headed)

Script di `scripts/` membuka Chrome yang terlihat di desktop dan menyimpan
screenshot ke `docs/test-runs/2026-11-25-live-uat/`. Urutannya:

| Script | Sifat | Isi |
|---|---|---|
| `live-uat-01-central.mjs` | aman | login superadmin, tenant index/detail, cek tombol hapus **disabled** saat kode salah (tidak pernah menekan tombol hapus) |
| `live-uat-02-tenant-tour.mjs` | aman | login `demo.admin`, tur 20 link sidebar/kartu + situs publik |
| `live-uat-03-module-sweep.mjs` | aman | sweep 77 halaman GET modul tenant (master data, simpanan, pinjaman, akuntansi, akses, website, dll.) |
| `live-uat-04-ui-purge.mjs` | **DESTRUKTIF** | menghapus tenant `demo` lewat UI dengan kode benar; **hanya untuk demo** |
| `live-uat-05-verify-recreate.mjs` | aman | verifikasi login + modul setelah `tenancy:recreate-demo` |

Alur lifecycle yang benar:

```powershell
node scripts/live-uat-04-ui-purge.mjs
php artisan tenancy:recreate-demo
node scripts/live-uat-05-verify-recreate.mjs
```

**Guard konfirmasi (penting):** teks yang diketik pengguna sekarang dikirim ke
server, dan server memverifikasi dengan `hash_equals`. Jangan pernah menguji
dengan cara menekan tombol hapus memakai kode salah. Script 01 sengaja hanya
memeriksa status `disabled`. Jika tombol aktif saat kode salah, itu regresi —
batalkan dialog dan laporkan.

## 5) Jika provisioning gagal

Sejak perbaikan ini, `TenantRegistrationService::register()` **membatalkan
seluruh perubahan** saat gagal (tenant, placement, registry, data shard).
UI menampilkan pesan error dan form tetap terisi (password dikosongkan).

Artinya: kegagalan tidak lagi meninggalkan tenant `provisioning_failed` yang
menghalangi percobaan berikutnya. Cukup perbaiki penyebabnya lalu submit lagi.

## 6) Checklist sebelum menyerahkan hasil uji

- [ ] Tenant demo berstatus `active`, punya `provisioned_at`.
- [ ] `SELECT COUNT(*) FROM tenant_registry WHERE code='demo'` = 1.
- [ ] Login `demo.admin` berhasil ke `/dashboard`.
- [ ] `http://demo.siupknext.test/login` = 200.
- [ ] Setelah purge: domain demo `/login` = 404, `tenant_registry` = 0 baris.
- [ ] Buat ulang dengan kode yang sama berhasil (tanpa `Duplicate entry`).
- [ ] Kode konfirmasi salah **tidak** mengaktifkan tombol hapus dan **tidak**
      mengirim request purge.
- [ ] Feed notifikasi central (`/api/notifications`) = 200, bukan 403.
- [ ] Tidak ada file SQL/backup yang tertinggal di folder publik.

## 7) Perintah verifikasi cepat

```bash
php artisan tenancy:purge demo --dry-run
php artisan tenancy:recreate-demo --password="Demo#2026!"
php artisan test --filter="TenantPurgeTest|UnknownTenantLoginTest"
```

## 8) Yang belum ditangani otomatis (catat di laporan)

- File media PublicSite di `storage/app/public/...` tidak dihapus oleh purge
  (hanya database).
- Tabel `outbox` tidak punya kolom `tenant_id`; bila sinkronisasi eksternal
  aktif, periksa payload-nya secara manual.
- Purge hanya membersihkan placement yang sedang aktif/read_only/switching.
  Placement historis di shard lain (jika ada) harus diperiksa manual.
- Tidak ada fitur restore/soft-delete. Penghapusan bersifat permanen.
