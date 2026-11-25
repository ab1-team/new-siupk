# Laporan UAT Live — 25 November 2026 (sesi 2)

Pengujian dilakukan di aplikasi yang benar-benar berjalan, dengan **Chrome
headed** (terlihat di desktop), bukan hanya PHPUnit. Fokus: seluruh modul utama
tenant `demo`, pusat/admin, dan siklus hidup tenant (hapus → buat ulang).

## Ringkasan hasil

| Area | Hasil |
|---|---|
| `php artisan test` (seluruh suite) | **743 passed, 13 skipped, 0 failed** |
| Tur navigasi tenant (20 link sidebar/kartu) | 20 halaman 200 |
| Sweep modul tenant (77 GET page) | **76 OK, 0×404, 0×5xx**, 1×403 (`/assets`, memang tidak diizinkan untuk role `demo.admin`) |
| Situs publik tenant | `/`, `/berita`, `/kontak`, `/halaman` = 200 |
| Central admin | login, dashboard, tenant index/detail, audit, notification feed = 200 |
| Lifecycle UI purge `demo` | sukses, redirect + flash, domain `/login` = **404** |
| Recreate `demo` via CLI | sukses, domain `/login` = **200**, login `demo.admin` = `/dashboard` |
| Tenant lain (`asta`, `kec-320630`) | tetap utuh |

## Bukti lifecycle

1. Purge lewat UI dengan mengetik kode `demo`:
   - ringkasan flash: `Tenant "Demo" dihapus permanen (292 baris data shard,
     4 tabel modul, 21 baris platform)`.
   - `http://demo.siupknext.test/login` → **404**.
2. `php artisan tenancy:recreate-demo` → tenant baru `row_id 16`.
3. Login `demo.admin` → `/dashboard`; halaman
   `/master-data/members/create`, `/simpanan`, `/lending/loans`,
   `/accounting/reports` → 200.
4. State akhir:
   - tenants: `local(1)`, `asta(4)`, `kec-320630(5)`, `demo(16)` — semuanya aktif.
   - `tenant_registry` shard: `asta(4)`, `kec-320630(5)`, `demo(16)`.
   - `demo`: 10 akun login, tabel `simp_*_t16` (4 tabel).
   - audit `tenant.purge` tercatat.

> Catatan: `row_id` demo berubah setiap recreate (15 → 16). Jangan hardcode ID;
> selalu cari lewat kode `demo`.

## Temuan penting dan perbaikannya

### 1. Kritis — konfirmasi kode salah tetap bisa menghapus (sudah diperbaiki)

Pada uji live pertama, dialog konfirmasi diketik `kode-salah`, tetapi tenant
`demo` **benar-benar terhapus**. Investigasi menemukan penyebabnya:

- `Show.vue` selalu mengirim `purgeForm.confirm_code = props.tenant.code`
  (kode yang benar), bukan teks yang diketik pengguna.
- Guard `requireText` hanya ada di UI. Server memang memakai `hash_equals`,
  tetapi yang dikirim selalu kode benar, sehingga validasi server tidak
  membuktikan apa pun.

Perbaikan:

- `useConfirm.handleConfirm()` sekarang mengembalikan **teks yang diketik**
  untuk dialog `requireText` (dialog biasa tetap `true`).
- `Show.vue` mengirim teks tersebut dan membandingkannya dengan kode tenant;
  server tetap memverifikasi dengan `hash_equals` (sumber kebenaran).
- Jika server menolak, pesan error ditampilkan lewat toast.
- Regression test baru:
  - `purge endpoint rejects wrong confirm code` (tenant tetap ada),
  - `purge endpoint deletes with exact confirm code` (tenant terhapus).
- Verifikasi live: kode salah → tombol `Hapus permanen` **disabled**, tidak ada
  request `POST /purge`; kode benar → purge berhasil.

**Aturan untuk penguji/AI:** jangan pernah menekan tombol konfirmasi hapus
dengan kode salah. Script `scripts/live-uat-01-central.mjs` sengaja hanya
memeriksa status `disabled` dan membatalkan dialog.

### 2. `/api/notifications` 403 di central (sudah diperbaiki)

Header central memanggil feed notifikasi, tetapi endpoint berada di grup tenant
(`ResolveTenant` + `EnsureSubscriptionActive`). Di host platform tidak ada
tenant, sehingga muncul 403/500.

Perbaikan:

- `ResolveTenant` melewati resolusi tenant untuk `api/notifications*` bila host
  adalah host platform.
- `EnsureMenuAccess` mengecualikan `api/notifications*`.
- `EnsureSubscriptionActive` tidak memanggil `tenant()` bila context belum
  diinisialisasi.
- Regression test: superadmin dapat memuat feed (200, `unread_count` + `items`).

Verifikasi live: feed central = **200**.

### 3. Hapus pesan website tidak berfungsi (sudah diperbaiki)

`Website/Messages/Index.vue` memakai opsi `onConfirm` yang tidak didukung
`useConfirm`, sehingga tombol hapus tidak melakukan apa-apa. Diubah menjadi
`await confirm(...)` lalu `router.delete(...)`.

## Temuan minor (belum diubah)

1. Menu **“Portal Saya”** tampil untuk `demo.admin`, tetapi `/portal` = 404
   karena akun admin belum tertaut ke data anggota (`MemberUserLink`).
   Ini bukan crash; controller menampilkan pesan 404 yang jelas. Saran:
   sembunyikan menu bila user tidak punya `member_row_id`.
2. `/assets` = 403 untuk `demo.admin`; ini pembatasan role yang wajar, bukan
   bug.
3. `/blog` dan `/contact` yang sempat diuji = 404 karena bukan route yang
   dipakai; link publik yang sebenarnya adalah `/berita` dan `/kontak`
   (keduanya 200).

## Screenshot bukti

Ada di folder ini:

- `01-tenant-dashboard.png`, `05-tenant-accounting-chart-of-accounts.png`,
  `10-tenant-accounting-reports.png`, `11-tenant-lending-loans.png`,
  `15-tenant-public-home.png`
- `central-after-fix.png`, `wrong-code-after-fix.png`
- `lifecycle-01-before-purge.png`, `lifecycle-02-typed-code.png`,
  `lifecycle-03-after-purge-index.png`
- `recreate-01-dashboard.png`, `recreate-02-accounting-reports.png`,
  `recreate-03-public-home.png`
- `bad-01-assets.png` (403 yang memang diharapkan)
- `tenant-tour-result.json`, `module-sweep-result.json` (data mentah)

## Cara mengulang

Prasyarat: Laragon berjalan, aset sudah di-build (`npm run build`), tenant
`demo` ada.

```powershell
# 1. Aman (read-only + cek guard kode salah, TIDAK menghapus)
node scripts/live-uat-01-central.mjs
node scripts/live-uat-02-tenant-tour.mjs
node scripts/live-uat-03-module-sweep.mjs

# 2. DESTRUKTIF — hanya untuk tenant demo
node scripts/live-uat-04-ui-purge.mjs
php artisan tenancy:recreate-demo

# 3. Verifikasi setelah recreate (aman)
node scripts/live-uat-05-verify-recreate.mjs
```

Semua script membuka Chrome headed dan menyimpan screenshot ke folder ini.
Jangan menjalankan langkah 2 pada tenant non-demo.
