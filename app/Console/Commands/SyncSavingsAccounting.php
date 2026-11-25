<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Savings\Models\SavingsAccount;
use App\Domain\Savings\Models\SavingsTransaction;
use App\Domain\Savings\SavingsModule;
use App\Domain\Savings\Services\SavingsAccountingService;
use App\Models\Platform\Tenant;
use App\Tenancy\Services\ShardConnectionManager;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * Menyinkronkan modul simpanan dengan akuntansi:
 *  - memastikan akun COA simpanan/beban bunga tersedia;
 *  - (opsional) memposting jurnal untuk mutasi lama yang belum berjurnal;
 *  - (opsional) membawa saldo akhir tahun ke opening tahun berikutnya.
 *
 * Mutasi sebelum --from memakai akun offset (default 3.1.02.01 Modal
 * Lain-lain) supaya kas yang sudah ada tidak bertambah dua kali. Mutasi pada
 * atau setelah --from memakai kas/bank.
 */
final class SyncSavingsAccounting extends Command
{
    protected $signature = 'savings:sync-accounting
        {tenant? : Tenant row ID atau kode (mis. kec-320630)}
        {--all : Proses semua tenant}
        {--backfill : Posting jurnal untuk mutasi lama yang belum berjurnal}
        {--carry-forward : Bawa saldo simpanan akhir tahun ke opening tahun berikutnya}
        {--through= : Tahun akhir carry-forward (default tahun berjalan)}
        {--from= : Tanggal (Y-m-d) mulai memakai kas/bank; sebelumnya memakai offset}
        {--offset=3.1.02.01 : Akun offset untuk backfill/carry-forward}
        {--dry-run : Hitung tanpa menulis}';

    protected $description = 'Sinkronkan COA dan jurnal modul simpanan ke akuntansi.';

    public function handle(
        TenantContext $context,
        ShardConnectionManager $connections,
        SavingsAccountingService $accounting,
    ): int {
        $tenants = $this->resolveTenants();

        if ($tenants === []) {
            $this->error('Tenant tidak ditemukan. Isi argumen tenant atau gunakan --all.');

            return self::FAILURE;
        }

        $exit = self::SUCCESS;

        foreach ($tenants as $tenant) {
            $placement = $tenant->placement;
            $shard = $placement?->shard;

            if ($placement === null || $shard === null) {
                $this->warn("Tenant {$tenant->code} dilewati: placement/shard tidak lengkap.");

                continue;
            }

            $connections->connect($shard);
            $context->initialize($tenant, $placement, $shard);

            try {
                $this->line(str_repeat('-', 60));
                $this->info("Tenant {$tenant->code} (#{$tenant->row_id})");

                if (! Schema::connection('tenant')->hasTable(SavingsModule::table('accounts', (int) $tenant->row_id))) {
                    $this->line('  Modul simpanan belum aktif/dimigrasikan — dilewati.');

                    continue;
                }

                $result = $this->syncTenant(
                    accounting: $accounting,
                    backfill: (bool) $this->option('backfill'),
                    carryForward: (bool) $this->option('carry-forward'),
                    throughYear: (int) ($this->option('through') ?: now()->year),
                    from: $this->option('from') !== null ? (string) $this->option('from') : null,
                    offset: (string) $this->option('offset'),
                    dryRun: (bool) $this->option('dry-run'),
                );

                $this->table(
                    ['keterangan', 'jumlah'],
                    [
                        ['akun simpanan', $result['accounts']],
                        ['mutasi', $result['transactions']],
                        ['sudah berjurnal', $result['journaled']],
                        ['diposting', $result['posted']],
                        ['gagal', $result['failed']],
                    ],
                );

                foreach ($result['carry_forward'] as $row) {
                    $this->line(sprintf(
                        '  saldo awal %d: %s (saldo %s, %d baris)',
                        $row['year'],
                        $row['status'],
                        number_format((float) $row['total'], 2, ',', '.'),
                        $row['written'],
                    ));
                }

                if ($result['errors'] !== []) {
                    $this->warn('Kesalahan (maks. 20):');
                    foreach (array_slice($result['errors'], 0, 20) as $error) {
                        $this->line('  - '.$error);
                    }
                }

                if ($result['failed'] > 0) {
                    $exit = self::FAILURE;
                }
            } catch (\Throwable $exception) {
                $this->error($exception->getMessage());
                $exit = self::FAILURE;
            } finally {
                $context->clear();
                $connections->disconnect();
            }
        }

        return $exit;
    }

