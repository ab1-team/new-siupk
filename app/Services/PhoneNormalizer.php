<?php

declare(strict_types=1);

namespace App\Services;

final class PhoneNormalizer
{
    public function normalize(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';

        if ($digits === '') {
            return '';
        }

        if (str_starts_with($digits, '0')) {
            $digits = '62'.substr($digits, 1);
        }

        if (str_starts_with($digits, '8') && strlen($digits) >= 9 && strlen($digits) <= 13) {
            $digits = '62'.$digits;
        }

        return $digits;
    }

    /**
     * Nomor sentinel untuk akun internal yang tidak menerima OTP WhatsApp.
     *
     * Sejak migrasi 2026_09_03_000000 kolom users.phone bersifat NOT NULL dan
     * UNIQUE, sehingga setiap akun wajib punya nilai. Sentinel sengaja bukan
     * nomor valid (bukan ^628\d{7,12}$) agar issueOtp() menolaknya, dan
     * deterministik terhadap $seed agar provisioning berulang tetap idempoten.
     *
     * Seed yang dipakai konsisten dengan backfill migrasi: public_id pengguna.
     */
    public function sentinel(string $seed): string
    {
        return 'pending-wa-'.substr(md5($seed), 0, 8);
    }
}
