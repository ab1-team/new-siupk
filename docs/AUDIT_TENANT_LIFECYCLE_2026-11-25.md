# Audit Siklus Hidup Tenant — 25 Nov 2026

Konteks: setelah 5 putaran audit, pengujian ulang (hapus → buat ulang tenant demo)
masih menemukan masalah. Audit ini fokus pada **sumber masalah yang berulang**:
tidak adanya jalur resmi penghapusan tenant dan tidak adanya rollback provisioning.

## Ringkasan temuan

| # | Tingkat | Temuan | Dampak | Status |
|---|---|---|---|---|
| 1 | **P0** | Tidak ada fitur/route hapus tenant. Pembersihan manual tidak menyentuh `tenant_registry` (tabel ini tidak punya kolom `tenant_id`). | Buat ulang tenant dengan kode sama gagal: `SQLSTATE[23000] Duplicate entry 'demo' for key 'tenant_registry.tenant_registry_code_unique'` → HTTP 500. | **Diperbaiki** |
| 2 | **P0** | `TenantRegistrationService::register()` tidak rollback saat provisioning gagal. | Baris `tenants` (`provisioning_failed`), `tenant_placements`, dan data shard setengah jadi tertinggal; percobaan berikutnya terhalang. | **Diperbaiki** |
| 3 | **P0** | Domain tenant yang sudah dihapus tetap menampilkan form login (HTTP 200). | Domain “hantu” terlihat aktif; membingungkan penguji dan berpotensi phishing. | **Diperbaiki** |
| 4 | **P1** | Kegagalan provisioning mengembalikan halaman 500 mentah. | Penguji/AI tidak tahu apa yang harus diperbaiki; form harus diisi ulang. | **Diperbaiki** |
| 5 | **P1** | Tidak ada pagar untuk operasi destruktif oleh agen penguji. | Satu perintah salah bisa menghapus tenant produksi. | **Diperbaiki** |
| 6 | **P1** | Dokumentasi `docs/CUSTOM_DOMAIN_RUNBOOK.md` menyebut `tenant_registry.metadata`, padahal kolom itu tidak ada; domain disimpan di `tenants.metadata` (DB platform). | Operator menjalankan query yang gagal, salah diagnosis. | **Diperbaiki** |
| 7 | **P2** | Cache `PublicSiteResolver` bisa menyajikan host lama setelah tenant dihapus. | Domain tenant terhapus masih “hidup” hingga 300 detik. | **Diperbaiki** (flush di dalam purge) |
| 8 | **P2** | Tidak ada perintah reset demo yang deterministik. | Setiap pengujian memakai langkah manual yang berbeda-beda. | **Diperbaiki** |

## Perubahan yang dibuat

### Backend
- `app/Tenancy/Services/TenantPurgeService.php` — satu-satunya jalur hapus tenant:
  - enumerasi tabel shard/platform yang punya `tenant_id`,
  - drop tabel modul `*_t{row_id}`,
  - hapus `tenant_registry` berdasarkan `id` **dan** `code`,
  - hapus baris `tenants`,
  - flush cache `PublicSiteResolver`,
  - `inspect()` untuk dry-run.
- `app/Services/TenantRegistrationService.php` — rollback penuh lewat
  `TenantPurgeService` bila provisioning gagal.
- `app/Http/Controllers/Admin/TenantController.php` — `purge()` dengan validasi
  ketik-ulang kode tenant + audit log; `store()` menangkap error dan redirect
  dengan pesan (bukan 500).
- `app/Http/Controllers/AuthController.php` — `/login` pada host yang bukan
  platform dan bukan milik tenant aktif → 404.
- `routes/web.php` — `POST /admin/tenants/{tenant}/purge` (`admin.tenants.purge`).
- `app/Console/Commands/PurgeTenantCommand.php` — `tenancy:purge` dengan
  `--dry-run`, `--force`, allowlist, dan guard production.
- `app/Console/Commands/RecreateDemoTenantCommand.php` — `tenancy:recreate-demo`,
  idempotent, mencetak kredensial.
- `config/tenancy.php` — `purge_allowlist`, `demo_reset`.

### Frontend
- `resources/js/Components/AppConfirmDialog.vue` + `composables/useConfirm.js` —
  dukungan konfirmasi “ketik teks” (`requireText`); tombol konfirmasi disabled
  sampai teks cocok.
- `resources/js/Pages/Admin/Tenants/Show.vue` — zona berbahaya **Hapus Tenant**
  dengan konfirmasi mengetik kode tenant.