    /**
     * @return array{accounts:int, transactions:int, journaled:int, posted:int, failed:int, carry_forward:list<array{year:int,status:string,total:float,written:int}>, errors:list<string>}
     */
    private function syncTenant(
        SavingsAccountingService $accounting,
        bool $backfill,
        bool $carryForward,
        int $throughYear,
        ?string $from,
        string $offset,
        bool $dryRun,
    ): array {
        $accounts = SavingsAccount::query()->with('product')->get();
        $transactions = $backfill
            ? SavingsTransaction::query()->orderBy('transaction_date')->orderBy('row_id')->get()
            : collect();

        $journaled = 0;
        $posted = 0;
        $failed = 0;
        $errors = [];
        $carryForwardRows = [];

        if (! $dryRun) {
            $accounting->ensureChartOfAccounts();
        }

        if ($backfill) {
            $accountsById = $accounts->keyBy(fn (SavingsAccount $account): int => (int) $account->row_id);

            foreach ($transactions as $transaction) {
                $account = $accountsById->get((int) $transaction->account_row_id);

                if ($account === null) {
                    $failed++;
                    $errors[] = "Mutasi #{$transaction->row_id}: rekening tidak ditemukan.";

                    continue;
                }

                $existing = JournalEntry::query()
                    ->where('source_type', SavingsAccountingService::SOURCE_TYPE)
                    ->where('source_row_id', (int) $transaction->row_id)
                    ->exists();

                if ($existing) {
                    $journaled++;

                    continue;
                }

                if ($dryRun) {
                    $posted++;

                    continue;
                }

                $date = $transaction->transaction_date?->toDateString();
                $useCash = $from !== null && $date !== null && $date >= $from;

                try {
                    $entry = $accounting->postTransaction(
                        account: $account,
                        transaction: $transaction,
                        userId: (int) ($transaction->created_by_user_id ?? 1),
                        cashAccountRowId: null,
                        backfillOffsetCode: $useCash ? null : $offset,
                    );

                    if ($entry === null) {
                        $failed++;
                        $errors[] = "Mutasi #{$transaction->row_id}: jenis mutasi tidak didukung.";
                    } else {
                        $posted++;
                    }
                } catch (\Throwable $exception) {
                    $failed++;
                    $errors[] = "Mutasi #{$transaction->row_id}: {$exception->getMessage()}";
                }
            }
        }

        if ($carryForward) {
            if ($dryRun) {
                $carryForwardRows[] = [
                    'year' => $throughYear,
                    'status' => 'dry-run (tidak ditulis)',
                    'total' => 0.0,
                    'written' => 0,
                ];
            } else {
                $userId = (int) (SavingsTransaction::query()
                    ->orderBy('row_id')
                    ->value('created_by_user_id') ?? 1);

                $carried = $accounting->carryForwardOpenings($throughYear, $offset, $userId);
                $carryForwardRows = $carried['years'];

                foreach ($carried['errors'] as $error) {
                    $errors[] = $error;
                    $failed++;
                }
            }
        }

        return [
            'accounts' => $accounts->count(),
            'transactions' => $transactions->count(),
            'journaled' => $journaled,
            'posted' => $posted,
            'failed' => $failed,
            'carry_forward' => $carryForwardRows,
            'errors' => $errors,
        ];
    }

    /**
     * @return list<Tenant>
     */
    private function resolveTenants(): array
    {
        if ((bool) $this->option('all')) {
            return Tenant::query()
                ->with('placement.shard')
                ->orderBy('row_id')
                ->get()
                ->all();
        }

        $value = trim((string) $this->argument('tenant'));

        if ($value === '') {
            return [];
        }

        $tenant = Tenant::query()
            ->with('placement.shard')
            ->when(
                ctype_digit($value),
                fn ($query) => $query->whereKey((int) $value),
                fn ($query) => $query->where('code', $value),
            )
            ->first();

        return $tenant === null ? [] : [$tenant];
    }
}
