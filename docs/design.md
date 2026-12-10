# design.md — new-siupk

Dokumen ini mengikat pekerjaan UI di repo ini. Isinya diturunkan dari implementasi yang
berjalan (`resources/css/app.css`) plus aturan kepadatan kontrol yang disepakati owner,
bukan arah visual baru.

## 1. Konteks

new-siupk adalah sistem informasi unit pengelola keuangan: pinjaman, angsuran, akuntansi,
pelaporan, tagihan. Penggunanya kasir dan pengurus unit yang bekerja berjam-jam dengan tabel
angka dan formulir panjang. Layar utama: dashboard, pinjaman, angsuran, jurnal, laporan.

Konsekuensi: kepadatan tinggi, permukaan tenang, angka menonjol, warna hanya untuk makna.
Ini aplikasi operasional (mode *Operate*), bukan halaman pemasaran.

## 2. Arah visual

**Civic Ledger** — navy institusional, permukaan netral, garis hairline sebagai pemisah,
tipografi rapat dan tenang. Signature: **angka tabular** (`font-variant-numeric: tabular-nums`)
di setiap nilai uang, dan **rule tipis** sebagai pemisah bagian, bukan kartu bertumpuk bayangan.

## 3. Token warna

Diambil dari `@theme` di `resources/css/app.css`. Dilarang menulis hex langsung di komponen.

| Peran | Token | Nilai |
|---|---|---|
| Latar halaman | `--color-surface` | `#f7f9fb` |
| Permukaan kartu | `--color-surface-container-lowest` | `#ffffff` |
| Permukaan sekunder | `--color-surface-container-low` | `#f2f4f6` |
| Teks utama | `--color-on-surface` | `#191c1e` |
| Teks sekunder | `--color-on-surface-variant` | `#42474e` |
| Garis | `--color-outline-variant` | `#c2c7cf` |
| Aksi utama | `--color-primary` | `#035c3f` |
| Aksen | `--color-primary-container` | `#0a7d57` |
| Bahaya | `--color-error` | `#ba1a1a` |

Pasangan teks/latar wajib ≥ 4.5:1. `--color-on-surface` di putih = 16.4:1.
`--color-on-surface-variant` di putih = 8.9:1. `--color-primary` di putih = 7.6:1.

## 4. Tipografi

- Body: **Inter** (`--font-sans`).
- Skala: `text-[13px]` untuk isi tabel dan kontrol, `text-sm` (14px) untuk label form,
  `text-base` (16px) untuk judul bagian, `text-2xl` untuk angka KPI dan judul halaman.
- Bobot hanya 400 dan 500; 600 dipakai sangat jarang untuk penekanan.
- Angka uang: `tabular-nums`, satu format di seluruh aplikasi.
- Hierarki dari **ukuran dan kontras**, bukan ketebalan. Kontras tiga tingkat:
  utama `--color-on-surface`, sekunder `--color-on-surface-variant`, redup `--color-outline`.
- Sentence case. Dilarang label uppercase ber-tracking lebar di dalam formulir.
- Dilarang hint/teks penjelas yang mengulang label. Placeholder hanya contoh format,
  bukan instruksi.

## 5. Kepadatan & ukuran kontrol (MENGIKAT)

Ini standar baru setelah owner menilai kontrol terlalu tinggi:

- **Tinggi kontrol tunggal: `h-10` (40px)** untuk `AppInput`, `AppTextarea` (min-h), `SmartSelect`,
  `AppDatePicker`, `AppCurrencyInput`, `AppRadioGroup`, dan seluruh kontrol sejenis.
  Satu nilai, bukan variasi per komponen. Token: `--control-height: 2.5rem`.
- Padding horizontal 12px (`px-3`), radius 8px (`rounded-lg`).
- Ikon di dalam kontrol 16–18px, jarak ke teks 8px.
- Celah vertikal antar field: 12px (`space-y-3`); antar kelompok: 20px.
- **Dilarang text wrap di dalam kontrol.** Label terpilih, nilai, dan placeholder wajib
  satu baris dengan ellipsis (`truncate`). Pengecualian sah: daftar opsi `SmartSelect`
  boleh wrap, karena di situlah teks panjang memang perlu terbaca utuh.
- Tombol stepper plus/minus di `AppCurrencyInput` dihapus. Nominal diisi langsung,
  termasuk nilai negatif (tanda minus di depan).

## 6. Navigasi

- Sidebar memuat pekerjaan domain: dashboard, pinjaman, akuntansi, pelaporan, pengguna.
- **Tagihan/invoice bukan menu sidebar.** Ia hidup sebagai ikon di navbar atas,
  bersebelahan dengan notifikasi, dengan badge jumlah tertunggak bila ada.
- Header atas tinggi 64px, satu baris, tanpa wrap di semua viewport.

## 7. Komponen wajib

Kit di `resources/js/Components/`. Dilarang menulis elemen mentah untuk hal yang sudah ada:

`AppButton`, `AppCard`, `AppInput`, `AppTextarea`, `SmartSelect`, `AppSwitch`, `AppCheckbox`,
`AppRadioGroup`, `AppDatePicker`, `AppCurrencyInput`, `AppBadge`, `AppIcon`, `AppIconButton`,
`AppEmptyState`, `AppModal`, `SmartDataTable`, `NotificationDropdown`.

Tabel data 100% `SmartDataTable`. Kartu 100% `AppCard`. Tombol 100% `AppButton`/`AppIconButton`.

## 8. Dashboard

Dashboard mendekati dashboard legacy: **ringkas, bukan konsol analitik**.

- Maksimal 4 kartu KPI di baris pertama.
- Satu blok pipeline/status, satu blok daftar terbaru.
- Dilarang menumpuk lebih dari 8 blok dalam satu halaman.
- Angka besar satu kali per kartu; label pendek tanpa kalimat penjelas.

## 9. Responsif

Empat viewport wajib: **390 / 768 / 1024 / 1440**.
- `documentElement.scrollWidth - clientWidth = 0`.
- Nol elemen dengan `getBoundingClientRect().right > innerWidth + 1`.
- Nol teks ter-clip di dalam kontrol.
- Drawer sidebar tertutup di `left = -256px` adalah benar, bukan cacat.

## 10. Kondisi batas

- Kosong: `AppEmptyState` dengan judul dan satu kalimat.
- Loading: skeleton atau teks status, bukan layar kosong.
- Error validasi: pesan di dekat field.
- Angka nol tetap tampil (`Rp 0`).

## 11. Kriteria penerimaan

1. Tinggi kontrol seragam 40px, terukur di DOM, di 390/768/1024/1440.
2. Nol kontrol dengan tinggi berbeda di halaman yang sama.
3. Nol `text-wrap` di dalam kontrol; nol teks ter-clip.
4. Sidebar tanpa grup Tagihan; ikon tagihan ada di navbar dan membuka `/billing/invoices`.
5. `AppCurrencyInput` menerima nominal negatif; nol tombol stepper.
6. Nol hint yang mengulang label; nol label uppercase ber-tracking di formulir.
7. `SmartSelect` auto-aktifkan search bila opsi > 10.
8. Gate geometri: `overflowX=0`, `offscreen=0`, `clipped=0` di 390/768/1024/1440.
9. Bukti tangkapan layar full-page keempat viewport, sudah diperiksa.
