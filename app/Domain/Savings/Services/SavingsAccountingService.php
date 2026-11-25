<?php

declare(strict_types=1);

namespace App\Domain\Savings\Services;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Services\AccountBalanceQuery;
use App\Domain\Accounting\Services\AccountOpeningBalanceService;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Accounting\Services\JournalReversalService;
use App\Domain\Savings\Models\SavingsAccount;
use App\Domain\Savings\Models\SavingsProduct;
use App\Domain\Savings\Models\SavingsTransaction;
use App\Tenancy\Services\DefaultChartOfAccountsProvisioner;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Jembatan modul simpanan ke akuntansi.
 *
 * Setiap mutasi simpanan menghasilkan satu jurnal double-entry:
 *  - setoran / setoran awal / koreksi masuk : D Kas/Bank, K Simpanan
 *  - penarikan / koreksi keluar              : D Simpanan, K Kas/Bank
 *  - bunga                                   : D Beban Bunga Simpanan, K Simpanan
 *  - pajak bunga                             : D Simpanan, K Utang Pajak
 *  - biaya admin / biaya buka buku           : D Simpanan, K Pendapatan Usaha Lainnya
 *
 * Untuk data migrasi lama, pemanggil dapat memakai akun offset (mis.
 * 3.1.02.01 Modal Lain-lain) agar kas yang sudah tercatat tidak bertambah dua
 * kali. Jurnal tetap terhubung ke mutasi simpanan lewat source_type +
 * source_row_id sehingga aman dijalankan berulang (idempotent).
 */
final class SavingsAccountingService
{
    public const SOURCE_TYPE = 'savings_transaction';

    /** @var array<string, string> */
    private const CATEGORY_ACCOUNTS = [
        'pokok' => '2.1.10.01',
        'wajib' => '2.1.11.01',
        'sukarela' => '2.1.12.01',
        'umum' => '2.1.12.01',
        'berjangka' => '2.1.13.01',
        'deposito' => '2.1.13.01',
        'program' => '2.1.11.01',
        'lainnya' => '2.1.12.01',
        // Produk legacy "Utang" tetap memakai akun utang jangka pendek,
        // tetapi tidak ikut carry-forward karena akun ini juga menampung
        // saldo non-simpanan.
        'utang' => '2.1.05.01',
    ];

    public function __construct(
        private readonly TenantContext $context,
        private readonly JournalPostingService $posting,
        private readonly JournalReversalService $reversals,
        private readonly DefaultChartOfAccountsProvisioner $provisioner,
        private readonly SavingsModuleManager $modules,
        private readonly AccountBalanceQuery $balances,
        private readonly AccountOpeningBalanceService $openings,
    ) {}

    /**
     * Pastikan akun simpanan, beban bunga, dan akun pendukung lain tersedia.
     */
    public function ensureChartOfAccounts(): void
    {
        $this->provisioner->ensureDefaults(false);
    }

    /**
     * @return list<array{value: int, label: string}>
     */
    public function cashAccountOptions(): array
    {
        return Account::query()
            ->where('is_active', true)
            ->where('is_postable', true)
            ->where('code', 'like', '1.1.01.%')
            ->orderBy('code')
            ->get()
            ->map(fn (Account $account): array => [
                'value' => (int) $account->row_id,
                'label' => "{$account->code} · {$account->name}",
            ])
            ->values()
            ->all();
    }

    public function defaultCashAccount(?int $rowId = null): Account
    {
        if ($rowId !== null && $rowId > 0) {
            $account = Account::query()
                ->whereKey($rowId)
                ->where('is_active', true)
                ->first();

            if ($account === null) {
                throw ValidationException::withMessages([
                    'cash_account_row_id' => 'Akun kas/bank tidak ditemukan atau sudah tidak aktif.',
                ]);
            }

            if (! str_starts_with((string) $account->code, '1.1.01.')) {
                throw ValidationException::withMessages([
                    'cash_account_row_id' => 'Akun yang dipilih bukan akun kas/bank.',
                ]);
            }

            return $account;
        }

        $account = Account::query()
            ->where('code', '1.1.01.01')
            ->where('is_active', true)
            ->first()
            ?? Account::query()
                ->where('is_active', true)
                ->where('is_postable', true)
                ->where('code', 'like', '1.1.01.%')
                ->orderBy('code')
                ->first();

        if ($account === null) {
            throw ValidationException::withMessages([
                'cash_account_row_id' => 'Belum ada akun kas/bank aktif. Lengkapi bagan akun terlebih dahulu.',
            ]);
        }

        return $account;
    }