### Dokumentasi
- `docs/TESTING_SAFETY.md` (baru) — panduan untuk manusia/AI penguji.
- `docs/CUSTOM_DOMAIN_RUNBOOK.md` — perbaikan referensi skema domain.

## Test regresi

`tests/Feature/Admin/TenantPurgeTest.php`
- purge menghapus baris platform, placement, user, registry, dan tabel modul;
- **kode tenant bisa dipakai ulang** setelah purge (kasus `Duplicate entry`);
- provisioning gagal → tidak ada orphan tenant/placement/registry;
- `tenancy:recreate-demo` dua kali berturut-turut berhasil.

`tests/Feature/Auth/UnknownTenantLoginTest.php`
- domain tak terdaftar `/login` → 404;
- host platform tetap 200;
- domain tenant aktif menampilkan login.

Jalankan:

```bash
php artisan test --filter="TenantPurgeTest|UnknownTenantLoginTest"
```

## Validasi live (25 Nov 2026)

Alur penuh diuji pada aplikasi berjalan, bukan hanya test suite:

1. `tenancy:purge demo --dry-run` → 289 baris shard, 4 tabel modul, 23 baris platform.
2. `tenancy:purge asta` → ditolak allowlist (tenant non-demo aman).
3. Purge lewat UI (tombol **Hapus Tenant**) → tenant hilang, domain `/login` = 404.
4. `tenancy:recreate-demo` → tenant baru (row_id baru), registry bersih, domain 200.
5. Login `demo.admin` → `/dashboard` berhasil.
6. Tenant lain (`asta`, `kec-320630`) tetap utuh.

Bukti ada di `docs/test-runs/2026-11-25-tenant-purge/`.

Selain itu ditemukan dan diperbaiki: `AppConfirmDialog` ter-render dua kali pada
halaman Tenant Detail, Admin Users, dan dua halaman Simpanan (layout + halaman).
Duplikasi di halaman dihapus sehingga dialog hanya satu.

## Risiko yang tersisa (belum otomatis)

1. **File media** PublicSite di storage tidak ikut dihapus.
2. **Tabel `outbox`** tidak punya `tenant_id`; payload untuk tenant terhapus
   harus diperiksa manual bila sinkronisasi aktif.
3. **Placement historis** di shard lain tidak disentuh (hanya placement
   aktif/read_only/switching).
4. **Tanpa backup otomatis** sebelum purge; lakukan dump manual untuk tenant
   non-demo.
5. Purge tidak transaksional lintas database (DDL MySQL auto-commit). Jika
   gagal di tengah, jalankan ulang perintah yang sama — operasinya idempotent.
6. Test berjalan di SQLite; perilaku DDL MySQL sebaiknya diverifikasi sekali di
   staging.

## Rekomendasi berikutnya

- Tambahkan `--backup` pada `tenancy:purge` (dump sebelum hapus).
- Job pembersihan file media per tenant.
- Soft-delete + restore window (opsional, tergantung kebijakan retensi).
- Tambahkan `tenancy:doctor` untuk memverifikasi konsistensi
  `tenants` ↔ `tenant_registry` ↔ `tenant_placements` setelah operasi manual.

## Tindak lanjut live UAT (25 Nov 2026, sesi 2)

Uji live ber-Chrome menemukan satu bug kritis yang tidak tertangkap test suite:
dialog konfirmasi menerima kode salah, tetapi `Show.vue` selalu mengirim kode
yang benar dari props, sehingga tenant `demo` terhapus. Perbaikannya:

- `useConfirm` mengembalikan teks yang benar-benar diketik untuk dialog
  `requireText`;
- `Show.vue` mengirim teks tersebut dan membandingkannya ulang;
- server tetap memakai `hash_equals` sebagai penentu akhir;
- ditambah dua regression test HTTP (kode salah ditolak, kode benar menghapus).

Temuan lain yang diperbaiki: feed `/api/notifications` 403 di central (bypass
`ResolveTenant`/`EnsureSubscriptionActive` untuk host platform, plus pengecualian
`EnsureMenuAccess`), dan tombol hapus pesan website yang memakai `onConfirm`
tidak didukung.

Hasil akhir: 743 test lulus, 0 gagal; sweep 77 halaman tenant tanpa 404/5xx;
purge UI -> 404 -> recreate -> login 200; `asta` dan `kec-320630` utuh. Detail
dan screenshot ada di `docs/test-runs/2026-11-25-live-uat/report.md`.

Sisa minor: menu "Portal Saya" tampil untuk admin yang belum tertaut anggota
(`/portal` 404 dengan pesan jelas). Disarankan sembunyikan menu berdasarkan
`member_row_id`.
