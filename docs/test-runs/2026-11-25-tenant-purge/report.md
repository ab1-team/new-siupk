# UAT — Purge & Recreate Tenant Demo (25 Nov 2026)

Alur yang diuji di aplikasi live (`http://siupknext.test`, tenant `http://demo.siupknext.test`):

1. Login superadmin.
2. Buka **Admin → Tenant → Demo**.
3. Klik **Hapus Tenant**.
4. Dialog meminta ketik kode tenant. Tombol **Hapus permanen** disabled saat kode salah.
5. Ketik `demo` → tombol aktif → konfirmasi.
6. Tenant hilang dari daftar; `http://demo.siupknext.test/login` → **404**.
7. `php artisan tenancy:recreate-demo --password="Demo#2026!"` membuat ulang tenant.
8. `http://demo.siupknext.test/login` → **200**, login `demo.admin` → `/dashboard`.

## Hasil

| Langkah | Hasil |
|---|---|
| Purge via UI | Berhasil, redirect ke daftar tenant |
| Guard ketik kode | Disabled saat salah, aktif saat `demo` |
| Domain setelah purge | HTTP 404 |
| Recreate via command | Berhasil, row_id baru |
| Domain setelah recreate | HTTP 200 |
| Login `demo.admin` | Berhasil → `/dashboard` |
| Tenant lain (`asta`, `kec-320630`) | Tidak tersentuh |

## Kredensial hasil reset

```
URL      : http://demo.siupknext.test/login
Username : demo.admin
Password : Demo#2026!
```

Semua akun role (`demo.kasir`, `demo.verifikator`, dst.) memakai password yang sama.
Ganti password melalui UI tenant jika diperlukan.

## Bukti

Screenshot ada di folder ini (`01`–`10`), ringkasan langkah di `result-purge.json`.

## Catatan perbaikan tambahan

Ditemukan dialog konfirmasi ter-render dua kali (dari layout dan dari halaman) pada
beberapa halaman. Duplikasi dihapus dari `Admin/Tenants/Show.vue`,
`Admin/Users/Index.vue`, `Savings/Show.vue`, dan `Savings/Interest.vue`; sekarang
hanya layout yang merender `AppConfirmDialog` satu kali.