    public function savingsAccountFor(SavingsProduct $product): Account
    {
        $code = $this->savingsAccountCode((string) $product->category);
        $account = $this->accountByCode($code, 'simpanan');

        return $account;
    }

    public function savingsAccountCode(string $category): string
    {
        $normalized = strtolower(trim($category));
        $settings = $this->modules->settings();
        $override = $settings['account.simpanan.'.$normalized]
            ?? $settings['savings.account.'.$normalized]
            ?? null;

        if (is_string($override) && trim($override) !== '') {
            return trim($override);
        }

        return self::CATEGORY_ACCOUNTS[$normalized] ?? self::CATEGORY_ACCOUNTS['lainnya'];
    }

    /**
     * Bawa saldo simpanan akhir tahun ke saldo awal tahun berikutnya.
     *
     * Backfill jurnal historis saja tidak cukup untuk laporan tahun berjalan
     * karena laporan bersifat YTD: saldo tahun lalu harus menjadi opening
     * balance tahun ini. Method ini menulis opening balance per tahun untuk
     * akun simpanan, dengan akun offset (default Modal Lain-lain) agar neraca
     * tetap imbang. Data yang sudah punya opening dilewati (idempotent).
     *
     * @return array{years: list<array{year:int, status:string, total:float, written:int}>, errors: list<string>}
     */
    public function carryForwardOpenings(int $throughYear, string $offsetCode, int $userId): array
    {
        $codes = [];
        foreach (['pokok', 'wajib', 'sukarela', 'umum', 'berjangka', 'deposito', 'program', 'lainnya'] as $category) {
            $codes[] = $this->savingsAccountCode($category);
        }
        $codes = array_values(array_unique($codes));

        $savingsAccounts = Account::query()
            ->whereIn('code', $codes)
            ->where('is_active', true)
            ->orderBy('code')
            ->get();

        if ($savingsAccounts->isEmpty()) {
            return ['years' => [], 'errors' => []];
        }

        $offset = $this->accountByCode($offsetCode, 'offset saldo awal');
        $tenantId = (int) $this->context->id();
        $earliest = SavingsTransaction::query()
            ->orderBy('transaction_date')
            ->value('transaction_date');

        if ($earliest === null) {
            return ['years' => [], 'errors' => []];
        }

        $startYear = (int) CarbonImmutable::parse((string) $earliest)->year + 1;
        $accountIds = $savingsAccounts->pluck('row_id')->push($offset->row_id)->map(fn ($id): int => (int) $id)->all();
        $years = [];
        $errors = [];

        for ($year = $startYear; $year <= $throughYear; $year++) {
            $hasOpening = DB::connection('tenant')
                ->table('account_opening_balances')
                ->where('tenant_id', $tenantId)
                ->where('fiscal_year', $year)
                ->whereIn('account_row_id', $accountIds)
                ->exists();

            if ($hasOpening) {
                $years[] = [
                    'year' => $year,
                    'status' => 'dilewati (opening sudah ada)',
                    'total' => 0.0,
                    'written' => 0,
                ];

                continue;
            }

            $asOf = CarbonImmutable::create($year - 1, 12, 31)->startOfDay();
            $lines = [];
            $totalDebit = 0.0;
            $totalCredit = 0.0;

            foreach ($savingsAccounts as $account) {
                $signed = round((float) $this->balances->asOfRaw($account, $asOf)['signed'], 2);

                if (abs($signed) < 0.005) {
                    continue;
                }

                if ($signed > 0) {
                    $lines[] = [
                        'account_row_id' => (int) $account->row_id,
                        'debit' => 0.0,
                        'credit' => $signed,
                    ];
                    $totalCredit += $signed;
                } else {
                    $lines[] = [
                        'account_row_id' => (int) $account->row_id,
                        'debit' => abs($signed),
                        'credit' => 0.0,
                    ];
                    $totalDebit += abs($signed);
                }
            }

            $net = round($totalCredit - $totalDebit, 2);

            if (abs($net) >= 0.005) {
                if ($net > 0) {
                    $lines[] = [
                        'account_row_id' => (int) $offset->row_id,
                        'debit' => $net,
                        'credit' => 0.0,
                    ];
                } else {
                    $lines[] = [
                        'account_row_id' => (int) $offset->row_id,
                        'debit' => 0.0,
                        'credit' => abs($net),
                    ];
                }
            }

            if ($lines === []) {
                $years[] = [
                    'year' => $year,
                    'status' => 'tanpa saldo',
                    'total' => 0.0,
                    'written' => 0,
                ];

                continue;
            }

            try {
                $written = $this->openings->upsert($year, $lines, $userId);
                $years[] = [
                    'year' => $year,
                    'status' => 'ditulis',
                    'total' => $net,
                    'written' => $written,
                ];
            } catch (\Throwable $exception) {
                $errors[] = "Tahun {$year}: {$exception->getMessage()}";
                $years[] = [
                    'year' => $year,
                    'status' => 'gagal',
                    'total' => $net,
                    'written' => 0,
                ];
            }
        }

        return ['years' => $years, 'errors' => $errors];
    }

