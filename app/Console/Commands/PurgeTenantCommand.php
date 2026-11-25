<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Platform\Tenant;
use App\Services\Admin\AuditLogger;
use App\Tenancy\Services\TenantPurgeService;
use Illuminate\Console\Command;

/**
 * Satu-satunya jalur CLI resmi untuk menghapus tenant.
 *
 * Pagar pengaman:
 *  - hanya kode di `tenancy.purge_allowlist` yang boleh tanpa `--force`;
 *  - di environment production selalu wajib `--force`;
 *  - tanpa `--force` tetap ada konfirmasi interaktif;
 *  - `--dry-run` menampilkan ringkasan tanpa mengubah data.
 */
final class PurgeTenantCommand extends Command
{
    protected $signature = 'tenancy:purge
        {code : Kode tenant yang akan dihapus}
        {--force : Lewati allowlist dan konfirmasi interaktif}
        {--dry-run : Tampilkan ringkasan tanpa menghapus data}';

    protected $description = 'Hapus permanen tenant beserta data platform dan shard-nya.';

    public function handle(TenantPurgeService $purger, AuditLogger $audit): int
    {
        $code = trim((string) $this->argument('code'));
        $tenant = Tenant::query()->where('code', $code)->first();

        if ($tenant === null) {
            $this->error("Tenant [{$code}] tidak ditemukan.");

            return self::FAILURE;
        }

        $force = (bool) $this->option('force');
        $allowlist = array_values(array_map('strval', (array) config('tenancy.purge_allowlist', [])));

        if (! $force && ! in_array($code, $allowlist, true)) {
            $this->error("Kode [{$code}] tidak ada di allowlist (".implode(', ', $allowlist).').');
            $this->line('Gunakan --force bila benar-benar yakin, atau jalankan tenancy:recreate-demo untuk tenant demo.');

            return self::FAILURE;
        }

        if (app()->environment('production') && ! $force) {
            $this->error('Penghapusan tenant di production wajib memakai --force.');

            return self::FAILURE;
        }

        $summary = $purger->inspect($tenant);
        $this->table(['Bagian', 'Jumlah'], [
            ['Baris data shard', array_sum($summary['shard'])],
            ['Tabel modul (drop)', count($summary['dropped_tables'])],
            ['Baris data platform', array_sum($summary['platform'])],
        ]);

        if ($this->option('dry-run')) {
            $this->info('Dry-run: tidak ada data yang dihapus.');

            return self::SUCCESS;
        }

        if (! $force && ! $this->confirm("Hapus permanen tenant [{$code}] beserta seluruh datanya?")) {
            $this->warn('Dibatalkan.');

            return self::FAILURE;
        }

        $result = $purger->purge($tenant);

        $audit->record(
            'tenant.purge',
            null,
            Tenant::class,
            $result['tenant_id'],
            "Tenant [{$result['tenant_code']}] dihapus permanen via CLI.",
            $result,
        );

        $this->info(sprintf(
            'Tenant [%s] dihapus: %d baris shard, %d tabel modul, %d baris platform.',
            $result['tenant_code'],
            array_sum($result['shard']),
            count($result['dropped_tables']),
            array_sum($result['platform']),
        ));

        return self::SUCCESS;
    }
}
