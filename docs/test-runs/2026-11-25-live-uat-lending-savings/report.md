# Laporan UAT Live — Pinjaman, Angsuran, Simpanan, Jurnal Umum, Pelaporan

**Tanggal:** 25 November 2026
**Aplikasi:** SIUPK Next (Laragon, `http://siupknext.test`)
**Tenant uji:** Tegalrejo / `kec-320630` (data migrasi paling lengkap) dan ASTA (`asta.siupknext.test`)
**Metode:** Chrome **headed** (jendela terlihat), dikendalikan lewat CDP/Playwright
**Perubahan kode:** **tidak ada saat pengujian** — pengujian hanya lewat UI aplikasi yang berjalan. Perbaikan setelah UAT dicatat di **Addendum 16**.

---

## 1. Lingkup

| Modul | Yang diuji |
|---|---|
| Pusat / platform | Login superadmin, dashboard, daftar tenant, detail tenant, impersonasi, kembali ke superadmin |
| Master data | Grup (list, pencarian, pagination, detail, anggota, form baru), anggota (list, detail, form baru) |
| Pinjaman kelompok | 5 tab tahap, detail pinjaman, penerima manfaat, jadwal 12 angsuran, posting angsuran |
| Pinjaman individu | 5 tab tahap, pengajuan, verifikasi, alokasi, pencairan, jadwal, simulasi, angsuran, kartu pinjaman, surat penyelesaian |
| Angsuran | Posting angsuran kelompok & individu, jurnal otomatis, kuitansi/thermal/matriks PDF |
| Simpanan | Daftar akun, detail, setoran, penarikan, bunga/tax preview, form buka akun |
| Jurnal umum | Posting manual, koreksi (reversal + jurnal koreksi), status, pencarian/filter |
| Pelaporan | 45 halaman GET + 26 ekspor (PDF/Excel), trial balance, neraca, laba rugi, buku besar, jurnal |

---

## 2. Ringkasan hasil