    /**
     * Posting jurnal untuk satu mutasi simpanan.
     *
     * @param  string|null  $backfillOffsetCode  Akun offset untuk data migrasi
     *                                           (mis. 3.1.02.01). Null berarti
     *                                           memakai kas/bank.
     */
    public function postTransaction(
        SavingsAccount $account,
        SavingsTransaction $transaction,
        int $userId,
        ?int $cashAccountRowId = null,
        ?string $backfillOffsetCode = null,
    ): ?JournalEntry {
        $existing = JournalEntry::query()
            ->where('source_type', self::SOURCE_TYPE)
            ->where('source_row_id', (int) $transaction->row_id)
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        $product = $account->product
            ?? SavingsProduct::query()->whereKey((int) $account->product_row_id)->first();

        if ($product === null) {
            throw new RuntimeException("Jenis simpanan untuk rekening [{$account->account_number}] tidak ditemukan.");
        }

        $savings = $this->savingsAccountFor($product);
        $amount = $this->money($transaction->amount);

        if (bccomp($amount, '0.00', 2) <= 0) {
            return null;
        }

        $date = $transaction->transaction_date?->toDateString() ?? now()->toDateString();
        $cash = null;
        $offset = null;

        if ($backfillOffsetCode !== null && trim($backfillOffsetCode) !== '') {
            $offset = $this->accountByCode($backfillOffsetCode, 'offset migrasi');
        } else {
            $cash = $this->defaultCashAccount($cashAccountRowId);
        }

        $lines = $this->buildLines(
            transaction: $transaction,
            savings: $savings,
            cash: $cash,
            offset: $offset,
            amount: $amount,
        );

        if ($lines === []) {
            return null;
        }

        $this->ensureFiscalPeriod($date);

        $entry = JournalEntry::query()->create([
            'journal_number' => null,
            'transaction_date' => $date,
            'sequence_number' => 0,
            'source_type' => self::SOURCE_TYPE,
            'source_row_id' => (int) $transaction->row_id,
            'description' => $this->description($account, $transaction),
            'status' => 'draft',
            'created_by_user_id' => $userId,
        ]);

        foreach ($lines as $index => $line) {
            $entry->lines()->create([
                'line_number' => $index + 1,
                'account_row_id' => (int) $line['account']->row_id,
                'organization_unit_row_id' => null,
                'description' => $line['description'],
                'debit' => $line['debit'],
                'credit' => $line['credit'],
            ]);
        }

        return $this->posting->post($entry, $userId);
    }

    /**
     * Reverse jurnal untuk mutasi simpanan yang dibatalkan/dihapus.
     *
     * Jurnal posted tidak boleh dihapus. Pembatalan dilakukan dengan jurnal
     * pembalik pada tanggal pembatalan agar audit trail tetap utuh.
     *
     * @param  iterable<SavingsTransaction>  $transactions
     * @return int jumlah jurnal yang dibalik
     */
    public function reverseTransactions(
        iterable $transactions,
        int $userId,
        ?string $reason = null,
        ?string $reversalDate = null,
    ): int {
        $date = $reversalDate ?? now()->toDateString();
        $count = 0;
        $periodEnsured = false;

        foreach ($transactions as $transaction) {
            $journal = JournalEntry::query()
                ->where('source_type', self::SOURCE_TYPE)
                ->where('source_row_id', (int) $transaction->row_id)
                ->first();

            if ($journal === null || $journal->status !== 'posted') {
                continue;
            }

            $alreadyReversed = JournalEntry::query()
                ->where('reversed_entry_row_id', (int) $journal->row_id)
                ->exists();

            if ($alreadyReversed) {
                continue;
            }

            if (! $periodEnsured) {
                $this->ensureFiscalPeriod($date);
                $periodEnsured = true;
            }

            $this->reversals->reverse(
                original: $journal,
                reversalDate: $date,
                platformUserId: $userId,
                reason: $reason ?? 'Pembatalan transaksi simpanan #'.$transaction->row_id,
            );

            $count++;
        }

        return $count;
    }

