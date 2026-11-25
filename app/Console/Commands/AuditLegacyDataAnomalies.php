<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Migration\Audit\LegacyMigrationAnomalyRepairer;
use App\Models\Platform\Tenant;
use App\Tenancy\Services\ShardConnectionManager;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Audit anomali data hasil migrasi legacy dan perbaiki relasi yang deterministik.
 *
 * Contoh:
 *   php artisan legacy:audit-data 5
 *   php artisan legacy:audit-data 5 --fix --dry-run
 *   php artisan legacy:audit-data 5 --fix
 */
final class AuditLegacyDataAnomalies extends Command
{
    protected $signature = 'legacy:audit-data
        {tenant : Tenant row ID or code (e.g. 5)}
        {--fix : Perbaiki status pinjaman dan keanggotaan grup yang bisa dibuktikan}
        {--dry-run : Tampilkan calon perbaikan tanpa menulis}
        {--json : Output JSON}';

    protected $description = 'Audit saldo simpanan negatif, grup tanpa anggota, status pinjaman, dan angsuran jatuh tempo.';

    public function handle(
        TenantContext $context,
        ShardConnectionManager $connections,
        LegacyMigrationAnomalyRepairer $repairer,
    ): int {
        $tenant = Tenant::query()
            ->with('placement.shard')
            ->when(
                ctype_digit((string) $this->argument('tenant')),
                fn ($query) => $query->whereKey((int) $this->argument('tenant')),
                fn ($query) => $query->where('code', (string) $this->argument('tenant')),
            )
            ->firstOrFail();

        $placement = $tenant->placement;
        $shard = $placement?->shard;
        if ($placement === null || $shard === null) {
            throw new RuntimeException('Tenant placement is incomplete.');
        }

        $connections->connect($shard);
        $context->initialize($tenant, $placement, $shard);

        try {
            $tenantId = $context->id();
            $audit = $repairer->audit($tenantId);
            $repair = null;

            if ((bool) $this->option('fix')) {
                $repair = $repairer->repair($tenantId, (bool) $this->option('dry-run'));

                if (! (bool) $this->option('dry-run')) {
                    $audit = $repairer->audit($tenantId);
                }
            }

            if ((bool) $this->option('json')) {
                $this->line((string) json_encode([
                    'tenant' => $tenant->code,
                    'tenant_id' => $tenantId,
                    'audit' => $audit,
                    'repair' => $repair,
                    'dry_run' => (bool) $this->option('dry-run'),
                ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

                return self::SUCCESS;
            }

            $this->info("Audit data migrasi tenant {$tenant->code} (id={$tenantId})");
            $this->newLine();

            $negative = $audit['negative_savings'];
            $this->line(sprintf(
                '<fg=yellow>Simpanan saldo negatif:</> %d rekening, total Rp %s',
                $negative['count'],
                number_format((float) $negative['total'], 2, ',', '.'),
            ));
            if ($negative['accounts'] !== []) {
                $this->table(
                    ['Rekening', 'Member', 'Saldo'],
                    array_map(static fn (array $row): array => [
                        $row['account_number'],
                        $row['member_row_id'],
                        number_format((float) $row['balance'], 2, ',', '.'),
                    ], $negative['accounts']),
                );
            }

            $groups = $audit['groups_without_active_members'];
            $this->line(sprintf(
                '<fg=yellow>Grup punya pinjaman tetapi tanpa anggota aktif:</> %d grup',
                $groups['count'],
            ));
            if ($groups['groups'] !== []) {
                $this->table(
                    ['Kode', 'Nama', 'Pinjaman'],
                    array_map(static fn (array $row): array => [
                        $row['code'],
                        $row['name'],
                        $row['loan_count'],
                    ], array_slice($groups['groups'], 0, 20)),
                );
            }

            $status = $audit['loan_status_mismatches'];
            $this->line(sprintf(
                '<fg=yellow>Status pinjaman berbeda dari riwayat terakhir:</> %d pinjaman',
                $status['count'],
            ));
            if ($status['loans'] !== []) {
                $this->table(
                    ['Loan', 'Nomor', 'Status', 'Riwayat terakhir'],
                    array_map(static fn (array $row): array => [
                        $row['id'],
                        $row['loan_number'] ?? '-',
                        $row['status'],
                        $row['last_history_status'],
                    ], array_slice($status['loans'], 0, 20)),
                );
            }

            $overdue = $audit['overdue_installments'];
            $this->line(sprintf(
                '<fg=cyan>Angsuran jatuh tempo (informasi):</> %d baris, %d pinjaman, sisa Rp %s',
                $overdue['count'],
                $overdue['loans'],
                number_format((float) $overdue['outstanding'], 2, ',', '.'),
            ));

            if ($repair !== null) {
                $this->newLine();
                $this->line((bool) $this->option('dry-run')
                    ? '<fg=yellow>Calon perbaikan (dry-run, tidak ditulis):</>'
                    : '<fg=green>Perbaikan diterapkan:</>');
                $this->table(
                    ['Aksi', 'Jumlah'],
                    [
                        ['Anggota grup ditambahkan', $repair['group_members_inserted']],
                        ['Status pinjaman diperbarui', $repair['loan_statuses_updated']],
                        ['Riwayat status ditambahkan', $repair['status_histories_inserted']],
                    ],
                );
            }

            if ($status['count'] > 0 || $groups['count'] > 0) {
                $this->newLine();
                $this->warn('Jalankan dengan --fix untuk memperbaiki relasi yang deterministik. Anomali finansial tetap dilaporkan.');
            }

            return self::SUCCESS;
        } finally {
            $context->clear();
            $connections->disconnect();
        }
    }
}