| Area | Hasil |
|---|---|
| Login & impersonasi pusat → tenant | **PASS** (ASTA dan Tegalrejo) |
| Kembali ke superadmin | **PASS** |
| Siklus pinjaman individu penuh (#182) | **PASS** — pengajuan → verifikasi → alokasi → cair → 3 angsuran → **Lunas** |
| Pinjaman kelompok (PK-8936) | **PASS** — angsuran ke-12, pinjaman menjadi lunas |
| Angsuran individu (3×) | **PASS** — jurnal, jadwal, sisa pokok konsisten |
| Simpanan setor/tarik | **PASS** (saldo 3.005.000) — **tetapi tidak masuk akuntansi** (temuan HIGH) |
| Jurnal umum posting/koreksi | **PASS dengan cacat UX** — koreksi berhasil, redirect 422 (temuan MEDIUM) |
| Pelaporan (45 halaman + 26 ekspor) | **PASS** — 43×200 halaman; 25×200 ekspor; 2 rute PDF-only memang 404; 1 ekspor 422 by design |
| Konsistensi laporan | **PASS** — trial balance debit = kredit; neraca seimbang; laporan jurnal debit = kredit |
| Perubahan kode | **Tidak ada** |

---

## 3. Pusat & manajemen tenant

1. Login `superadmin` di `http://siupknext.test/login` → `/admin`.
2. `/admin/tenants` menampilkan daftar tenant; detail `/admin/tenants/4` (ASTA) lengkap.
3. **Auto Login** membuka tab baru dan masuk sebagai admin tenant (perilaku wajar, perlu diketahui penguji).
4. Dari tenant, tombol **Return to Superadmin** mengembalikan sesi ke pusat.
5. Tenant Tegalrejo tidak punya domain sendiri; impersonasi mendarat di `http://siupknext.test/dashboard` dengan banner *Superadmin Impersonation Mode*.

Bukti: `03-central-dashboard.png`, `05-tenants.png`, `06-after-impersonate.png`, `31-back-to-central.png`, `32-central-tenant-detail.png`.

---

## 4. Master data

| Halaman | Hasil |
|---|---|
| `/master-data/groups` | 1.165 grup, pencarian + pagination berfungsi |
| `/master-data/groups/1016` | grup yang sebelumnya tanpa anggota (sekarang ditautkan bila data beneficiary tersedia) |
| `/master-data/groups/71` | 3 anggota (Saroh, Rita Sahara, Ade Suryeti), pengurus, riwayat pinjaman |
| `/master-data/members` | 2.312 anggota |
| `/master-data/members/1814` | detail anggota lengkap |
| Form create grup & anggota | render normal, field wajib tampil |

Bukti: `70-groups-list.png`, `72-group-detail.png`, `73-group-members.png`, `74-member-detail.png`, `75-group-create.png`, `76-member-create.png`.

> Catatan data migrasi: grup **0 anggota tetapi punya pinjaman** sempat ditemukan. Setelah `legacy:audit-data 5 --fix`, 75 grup ditautkan ke anggota dari data beneficiary; 3 grup yang tidak punya data anggota sama sekali tetap dilaporkan (lihat 16.8).

---

## 5. Pinjaman kelompok (Tegalrejo)

### 5.1 Tahap

| Tab | Jumlah saat diuji |
|---|---|
| Proposal | 2 |
| Verification | 5 |
| Waiting | 39 |
| Active | 16 → **15** setelah PK-8936 lunas |
| Paid Off | 11 → **12** |

### 5.2 Detail & angsuran

- Detail `/lending/loans/97`: 1 penerima manfaat, jadwal 12 angsuran.
- Form angsuran menampilkan **19 pilihan pinjaman** (hanya pinjaman aktif/sudah cair).
- Diposting angsuran **ke-12** untuk **PK-8936 (KEMBUNG, a/n Engkir)**:
  - Pokok **Rp 121.770** + Jasa **Rp 2.123** = **Rp 123.893**
  - Jurnal **2611001** (Tegalrejo)
  - PDF kuitansi/thermal/matriks: **200**
- Setelah pembayaran: pinjaman menjadi **Paid Off**; tab Active 15, Paid Off 12.

Bukti: `40-group-loans.png`, `41-group-active.png`, `41-group-paidoff.png`, `42-group-loan-detail.png`, `44-group-schedule.png`, `48-group-installment-posted.png`.

---

## 6. Pinjaman individu — siklus penuh #182

Tenant Tegalrejo, anggota **Ade Rodiah** (member #938, nomor anggota 1031, Sariwangi).

| Parameter | Nilai |
|---|---|
| Plafon | **Rp 600.000** |
| Tenor | 3 bulan |
| Bunga | 18% flat (total Rp 108.000) |
| Angsuran | **Rp 236.000/bulan** (pokok 200.000 + jasa 36.000) |

### 6.1 Tahapan yang dijalankan

1. **Pengajuan** → proposal muncul.
2. **Verifikasi** (`PATCH /verify`) → status verification.
3. **Alokasi/approve** (`PATCH /approve`) → waiting.
4. **Pencairan** (`PATCH /disburse`) dari **Kas Tunai** → active.
   - Jurnal **2611005**: **D Piutang Perorangan 600.000 / K Kas Tunai 600.000** — arah benar.
5. **Angsuran #1** Rp 236.000 → jurnal **2611006**.
6. **Angsuran #2** Rp 236.000 → jurnal **2611007**.
7. **Angsuran #3** Rp 236.000 → jurnal **2611008**; pinjaman **Lunas**.

### 6.2 Hasil akhir

- Jadwal: #1, #2, #3 semuanya **paid**.
- Status pinjaman: **Lunas**, completion date **25 Nov 2026**.
- Tab individu: **Aktif 0**, **Lunas 14** (naik dari 13).
- Jurnal pendapatan jasa perorangan: **Rp 108.000** (3 × 36.000) — cocok dengan bunga flat.
- Riwayat audit mencatat 5 langkah (pengajuan → verifikasi → alokasi → cair → selesai).

Bukti: `85-individu-verifikasi.png`, `85-individu-waiting.png`, `97-loan-apply.png`, `99-individu-apply-filled.png`, `100-individu-proposal-created.png`, `102-verified.png`, `103-allocated.png`, `104-disbursed.png`, `106-individu-installment-filled.png`, `107-individu-installment-posted.png`, `112-installment2.png`, `114-loan182-lunas.png`.

### 6.3 Simulasi & dokumen

- `/lending/simulation`: jadwal 12 bulan benar (pokok + jasa konsisten).
- Kartu pinjaman & surat penyelesaian: PDF **200**.

---

## 7. Angsuran — rekap

| Objek | Angsuran | Nominal | Jurnal | Dampak |
|---|---|---|---|---|
| ASTA, pinjaman #42 | ke-1 | Rp 120.000 (48.000 + 72.000) | **2611008 (ASTA)** | Kuitansi #11 PDF 200 |
| Tegalrejo, PK-8936 | ke-12 | Rp 123.893 (121.770 + 2.123) | **2611001** | Pinjaman **Lunas** |
| Tegalrejo, #182 | ke-1 | Rp 236.000 (200.000 + 36.000) | **2611006** | Sisa pokok 400.000 |
| Tegalrejo, #182 | ke-2 | Rp 236.000 | **2611007** | Sisa pokok 200.000 |
| Tegalrejo, #182 | ke-3 | Rp 236.000 | **2611008** | **Lunas** |

> **Penting:** nomor jurnal berurutan **per tenant**. `2611008` di ASTA dan `2611008` di Tegalrejo adalah dua entri berbeda di shard berbeda.

---

## 8. Simpanan

| Aksi | Hasil |
|---|---|
| `/simpanan` daftar akun | 11 akun |
| Detail `/simpanan/5` | saldo awal 3.000.000 |
| Setoran Rp 10.000 (ref `UAT-LIVE-001`) | saldo 3.010.000 |
| Penarikan Rp 5.000 | saldo **3.005.000** |
| `/simpanan/create` | form terbuka normal |
| `/simpanan/bunga` | 11 akun siap, preview **"WILL BE POSTED Rp 1.219.362"** (hanya dilihat, tidak diposting) |
| `/simpanan/laporan` | **kosong** untuk 2024/2025/2026 |

**Temuan HIGH:** setiap setoran/penarikan **tidak membuat jurnal akuntansi**. Akibatnya:

- saldo simpanan Rp 3.005.000 (dan total simpanan tenant ±Rp 28,7 juta) **tidak muncul di Neraca**;
- laporan **Daftar Simpanan** selalu kosong;
- COA tenant tidak punya akun kelompok `2.1.10`–`2.1.13` maupun akun bernama "Simpanan".

Bukti: `50-savings-list.png`, `51-savings-detail.png`, `52-savings-deposit.png`, `54-savings-after-deposit.png`, `83-after-withdrawal.png`, `56-bunga.png`, `57-savings-create.png`.

---

## 9. Jurnal umum

| Aksi | Hasil |
|---|---|
| `/accounting/journal-entries` | daftar + filter + pencarian |
| Form create | 42 tipe transaksi, 165 akun sumber, 58 akun tujuan |
| Posting Rp 1.000 | jurnal **2611002** |
| Koreksi nominal → Rp 1.100 | reversal **2611003** + jurnal koreksi **2611004** |
| Status | `Reversed` (2611002) dan `Reversal` (2611003), koreksi `Posted` (2611004) |
| PDF BKM/kuitansi | **200** |
| Ekspor Excel | **200** |

**Temuan MEDIUM:** setelah koreksi, jurnal **berhasil** dibuat, tetapi redirect `return back()` mendarat di halaman edit jurnal lama yang sudah di-reverse → **HTTP 422** dengan pesan *"Jurnal ini sudah pernah di-reverse."* Pengguna melihat error padahal operasi sukses (lihat `app/Http/Controllers/Accounting/JournalBrowseController.php`, `update()` sekitar baris 294; `edit()` baris 145–150 menolak entri reversed).

Bukti: `60-journal-list.png`, `61-journal-create.png`, `64-journal-posted.png`, `65-journal-list-after.png`, `67-journal-detail.png`, `90-journal-correction-filled.png`, `91-journal-corrected.png`, `93-journal-list-corrected.png`.

---

## 10. Pelaporan

### 10.1 Sweep halaman

- **45 URL GET** diuji: **43 × 200**.
- 2 × 404: `/accounting/reports/assets/fixed` dan `/accounting/reports/intangible` — keduanya **hanya tersedia sebagai PDF**, bukan halaman HTML, dan tidak ditautkan di menu. Bukan bug.
- **26 ekspor**: 25 × 200.
  - `/accounting/reports/general-ledger/pdf` = 422 tanpa parameter akun (by design); **200** dengan `?account=710`.

### 10.2 Konsistensi angka (final, Tegalrejo)

**Trial Balance**

| Keterangan | Nilai |
|---|---|
| Total Debit | **11.735.944** |
| Total Kredit | **11.735.944** |
| Laba/Rugi berjalan | 11.734.844 |

Rincian kas:

| Akun | Saldo |
|---|---|
| 1.1.01.01 Kas Tunai | **232.993** |
| 1.1.01.02 Kas Kecil | 7.613.261 |
| 1.1.01.03 Kas di Bank Ops | 1.009.990 |
| **Total kas** | **8.856.244** |

**Neraca per 30 Nov 2026**

| Komponen | Nilai |
|---|---|
| Jumlah Aset | **11.735.944** |
| Utang Jangka Pendek | 1.100 |
| Laba Rugi Berjalan (Modal) | 11.734.844 |
| **Utang + Modal** | **11.735.944** ✅ |

**Laporan jurnal:** total debit = total kredit.

**Dashboard final:** 23 kontrak pinjaman aktif, 2.312 anggota, kas/bank **8.856.244**, outstanding **167.740.699**, tunggakan **175.402.996** (350 angsuran lewat jatuh tempo). Pipeline: Proposal 2, Verification 6, Waiting 42, Active 23.

Bukti: `23-trial-balance.png`, `24-balance-sheet.png`, `25-income-statement.png`, `95-journals-report.png`, `115-final-dashboard.png`.

> Catatan: angka dashboard "active loan" menghitung **kontrak pinjaman** (termasuk beberapa pinjaman dalam satu grup), sedangkan tab pinjaman kelompok menghitung **baris grup**. Karena itu 23 kontrak ≠ 15 baris grup. Bukan inkonsistensi data.
>
> Setelah perbaikan migrasi (16.7), status header disinkronkan: **110 active, 11 rescheduled, 4 written_off, 3 completed**, tanpa `waiting`/`proposed`/`verified`/`draft` yang sudah punya tanggal cair. Snapshot dashboard di atas adalah kondisi sebelum perbaikan. Audit penuh menemukan **2.884 baris angsuran jatuh tempo** (119 pinjaman); angka 350 pada dashboard adalah subset yang tampil saat UAT.

---

## 11. Temuan & rekomendasi

| # | Prioritas | Temuan | Bukti / lokasi | Rekomendasi |
|---|---|---|---|---|
| 1 | **HIGH** | Simpanan tidak terintegrasi ke akuntansi. Setoran/penarikan tidak membuat jurnal; Daftar Simpanan kosong; saldo simpanan tidak masuk Neraca; COA tidak punya akun simpanan. | `app/Domain/Savings/Services/SavingsService.php::postTransaction()` (~348); `app/Domain/Accounting/Services/Reports/SimpananReportService.php` | Buat jurnal otomatis (D Kas / K Simpanan saat setor, sebaliknya saat tarik), tambahkan mapping COA simpanan, dan backfill saldo migrasi. |
| 2 | **MEDIUM** | Koreksi jurnal sukses, tetapi redirect `return back()` ke halaman edit entri yang sudah reversed → 422. | `JournalBrowseController::update()` (~294), `edit()` (145–150) | Redirect ke daftar jurnal (atau detail entri koreksi) dengan flash sukses. |
| 3 | **MEDIUM** | Tidak ada guard saldo kas. Pencairan Rp 600.000 dari Kas Tunai (saldo 124.993) menghasilkan **−239.007**. | Alur `PATCH /disburse` | Validasi saldo akun kas sebelum posting; atau konfirmasi eksplisit bila negatif. |
| 4 | LOW | Saldo simpanan migrasi negatif **−300.000** pada `1-001.52114-01` (setor 100.000 lalu tarik 400.000). | Data migrasi | ✅ Ditindak lanjuti: penarikan baru divalidasi; saldo historis tetap dilaporkan oleh `legacy:audit-data` tanpa diubah agar jejak audit utuh. |
| 5 | LOW | Validasi field wajib form jurnal memakai validasi native browser; tidak ada pesan inline yang terlihat. | Form jurnal | Tampilkan error inline/Toast yang jelas. |
| 6 | LOW | Inkonsistensi data migrasi: grup 0 anggota tetapi punya pinjaman; pinjaman #176 berstatus waiting tetapi riwayat `waiting→active`; 350 angsuran overdue. | Data Tegalrejo | ✅ Diperbaiki: `legacy:audit-data 5 --fix` menyinkronkan 87 status, menambah 16 riwayat status, dan menautkan 145 anggota grup; sisa 3 grup tanpa data anggota dilaporkan di 16.8. |
| 7 | INFO | Isu reversal historis ASTA masih ada; pencairan baru (#182) sudah benar (commit `63ab4af`). | — | Pantau; tidak perlu perubahan baru. |
| 8 | INFO | **Auto Login** membuka tab baru. | `/admin/tenants` | Dokumentasikan untuk penguji. |

---

## 12. Data uji yang dibuat (disclosure)

Tidak ada data yang dihapus. Semua transaksi berikut **sengaja dibuat** untuk UAT dan ditinggalkan sebagai jejak audit:

| Tenant | Objek | Nilai | Dampak |
|---|---|---|---|
| ASTA | Angsuran ke-1 pinjaman #42 | Rp 120.000 | Jurnal **2611008 (ASTA)**, kuitansi #11 |
| Tegalrejo | Angsuran ke-12 PK-8936 (KEMBUNG/Engkir) | Rp 123.893 | Jurnal **2611001**; pinjaman **Lunas** |
| Tegalrejo | Pinjaman individu **#182** (Ade Rodiah) | Rp 600.000 / 3 bln | Jurnal **2611005–2611008**; **Lunas** 25 Nov 2026 |
| Tegalrejo | Simpanan akun #5 | +10.000 / −5.000 | Saldo **3.005.000**, ref `UAT-LIVE-001` |
| Tegalrejo | Jurnal manual | 1.000 → koreksi 1.100 | **2611002** (reversed) + **2611003** (reversal) + **2611004** (koreksi) |

**State akhir yang diverifikasi:**

- Pinjaman individu aktif: **0**; lunas: **14**.
- Pinjaman kelompok aktif: **15**; lunas: **12**.
- Kas Tunai: **232.993** (positif kembali setelah 3 angsuran).
- Trial balance & neraca: **seimbang**.
- Jurnal Tegalrejo: 8 entri (2611001–2611008), semua `Posted` kecuali 2611002 `Reversed` dan 2611003 `Reversal`.

Jika ingin mengembalikan tenant ke kondisi "bersih", opsi yang disarankan adalah **recreate/purge tenant migrasi** (bukan menghapus jurnal satu per satu), karena reversal angsuran akan membuat jadwal pembayaran dan akuntansi tidak sinkron.

---

## 13. Bukti screenshot

Semua screenshot ada di folder ini (55 file):

- **Pusat:** `03-central-dashboard.png`, `05-tenants.png`, `06-after-impersonate.png`, `31-back-to-central.png`, `32-central-tenant-detail.png`
- **Grup:** `40-group-loans.png`, `41-group-active.png`, `41-group-paidoff.png`, `42-group-loan-detail.png`, `44-group-schedule.png`, `48-group-installment-posted.png`
- **Individu:** `09-member-loans.png`, `85-individu-verifikasi.png`, `85-individu-waiting.png`, `97-loan-apply.png`, `99-individu-apply-filled.png`, `100-individu-proposal-created.png`, `102-verified.png`, `103-allocated.png`, `104-disbursed.png`, `106-individu-installment-filled.png`, `107-individu-installment-posted.png`, `112-installment2.png`, `114-loan182-lunas.png`
- **Master data:** `70-groups-list.png`, `72-group-detail.png`, `73-group-members.png`, `74-member-detail.png`, `75-group-create.png`, `76-member-create.png`
- **Simpanan:** `50-savings-list.png`, `51-savings-detail.png`, `52-savings-deposit.png`, `54-savings-after-deposit.png`, `83-after-withdrawal.png`, `56-bunga.png`, `57-savings-create.png`
- **Jurnal:** `60-journal-list.png`, `61-journal-create.png`, `64-journal-posted.png`, `65-journal-list-after.png`, `67-journal-detail.png`, `80-general-ledger.png`, `90-journal-correction-filled.png`, `91-journal-corrected.png`, `93-journal-list-corrected.png`, `95-journals-report.png`
- **Laporan akhir:** `23-trial-balance.png`, `24-balance-sheet.png`, `25-income-statement.png`, `115-final-dashboard.png`
- **Tindak lanjut akuntansi simpanan (25 Nov 2026):** `116-savings-accounts-after-accounting.png`, `117-savings-deposit-cash-selector.png`, `118-savings-journals-after-accounting.png`; status verifikasi mesin: `ui-verification.json` (semua `true`).

---

## 14. Cara mengulang

Prasyarat: Laragon berjalan, aset sudah di-build, tenant `asta` dan `kec-320630` ada.

1. Buka Chrome dengan remote debugging:
   ```powershell
   & "C:\Program Files\Google\Chrome\Application\chrome.exe" `
     --remote-debugging-port=9222 `
     --user-data-dir="$env:LOCALAPPDATA\Temp\opencode\chrome-live-profile"
   ```
2. Login pusat: `http://siupknext.test/login` → `superadmin` / `password`.
3. Buka `/admin/tenants`, klik **Auto Login** pada tenant yang diuji.
4. Jalankan skenario pada laporan ini. Screenshot disimpan ke folder ini.

> Pengujian ini memakai driver Playwright CDP di luar repo (`%LOCALAPPDATA%\Temp\opencode\drive.mjs`), sehingga **tidak ada file aplikasi yang berubah**.

---

## 15. Kesimpulan

Alur bisnis utama **berjalan end-to-end**: pinjaman kelompok dan individu dari pengajuan sampai lunas, angsuran membentuk jurnal dengan arah benar, jurnal umum dapat diposting dan dikoreksi, serta laporan keuangan **seimbang**.

Dua hal yang perlu diprioritaskan sebelum produksi:

1. **Integrasi simpanan → akuntansi** (HIGH) — tanpa ini, Neraca dan Daftar Simpanan tidak mencerminkan dana simpanan anggota.
2. **Redirect setelah koreksi jurnal** (MEDIUM) — operasi sukses tetapi pengguna melihat error 422.

Guard saldo kas (MEDIUM) juga disarankan agar pencairan tidak menghasilkan saldo kas negatif.

---

## 16. Addendum — tindak lanjut perbaikan (25 November 2026)

Semua temuan **HIGH** dan **MEDIUM** pada bagian 11 sudah diperbaiki, ditambah temuan **LOW #5** (validasi form jurnal). Temuan **LOW #4** dan **LOW #6** sudah ditindak lanjuti: anomali migrasi yang deterministik diperbaiki, sedangkan anomali finansial historis tetap dilaporkan agar jejak audit tidak hilang.

### 16.1 Integrasi simpanan → akuntansi (HIGH #1)

- Ditambahkan `App\Domain\Savings\Services\SavingsAccountingService` sebagai jembatan double-entry:
  - setoran / setoran awal / koreksi masuk: **D Kas/Bank, K Simpanan**;
  - penarikan / koreksi keluar / tutup rekening: **D Simpanan, K Kas/Bank**;
  - bunga: **D Beban Bunga Simpanan, K Simpanan**;
  - pajak bunga: **D Simpanan, K Utang Pajak**;
  - biaya admin / buka buku: **D Simpanan, K Pendapatan Usaha Lainnya**.
- COA baru: `2.1.10.01 Simpanan Pokok`, `2.1.11.01 Simpanan Wajib`, `2.1.12.01 Simpanan Sukarela`, `2.1.13.01 Simpanan Berjangka`, dan `5.1.08.02 Beban Bunga Simpanan` (beserta akun induk level 3).
- Mapping kategori: `pokok` → `2.1.10.01`; `wajib`/`program` → `2.1.11.01`; `sukarela`/`umum`/`lainnya` → `2.1.12.01`; `berjangka`/`deposito` → `2.1.13.01`; `utang` tetap ke `2.1.05.01`. Mapping dapat dioverride lewat setting `savings.account.<kategori>`.
- `SavingsService::openAccount()`, `postTransaction()`, dan `postInterest()` sekarang memposting jurnal di dalam transaksi DB yang sama.
- Pembatalan proses bunga (`voidInterestRun()`) sekarang membuat **jurnal pembalik** untuk setiap jurnal bunga/pajak/admin yang terkait sebelum mutasi dihapus, sehingga jurnal posted tidak hilang dan saldo akuntansi tetap konsisten.
- Form buka rekening dan form setoran/penarikan memiliki pilihan **Sumber Kas/Bank**; default `1.1.01.01 Kas Tunai`.
- `SimpananReportService` hanya memakai akun `is_postable` dan tidak lagi menyembunyikan akun yang dibuat setelah tanggal laporan, sehingga saldo hasil backfill muncul di periode historis.

### 16.2 Backfill dan carry-forward Tegalrejo (tenant 5)

Perintah baru:

```powershell
php artisan savings:sync-accounting 5 --backfill --from=2026-11-25
php artisan savings:sync-accounting 5 --carry-forward --through=2026
```

Hasil:

- 11 rekening simpanan, 14 mutasi historis, **14 jurnal posted**, 0 gagal.
- Dua mutasi UAT 25 Nov 2026 memakai Kas Tunai; mutasi sebelumnya memakai offset `3.1.02.01 Modal Lain-lain` agar kas tidak bertambah dua kali.
- Carry-forward menulis saldo awal:
  - 2025: **Rp 13.841.330** (dari saldo akhir 2024);
  - 2026: **Rp 28.664.453** (dari saldo akhir 2025).
- Daftar Simpanan:
  - 2024: closing **Rp 13.841.330**;
  - 2025: closing **Rp 28.664.453**;
  - 2026: opening **Rp 28.664.453**, mutasi **+10.000 / −5.000**, closing **Rp 28.669.453**.
- Trial balance 2026-11 tetap seimbang: debit = kredit **Rp 40.405.397**; saldo Simpanan Sukarela **Rp 28.669.453**; offset Modal Lain-lain **−Rp 28.664.453**; Neraca seimbang.
- Perintah bersifat idempotent: menjalankan ulang melaporkan `dilewati (opening sudah ada)` dan tidak membuat jurnal/opening ganda.
- ASTA (tenant 4) dan Demo (tenant 16) tidak memiliki rekening/mutasi simpanan, sehingga tidak perlu backfill.

Backup database sebelum perubahan: `%LOCALAPPDATA%\Temp\opencode\siupknext_shard_before_savings_fix.sql`.

### 16.3 Redirect koreksi jurnal (MEDIUM #2)

`JournalBrowseController::update()` sekarang redirect ke `accounting.journal-entries.index` dengan filter `from`/`to` = tanggal koreksi, bukan `back()` ke form edit yang sudah reversed. `JournalEditTest` tetap lulus 8 test.

### 16.4 Guard saldo kas (MEDIUM #3)

`LoanService::disburse()` mengunci baris akun kas (`lockForUpdate`) dan menolak pencairan bila saldo kas/bank pada tanggal cair lebih kecil dari kebutuhan. Guard hanya aktif bila akun kas sudah memiliki jurnal posted atau saldo awal, sehingga tenant/data uji yang belum punya riwayat kas tidak terhenti. Kasus live Kas Tunai dengan saldo tidak cukup tetap ditolak.

### 16.5 Validasi form jurnal (LOW #5)

Form Create/Edit jurnal memakai `novalidate` agar validasi HTML5 tidak memblokir submit; error server sekarang tampil inline di field terkait.

### 16.6 Regression test

- `tests/Feature/Savings/SavingsAccountingTest.php` — 4 test / 40 assertion: jurnal setoran/penarikan seimbang, backfill memakai offset, carry-forward multi-tahun tanpa menyentuh akun utang lain, serta pembatalan proses bunga membuat jurnal pembalik dan mengembalikan saldo.
- `tests/Feature/Lending/LoanLifecycleTest.php` — test baru penolakan pencairan saat saldo kas tidak cukup.
- `tests/Feature/Accounting/JournalEditTest.php` — 8 test redirect/edit koreksi.
- `tests/Feature/Migration/LegacyMigrationAnomalyRepairTest.php` — 4 test / 28 assertion: audit saldo negatif, grup tanpa anggota, status/riwayat tidak konsisten, overdue; repair idempotent; dry-run tidak menulis.
- `tests/Feature/Migration/LegacyLendingInstallmentSystemTest.php` — tambahan test promosi status pinjaman yang sudah cair dan preservasi status terminal.
- `tests/Feature/Savings` + `tests/Feature/Accounting`: **83 test lulus (549 assertions)**.
- Seluruh `tests/Feature/Migration`: **33 passed (230 assertions)**.
- Full suite: **754 passed, 13 skipped, 10.276 assertions**. Termasuk seluruh test Lending, Savings, Accounting, dan Migration.
- Build frontend (`npm run build`) dan `php vendor/bin/pint --dirty` lulus.
- Verifikasi UI live Tegalrejo (Playwright): daftar simpanan menampilkan total **Rp 28.669.453**; modal setoran memiliki field **Sumber Kas/Bank** dengan default **Kas Tunai**; daftar jurnal menampilkan jurnal simpanan berstatus **posted**. Bukti: `116-savings-accounts-after-accounting.png`, `117-savings-deposit-cash-selector.png`, `118-savings-journals-after-accounting.png`, dan `ui-verification.json`.

### 16.7 Perbaikan migrasi (LOW #4 & #6)

**Akar masalah yang diperbaiki**

- `LegacyLendingNormalizer` sekarang mempromosikan pinjaman berstatus `W`/`P`/`V`/`T` menjadi `active` bila `tgl_cair` sudah ada. Status terminal (`completed`, `written_off`, `rescheduled`) tetap dipertahankan.
- `LegacyLoanLoader` menambahkan tahap riwayat status terminal (`completed`/`written_off`/`rescheduled`) setelah tahap `active`, sehingga status header dan riwayat tidak lagi bertentangan.
- Ditambahkan `App\Domain\Migration\Audit\LegacyMigrationAnomalyRepairer` dan command:

```powershell
php artisan legacy:audit-data 5
php artisan legacy:audit-data 5 --fix --dry-run
php artisan legacy:audit-data 5 --fix
```

Command ini mengaudit saldo simpanan negatif, grup yang punya pinjaman tetapi tidak punya anggota aktif, status pinjaman vs riwayat terakhir, dan angsuran jatuh tempo. Mode `--fix` hanya memperbaiki relasi yang bisa dibuktikan dari data sumber:

- menautkan `group_members` dari `loan_beneficiaries` untuk pinjaman kelompok;
- menyinkronkan status pinjaman yang sudah cair tetapi masih `waiting`/`proposed`/`verified`/`draft`;
- menambahkan riwayat status terminal yang belum ada.

**Hasil pada Tegalrejo (tenant 5)**

- 145 baris `group_members` ditambahkan; 75 grup yang sebelumnya 0 anggota aktif sekarang memiliki anggota.
- 87 status pinjaman disinkronkan ke `active`.
- 16 riwayat status terminal ditambahkan.
- Pinjaman **#176** (`PI-140707`) sekarang berstatus `active`, konsisten dengan riwayat `waiting → active`.
- Status pinjaman akhir: **110 active, 11 rescheduled, 4 written_off, 3 completed**; tidak ada lagi `waiting`/`proposed`/`verified`/`draft` yang sudah punya tanggal cair.
- Audit ulang: status/riwayat mismatch **0**.
- Perintah bersifat idempotent; `--fix --dry-run` kedua melaporkan 0 calon perbaikan.
- Backup sebelum perbaikan: `%LOCALAPPDATA%\Temp\opencode\siupknext_shard_before_anomaly_repair.sql`.
- Bukti audit before/after: `migration-repair.json`.

### 16.8 Sisa anomali & keputusan bisnis

- **LOW #4 — saldo simpanan negatif:** 1 rekening, `1-001.52114-01`, saldo **−300.000**. Penarikan baru sudah dicegah melebihi saldo (`allow_negative_balance=false`). Saldo historis **tidak** ditulis naik secara otomatis karena akan memfabrikasi setoran; keputusan yang tersedia adalah penagihan/penyetoran anggota atau write-off dengan persetujuan bisnis. Command audit terus melaporkannya.
- **LOW #6 — 3 grup tanpa data anggota:** `32063020050036` (DEDERUK), `32063020030287` (kb Abdul Rohman), dan `32063020070164` (kb Yudha Darmadi). Pinjaman kelompoknya ada, tetapi sumber legacy tidak memiliki baris `pinjaman_anggota`/beneficiary untuk grup tersebut, sehingga anggota tidak bisa ditautkan tanpa mengarang data orang. Command audit melaporkannya setiap kali dijalankan.
- **Angsuran jatuh tempo:** audit penuh menemukan **2.884 baris** pada **119 pinjaman** dengan sisa **Rp 1.685.073.155**. Setelah status pinjaman disinkronkan, ini adalah tunggakan historis yang sah, bukan lagi efek status `waiting`/`proposed`; keputusan penagihan/aging ada di ranah bisnis. Angka 350 di dashboard UAT adalah subset yang tampil saat itu.
- **INFO**: Auto Login membuka tab baru — bukan bug, cukup didokumentasikan untuk penguji.