    /**
     * @return list<array{account: Account, debit: string, credit: string, description: string}>
     */
    private function buildLines(
        SavingsTransaction $transaction,
        Account $savings,
        ?Account $cash,
        ?Account $offset,
        string $amount,
    ): array {
        $code = (int) $transaction->code;
        $zero = '0.00';
        $funding = $cash ?? $offset;

        return match ($code) {
            SavingsTransaction::CODE_OPENING,
            SavingsTransaction::CODE_DEPOSIT,
            SavingsTransaction::CODE_ADJUSTMENT_CREDIT => $funding === null ? [] : [
                [
                    'account' => $funding,
                    'debit' => $amount,
                    'credit' => $zero,
                    'description' => 'Penerimaan simpanan',
                ],
                [
                    'account' => $savings,
                    'debit' => $zero,
                    'credit' => $amount,
                    'description' => 'Simpanan anggota',
                ],
            ],
            SavingsTransaction::CODE_WITHDRAWAL,
            SavingsTransaction::CODE_ADJUSTMENT_DEBIT,
            SavingsTransaction::CODE_CLOSE => $funding === null ? [] : [
                [
                    'account' => $savings,
                    'debit' => $amount,
                    'credit' => $zero,
                    'description' => 'Penarikan simpanan',
                ],
                [
                    'account' => $funding,
                    'debit' => $zero,
                    'credit' => $amount,
                    'description' => 'Pembayaran simpanan',
                ],
            ],
            SavingsTransaction::CODE_INTEREST => [
                [
                    'account' => $this->accountByCode('5.1.08.02', 'beban bunga simpanan'),
                    'debit' => $amount,
                    'credit' => $zero,
                    'description' => 'Beban bunga simpanan',
                ],
                [
                    'account' => $savings,
                    'debit' => $zero,
                    'credit' => $amount,
                    'description' => 'Bunga simpanan',
                ],
            ],
            SavingsTransaction::CODE_TAX => [
                [
                    'account' => $savings,
                    'debit' => $amount,
                    'credit' => $zero,
                    'description' => 'Pajak bunga simpanan',
                ],
                [
                    'account' => $this->accountByCode('2.1.03.01', 'utang pajak'),
                    'debit' => $zero,
                    'credit' => $amount,
                    'description' => 'Utang pajak bunga simpanan',
                ],
            ],
            SavingsTransaction::CODE_ADMIN => [
                [
                    'account' => $savings,
                    'debit' => $amount,
                    'credit' => $zero,
                    'description' => 'Biaya administrasi simpanan',
                ],
                [
                    'account' => $this->accountByCode('4.1.02.99', 'pendapatan usaha lainnya'),
                    'debit' => $zero,
                    'credit' => $amount,
                    'description' => 'Pendapatan administrasi simpanan',
                ],
            ],
            default => [],
        };
    }

    private function accountByCode(string $code, string $label): Account
    {
        $account = Account::query()
            ->where('code', $code)
            ->where('is_active', true)
            ->first();

        if ($account === null) {
            $this->ensureChartOfAccounts();

            $account = Account::query()
                ->where('code', $code)
                ->where('is_active', true)
                ->first();
        }

        if ($account === null) {
            throw new RuntimeException("Akun {$label} [{$code}] belum tersedia pada bagan akun tenant.");
        }

        return $account;
    }

    private function ensureFiscalPeriod(string $date): FiscalPeriod
    {
        $carbon = CarbonImmutable::parse($date);
        $year = (int) $carbon->year;
        $month = (int) $carbon->month;

        $existing = FiscalPeriod::query()
            ->where('fiscal_year', $year)
            ->where('fiscal_month', $month)
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        return FiscalPeriod::query()->create([
            'fiscal_year' => $year,
            'fiscal_month' => $month,
            'starts_at' => $carbon->startOfMonth()->toDateString(),
            'ends_at' => $carbon->endOfMonth()->toDateString(),
            'status' => 'open',
        ]);
    }

    private function description(SavingsAccount $account, SavingsTransaction $transaction): string
    {
        $label = $transaction->typeLabel();

        return trim(sprintf(
            '%s simpanan %s%s',
            $label,
            $account->account_number,
            $transaction->reference ? ' ('.$transaction->reference.')' : '',
        ));
    }

    private function money(mixed $value): string
    {
        $raw = trim((string) $value);

        return $raw === '' ? '0.00' : bcadd($raw, '0', 2);
    }
}
