<?php

declare(strict_types=1);

namespace App\Domain\Lending\Services;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Services\AccountBalanceQuery;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Lending\Models\Loan;
use App\Domain\Lending\Models\LoanBeneficiary;
use App\Domain\Lending\Models\LoanBeneficiaryWriteOff;
use App\Domain\Lending\Models\LoanCommittee;
use App\Domain\Lending\Models\LoanInstallment;
use App\Domain\Lending\Models\LoanPayment;
use App\Domain\Lending\Models\LoanProduct;
use App\Domain\Lending\Models\LoanWriteOff;
use App\Domain\Lending\Support\LegacyProductKode;
use App\Domain\Membership\Models\Group;
use App\Domain\Membership\Models\Member;
use App\Domain\Membership\Models\OrganizationProfile;
use App\Services\TenantSettingService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class LoanService
{
    /** Default receivable accounts per loan product code when tenant setting is absent. */
    private const DEFAULT_RECEIVABLE_CODES = [
        'spp' => '1.1.03.01',
        'uep' => '1.1.03.02',
        'pl' => '1.1.03.03',
        'pi' => '1.1.03.09',
    ];

    /** Default allowance (cadangan kerugian) accounts per loan product code. */
    private const DEFAULT_ALLOWANCE_CODES = [
        'spp' => '1.1.04.01',
        'uep' => '1.1.04.02',
        'pl' => '1.1.04.03',
        'pi' => '1.1.04.08',
    ];

    /** Default revenue (jasa) accounts per loan product code. */
    private const DEFAULT_REVENUE_CODES = [
        'spp' => '4.1.01.01',
        'uep' => '4.1.01.02',
        'pl' => '4.1.01.03',
        'pi' => '4.1.01.07',
    ];

    /**
     * Default penalty accounts per loan product code.
     *
     * Pacuan membentuk kode denda dari kode produk: `4.1.02.{kode}`.
     * Chart bawaan Next lama menaruh denda di `4.1.01.04-06`, jadi daftar
     * kandidat mencoba kode pacuan lebih dulu lalu fallback ke chart Next.
     *
     * @var array<string, list<string>>
     */
    private const DEFAULT_PENALTY_CODES = [
        'spp' => ['4.1.02.01', '4.1.01.04'],
        'uep' => ['4.1.02.02', '4.1.01.05'],
        'pl' => ['4.1.02.03', '4.1.01.06'],
        'pi' => ['4.1.02.05', '4.1.02.07'],
    ];

    private const FREQUENCY_PER_MONTH = [
        'weekly' => 4.3333,
        'biweekly' => 2.1667,
        'monthly' => 1.0,
        'bimonthly' => 0.5,
        'quarterly' => 0.3333,
        'every_4_months' => 0.25,
        'every_5_months' => 0.2,
        'every_6_months' => 1 / 6,
        'every_7_months' => 1 / 7,
        'every_8_months' => 0.125,
        'every_9_months' => 1 / 9,
        'every_10_months' => 0.1,
        'every_11_months' => 1 / 11,
        'every_12_months' => 1 / 12,
        'every_24_months' => 1 / 24,
        'every_36_months' => 1 / 36,
        'at_maturity' => null,
    ];

    private const FREQUENCY_STEP = [
        'weekly' => ['weeks' => 1],
        'biweekly' => ['weeks' => 2],
        'monthly' => ['months' => 1],
        'bimonthly' => ['months' => 2],
        'quarterly' => ['months' => 3],
        'every_4_months' => ['months' => 4],
        'every_5_months' => ['months' => 5],
        'every_6_months' => ['months' => 6],
        'every_7_months' => ['months' => 7],
        'every_8_months' => ['months' => 8],
        'every_9_months' => ['months' => 9],
        'every_10_months' => ['months' => 10],
        'every_11_months' => ['months' => 11],
        'every_12_months' => ['months' => 12],
        'every_24_months' => ['months' => 24],
        'every_36_months' => ['months' => 36],
    ];

    /**
     * Awalan akun per jenis. Kode akun eksplisit di luar awalan ini diabaikan
     * agar snapshot yang salah tidak memposting pokok ke akun pendapatan.
     *
     * @var array<string, string>
     */
    private const LEGACY_ACCOUNT_PREFIXES = [
        'principal' => '1.1.03.',
        'revenue' => '4.1.01.',
        'penalty' => '4.1.02.',
    ];

    /** @var array<string, array{principal: ?string, revenue: ?string, penalty: ?string}> */
    private array $legacyAccountCodeCache = [];

    /**
     * Kode pokok yang aman diturunkan tanpa kode akun eksplisit. Di chart legacy
     * yang diaudit, 1.1.03 hanya punya .01/.02/.03/.05/.07/.09; kode .04/.06/.08
     * di Next adalah akun piutang jasa, bukan pokok. Kode lain harus memakai
     * `legacy_account_codes` hasil migrasi/backfill agar tidak salah akun.
     *
     * @var list<string>
     */
    private const DERIVABLE_PRINCIPAL_KODES = ['01', '02', '03', '05', '07', '09'];

    public function __construct(
        private readonly TenantSettingService $settings,
        private readonly JournalPostingService $journalPosting,
        private readonly TenantContext $tenantContext,
        private readonly LoanTrackingService $tracking,
        private readonly LoanEligibilityChecker $eligibility,
        private readonly AccountBalanceQuery $balances,
    ) {}

    public function createProposal(array $data, int $userId): Loan
    {
        return DB::connection('tenant')->transaction(function () use ($data, $userId): Loan {
            $product = LoanProduct::query()
                ->where('row_id', $data['loan_product_id'])
                ->where('is_active', true)
                ->firstOrFail();

            $group = Group::query()->where('row_id', $data['group_id'])->firstOrFail();

            // Cegah double-registration: kelompok dan anggota belum pinjam aktif.
            $this->eligibility->ensureGroupEligible((int) $group->row_id);
            $beneficiaryIds = collect($data['beneficiary_ids'] ?? [])->map(fn ($v) => (int) $v)->all();
            $this->eligibility->ensureMembersEligible($beneficiaryIds);

            $principal = (float) $data['principal_amount'];
            $serviceRateTotal = (float) $data['service_rate_total'];
            $term = (int) $data['term_months'];
            $method = $data['installment_method'];
            $principalFreq = $data['principal_frequency'];
            $interestFreq = $data['interest_frequency'];
            $principalGraceMonths = (int) ($data['principal_grace_months'] ?? 0);
            $interestGraceMonths = (int) ($data['interest_grace_months'] ?? 0);

            $principalPeriods = $this->periods($principalFreq, $term, $principalGraceMonths);
            $interestPeriods = $this->periods($interestFreq, $term, $interestGraceMonths);
            $principalRatePerPeriod = $principalPeriods > 0 ? round($serviceRateTotal / $principalPeriods, 4) : 0.0;
            $interestRatePerPeriod = $interestPeriods > 0 ? round($serviceRateTotal / $interestPeriods, 4) : 0.0;

            $loan = Loan::query()->create([
                'legacy_source' => 'group_loan',
                'loan_product_row_id' => $product->row_id,
                'sequence_number' => 1,
                'proposed_at' => $data['proposed_at'],
                'principal_amount' => $principal,
                'interest_rate' => $principalRatePerPeriod,
                'service_rate_total' => $serviceRateTotal,
                'term_months' => $term,
                'installment_method' => $method,
                'principal_frequency' => $principalFreq,
                'interest_frequency' => $interestFreq,
                'principal_grace_months' => $principalGraceMonths,
                'interest_grace_months' => $interestGraceMonths,
                'rounding_step' => isset($data['rounding_step']) && $data['rounding_step'] !== '' ? (int) $data['rounding_step'] : null,
                'status' => 'draft',
                'created_by_user_id' => $userId,
            ]);

            $loan->borrower()->create([
                'member_row_id' => null,
                'group_row_id' => $group->row_id,
            ]);

            foreach (['chair' => $data['chair_id'], 'secretary' => $data['secretary_id'], 'treasurer' => $data['treasurer_id']] as $position => $memberRowId) {
                $member = Member::query()->with('person')->where('row_id', $memberRowId)->first();
                LoanCommittee::query()->create([
                    'loan_row_id' => $loan->row_id,
                    'position' => $position,
                    'member_row_id' => $memberRowId,
                    'member_name_snapshot' => $member?->person?->full_name,
                    'snapshot_at' => $data['proposed_at'],
                ]);
            }

            $beneficiaryIds = collect($data['beneficiary_ids'])->unique()->values();
            $amounts = $data['beneficiary_amounts'] ?? [];
            $perBeneficiary = round($principal / max(1, $beneficiaryIds->count()), 2);
            foreach ($beneficiaryIds as $memberRowId) {
                $id = (int) $memberRowId;
                $hasAmount = array_key_exists($id, $amounts) || array_key_exists((string) $id, $amounts);
                $proposed = $hasAmount ? (float) ($amounts[$id] ?? $amounts[(string) $id]) : $perBeneficiary;
                LoanBeneficiary::query()->create([
                    'loan_row_id' => $loan->row_id,
                    'member_row_id' => $id,
                    'proposed_amount' => $proposed,
                    'allocated_amount' => $proposed,
                ]);
            }

            $this->regenerateInstallmentSchedule($loan, $principal);

            $loan->statusHistories()->create([
                'from_status' => null,
                'to_status' => 'draft',
                'principal_amount' => $principal,
                'product_row_id' => $product->row_id,
                'term_months' => $term,
                'service_rate_total' => $serviceRateTotal,
                'principal_frequency' => $principalFreq,
                'interest_frequency' => $interestFreq,
                'principal_grace_months' => $principalGraceMonths,
                'interest_grace_months' => $interestGraceMonths,
                'notes' => 'Proposal didaftarkan.',
                'changed_by_user_id' => $userId,
                'changed_at' => now(),
            ]);

            return $loan->fresh(['product', 'borrower.group', 'committee', 'beneficiaries', 'installments']);
        });
    }

    public function createMemberProposal(array $data, int $userId): Loan
    {
        return DB::connection('tenant')->transaction(function () use ($data, $userId): Loan {
            $product = LoanProduct::query()
                ->where('row_id', $data['loan_product_id'])
                ->where('is_active', true)
                ->firstOrFail();

            if (! in_array((string) $product->borrower_scope, ['member', 'both'], true)) {
                throw new DomainException('Produk pinjaman ini tidak dapat digunakan untuk pinjaman individu.');
            }

            $member = Member::query()->with('person')->where('row_id', $data['member_id'])->firstOrFail();

            // Cegah double-registration: anggota belum punya pinjaman aktif.
            $this->eligibility->ensureMemberEligible((int) $member->row_id);

            $principal = (float) $data['principal_amount'];
            $serviceRateTotal = (float) $data['service_rate_total'];
            $term = (int) $data['term_months'];
            $method = $data['installment_method'];
            $principalFreq = $data['principal_frequency'];
            $interestFreq = $data['interest_frequency'];
            $principalGraceMonths = (int) ($data['principal_grace_months'] ?? 0);
            $interestGraceMonths = (int) ($data['interest_grace_months'] ?? 0);

            $principalPeriods = $this->periods($principalFreq, $term, $principalGraceMonths);
            $interestPeriods = $this->periods($interestFreq, $term, $interestGraceMonths);
            $principalRatePerPeriod = $principalPeriods > 0 ? round($serviceRateTotal / $principalPeriods, 4) : 0.0;
            $interestRatePerPeriod = $interestPeriods > 0 ? round($serviceRateTotal / $interestPeriods, 4) : 0.0;

            $collateral = $this->normalizeCollateral($data['collateral'] ?? null);

            $loan = Loan::query()->create([
                'legacy_source' => 'member_loan',
                'loan_product_row_id' => $product->row_id,
                'sequence_number' => 1,
                'proposed_at' => $data['proposed_at'],
                'principal_amount' => $principal,
                'interest_rate' => $principalRatePerPeriod,
                'service_rate_total' => $serviceRateTotal,
                'term_months' => $term,
                'installment_method' => $method,
                'principal_frequency' => $principalFreq,
                'interest_frequency' => $interestFreq,
                'principal_grace_months' => $principalGraceMonths,
                'interest_grace_months' => $interestGraceMonths,
                'rounding_step' => isset($data['rounding_step']) && $data['rounding_step'] !== '' ? (int) $data['rounding_step'] : null,
                'collateral' => $collateral,
                'verification_remarks' => $data['verification_remarks'] ?? null,
                'status' => 'draft',
                'created_by_user_id' => $userId,
            ]);

            $loan->borrower()->create([
                'member_row_id' => $member->row_id,
                'group_row_id' => null,
            ]);

            $this->regenerateIndividualSchedule(
                loan: $loan,
                principal: $principal,
                termMonths: $term,
                serviceRateTotal: $serviceRateTotal,
                principalFrequency: $this->mapFrequencyToSystemId($principalFreq, $principalGraceMonths),
                interestFrequency: $this->mapFrequencyToSystemId($interestFreq, $interestGraceMonths),
                principalGraceMonths: $principalGraceMonths,
                interestGraceMonths: $interestGraceMonths,
                disbursementDate: CarbonImmutable::parse((string) $data['proposed_at']),
            );

            $loan->statusHistories()->create([
                'from_status' => null,
                'to_status' => 'draft',
                'principal_amount' => $principal,
                'product_row_id' => $product->row_id,
                'term_months' => $term,
                'service_rate_total' => $serviceRateTotal,
                'principal_frequency' => $principalFreq,
                'interest_frequency' => $interestFreq,
                'principal_grace_months' => $principalGraceMonths,
                'interest_grace_months' => $interestGraceMonths,
                'notes' => 'Proposal pinjaman individu didaftarkan.',
                'changed_by_user_id' => $userId,
                'changed_at' => now(),
            ]);

            return $loan->fresh(['product', 'borrower.member.person', 'installments']);
        });
    }

    public function recordStatusTransition(Loan $loan, ?string $from, string $to, int $userId, ?string $notes = null): void
    {
        $loan->statusHistories()->create([
            'from_status' => $from,
            'to_status' => $to,
            'principal_amount' => (float) $loan->principal_amount,
            'product_row_id' => $loan->loan_product_row_id,
            'term_months' => (int) $loan->term_months,
            'notes' => $notes,
            'changed_by_user_id' => $userId,
            'changed_at' => now(),
        ]);
    }

    public function updateProposal(Loan $loan, array $data, int $userId): Loan
    {
        return DB::connection('tenant')->transaction(function () use ($loan, $data): Loan {
            $loan->update([
                'proposed_at' => $data['proposed_at'],
                'principal_amount' => (float) $data['principal_amount'],
                'service_rate_total' => (float) $data['service_rate_total'],
                'term_months' => (int) $data['term_months'],
                'installment_method' => $data['installment_method'],
                'principal_frequency' => $data['principal_frequency'],
                'interest_frequency' => $data['interest_frequency'],
                'rounding_step' => array_key_exists('rounding_step', $data) && $data['rounding_step'] !== '' ? (int) $data['rounding_step'] : $loan->rounding_step,
            ]);

            $previousBeneficiaries = $loan->beneficiaries()->pluck('member_row_id', 'allocated_amount')->all();
            $incoming = $data['beneficiary_amounts'] ?? [];

            $keep = [];
            foreach ($incoming as $memberRowId => $amount) {
                $id = (int) $memberRowId;
                $amount = (float) $amount;
                $loan->beneficiaries()->updateOrCreate(
                    ['member_row_id' => $id],
                    ['proposed_amount' => $amount, 'allocated_amount' => $amount],
                );
                $keep[] = $id;
            }

            $loan->beneficiaries()->whereNotIn('member_row_id', $keep)->delete();

            $this->regenerateInstallmentSchedule($loan, (float) $data['principal_amount']);

            $loan->refresh();
            $loan->load(['product', 'borrower.group', 'committee', 'beneficiaries', 'installments']);

            return $loan;
        });
    }

    public function updateIndividualProposal(Loan $loan, array $data, int $userId): Loan
    {
        if ((string) $loan->legacy_source !== 'member_loan') {
            throw new DomainException('Update proposal individu hanya untuk pinjaman individu.');
        }

        if (! in_array($loan->status, ['draft', 'verified'], true)) {
            throw new DomainException('Proposal tidak dapat diedit setelah masuk tahap alokasi.');
        }

        return DB::connection('tenant')->transaction(function () use ($loan, $data, $userId): Loan {
            $principal = (float) $data['principal_amount'];
            $serviceRateTotal = (float) $data['service_rate_total'];
            $term = (int) $data['term_months'];
            $principalFreq = $data['principal_frequency'];
            $interestFreq = $data['interest_frequency'];
            $principalGraceMonths = (int) ($data['principal_grace_months'] ?? 0);
            $interestGraceMonths = (int) ($data['interest_grace_months'] ?? 0);

            $principalPeriods = $this->periods($principalFreq, $term, $principalGraceMonths);
            $interestPeriods = $this->periods($interestFreq, $term, $interestGraceMonths);
            $principalRatePerPeriod = $principalPeriods > 0 ? round($serviceRateTotal / $principalPeriods, 4) : 0.0;
            $interestRatePerPeriod = $interestPeriods > 0 ? round($serviceRateTotal / $interestPeriods, 4) : 0.0;

            $collateral = $this->normalizeCollateral($data['collateral'] ?? null);

            $loan->update([
                'proposed_at' => $data['proposed_at'],
                'principal_amount' => $principal,
                'interest_rate' => $principalRatePerPeriod,
                'service_rate_total' => $serviceRateTotal,
                'term_months' => $term,
                'installment_method' => $data['installment_method'],
                'principal_frequency' => $principalFreq,
                'interest_frequency' => $interestFreq,
                'principal_grace_months' => $principalGraceMonths,
                'interest_grace_months' => $interestGraceMonths,
                'rounding_step' => isset($data['rounding_step']) && $data['rounding_step'] !== '' ? (int) $data['rounding_step'] : $loan->rounding_step,
                'collateral' => $collateral,
                'verification_remarks' => $data['verification_remarks'] ?? null,
            ]);

            // Hapus jadwal angsuran lama (yang masih rancangan, status draft/verified tidak punya pembayaran).
            $loan->installments()->delete();

            $this->regenerateIndividualSchedule(
                loan: $loan,
                principal: $principal,
                termMonths: $term,
                serviceRateTotal: $serviceRateTotal,
                principalFrequency: $this->mapFrequencyToSystemId($principalFreq, $principalGraceMonths),
                interestFrequency: $this->mapFrequencyToSystemId($interestFreq, $interestGraceMonths),
                principalGraceMonths: $principalGraceMonths,
                interestGraceMonths: $interestGraceMonths,
                disbursementDate: CarbonImmutable::parse((string) $data['proposed_at']),
            );

            $loan->statusHistories()->create([
                'from_status' => $loan->status,
                'to_status' => $loan->status,
                'principal_amount' => $principal,
                'product_row_id' => $loan->loan_product_row_id,
                'term_months' => $term,
                'service_rate_total' => $serviceRateTotal,
                'principal_frequency' => $principalFreq,
                'interest_frequency' => $interestFreq,
                'principal_grace_months' => $principalGraceMonths,
                'interest_grace_months' => $interestGraceMonths,
                'notes' => 'Proposal pinjaman individu diperbarui.',
                'changed_by_user_id' => $userId,
                'changed_at' => now(),
            ]);

            return $loan->fresh(['product', 'borrower.member.person', 'installments']);
        });
    }

    public function deleteProposal(Loan $loan): void
    {
        if ($loan->status !== 'draft') {
            throw new RuntimeException('Hanya pinjaman dengan status draft / proposal yang dapat dihapus.');
        }

        if ($loan->journal_entry_row_id !== null || $loan->disbursement_journal_row_id !== null) {
            throw new RuntimeException('Pinjaman yang sudah memiliki pencatatan jurnal tidak dapat dihapus.');
        }

        DB::connection('tenant')->transaction(function () use ($loan): void {
            $loan->beneficiaries()->delete();
            $loan->borrower()->delete();
            $loan->committee()->delete();
            $loan->installments()->delete();
            $loan->statusHistories()->delete();
            $loan->delete();
        });
    }

    public function removeBeneficiary(Loan $loan, int $memberRowId, int $userId): Loan
    {
        if (! in_array($loan->status, ['draft', 'verified'], true)) {
            throw new RuntimeException('Pemanfaat hanya dapat dihapus saat status draft atau verified.');
        }

        return DB::connection('tenant')->transaction(function () use ($loan, $memberRowId): Loan {
            $beneficiary = $loan->beneficiaries()->where('member_row_id', $memberRowId)->first();
            if ($beneficiary === null) {
                throw new RuntimeException('Pemanfaat tidak ditemukan pada pinjaman ini.');
            }

            $beneficiary->delete();

            $loan->load(['product', 'borrower.group', 'committee', 'beneficiaries', 'installments']);

            return $loan;
        });
    }

    /**
     * One-shot committee fill for loans missing officers (e.g. legacy import).
     * After save, committee cannot be changed.
     *
     * @param  array{chair_id: int, secretary_id: int, treasurer_id: int}  $data
     */
    public function setCommittee(Loan $loan, array $data, int $userId): Loan
    {
        return DB::connection('tenant')->transaction(function () use ($loan, $data, $userId): Loan {
            $loan = Loan::query()->lockForUpdate()->findOrFail($loan->row_id);
            $loan->load('committee');

            if ($loan->committee->isNotEmpty()) {
                throw new RuntimeException('Pengurus pinjaman sudah diisi dan tidak dapat diganti.');
            }

            $positions = [
                'chair' => (int) $data['chair_id'],
                'secretary' => (int) $data['secretary_id'],
                'treasurer' => (int) $data['treasurer_id'],
            ];
            if (count(array_unique(array_values($positions))) < 3) {
                throw new RuntimeException('Ketua, sekretaris, dan bendahara harus orang yang berbeda.');
            }

            $today = now()->toDateString();
            foreach ($positions as $position => $memberRowId) {
                $member = Member::query()->with('person')->where('row_id', $memberRowId)->first();
                if ($member === null) {
                    throw new RuntimeException("Anggota untuk posisi {$position} tidak ditemukan.");
                }
                LoanCommittee::query()->create([
                    'loan_row_id' => $loan->row_id,
                    'position' => $position,
                    'member_row_id' => $memberRowId,
                    'member_name_snapshot' => $member->person?->full_name,
                    'snapshot_at' => $loan->proposed_at?->toDateString() ?? $today,
                ]);
            }

            unset($userId); // reserved for audit later

            return $loan->fresh(['product', 'borrower.group', 'committee', 'beneficiaries', 'installments', 'payments.allocations']);
        });
    }

    public function verify(Loan $loan, array $data, int $userId): Loan
    {
        return DB::connection('tenant')->transaction(function () use ($loan, $data, $userId): Loan {
            $fromStatus = $loan->status;
            $verificationAmount = array_key_exists('verification_amount', $data) && $data['verification_amount'] !== null
                ? (float) $data['verification_amount']
                : (float) $loan->principal_amount;

            $verifiedAmounts = $data['verified_amounts'] ?? null;
            $isMemberLoan = (string) $loan->legacy_source === 'member_loan';

            if ($isMemberLoan) {
                // Pinjaman individu: skip beneficiaries loop
            } elseif (is_array($verifiedAmounts) && $verifiedAmounts !== []) {
                foreach ($verifiedAmounts as $memberRowId => $amount) {
                    $loan->beneficiaries()->where('member_row_id', (int) $memberRowId)->update([
                        'verified_amount' => (float) $amount,
                    ]);
                }
            } else {
                foreach ($loan->beneficiaries()->get() as $beneficiary) {
                    $beneficiary->update(['verified_amount' => $beneficiary->proposed_amount ?? $beneficiary->allocated_amount]);
                }
            }

            $termMonths = $this->optionalInteger($data, 'term_months', (int) $loan->term_months);
            $serviceRateTotal = $this->optionalFloat($data, 'service_rate_total', (float) $loan->service_rate_total);
            $principalFrequency = $data['principal_frequency'] ?? (string) $loan->principal_frequency;
            $interestFrequency = $data['interest_frequency'] ?? (string) $loan->interest_frequency;
            $principalGraceMonths = $this->optionalInteger($data, 'principal_grace_months', (int) $loan->principal_grace_months);
            $interestGraceMonths = $this->optionalInteger($data, 'interest_grace_months', (int) $loan->interest_grace_months);

            $loan->update([
                'verified_at' => $data['verified_at'],
                'verification_notes' => $data['verification_notes'] ?? null,
                // Legacy update V menulis jangka/pros_jasa/sistem angsuran ke
                // kolom pinjaman, tetapi nominal `proposal` tetap terpisah.
                'term_months' => $termMonths,
                'service_rate_total' => $serviceRateTotal,
                'principal_frequency' => $principalFrequency,
                'interest_frequency' => $interestFrequency,
                'principal_grace_months' => $principalGraceMonths,
                'interest_grace_months' => $interestGraceMonths,
                'status' => 'verified',
            ]);

            $loan->statusHistories()->create([
                'from_status' => $fromStatus,
                'to_status' => 'verified',
                'principal_amount' => $verificationAmount,
                'product_row_id' => $loan->loan_product_row_id,
                'term_months' => $termMonths,
                'service_rate_total' => $serviceRateTotal,
                'principal_frequency' => $principalFrequency,
                'interest_frequency' => $interestFrequency,
                'principal_grace_months' => $principalGraceMonths,
                'interest_grace_months' => $interestGraceMonths,
                'notes' => $data['verification_notes'] ?? null,
                'changed_by_user_id' => $userId,
                'changed_at' => now(),
            ]);

            return $loan->fresh(['product', 'borrower.group', 'borrower.member', 'committee', 'beneficiaries', 'installments']);
        });
    }

    public function approve(Loan $loan, array $data, int $userId): Loan
    {
        return DB::connection('tenant')->transaction(function () use ($loan, $data, $userId): Loan {
            $fromStatus = $loan->status;

            // Pinjaman individu: tidak ada beneficiaries, principal_amount dari loan
            if ((string) $loan->legacy_source === 'member_loan') {
                $verification = $loan->statusHistories()
                    ->where('to_status', 'verified')
                    ->orderByDesc('changed_at')
                    ->first();
                // Legacy tahap W memakai nominal `alokasi` dari form; nilai ini
                // boleh berbeda dari proposal maupun hasil verifikasi.
                $allocationAmount = $this->optionalFloat(
                    $data,
                    'allocation_amount',
                    (float) ($verification?->principal_amount ?? $loan->principal_amount),
                );
                $termMonths = $this->optionalInteger($data, 'term_months', (int) ($verification?->term_months ?? $loan->term_months));
                $serviceRateTotal = $this->optionalFloat($data, 'service_rate_total', (float) ($verification?->service_rate_total ?? $loan->service_rate_total));
                $principalFrequency = $data['principal_frequency'] ?? (string) ($verification?->principal_frequency ?? $loan->principal_frequency);
                $interestFrequency = $data['interest_frequency'] ?? (string) ($verification?->interest_frequency ?? $loan->interest_frequency);
                $principalGraceMonths = $this->optionalInteger($data, 'principal_grace_months', (int) ($verification?->principal_grace_months ?? $loan->principal_grace_months));
                $interestGraceMonths = $this->optionalInteger($data, 'interest_grace_months', (int) ($verification?->interest_grace_months ?? $loan->interest_grace_months));

                $loan->update([
                    'approved_at' => $data['approved_at'],
                    'funded_at' => $data['planned_disbursed_at'],
                    'principal_amount' => $allocationAmount,
                    'spk_no' => array_key_exists('spk_no', $data) && $data['spk_no'] !== null && $data['spk_no'] !== ''
                        ? (string) $data['spk_no']
                        : $loan->spk_no,
                    'term_months' => $termMonths,
                    'service_rate_total' => $serviceRateTotal,
                    'principal_frequency' => $principalFrequency,
                    'interest_frequency' => $interestFrequency,
                    'principal_grace_months' => $principalGraceMonths,
                    'interest_grace_months' => $interestGraceMonths,
                    'status' => 'waiting',
                ]);

                $this->regenerateIndividualSchedule(
                    loan: $loan,
                    principal: $allocationAmount,
                    termMonths: $termMonths,
                    serviceRateTotal: $serviceRateTotal,
                    principalFrequency: $this->mapFrequencyToSystemId($principalFrequency, $principalGraceMonths),
                    interestFrequency: $this->mapFrequencyToSystemId($interestFrequency, $interestGraceMonths),
                    principalGraceMonths: $principalGraceMonths,
                    interestGraceMonths: $interestGraceMonths,
                    disbursementDate: CarbonImmutable::parse((string) $data['planned_disbursed_at']),
                );

                $defaultNotes = sprintf('Alokasi pinjaman individu ditetapkan sebesar %s. Rencana pencairan: %s.', number_format($allocationAmount, 2, ',', '.'), $data['planned_disbursed_at']);
                $loan->statusHistories()->create([
                    'from_status' => $fromStatus,
                    'to_status' => 'waiting',
                    'principal_amount' => $allocationAmount,
                    'product_row_id' => $loan->loan_product_row_id,
                    'term_months' => $termMonths,
                    'service_rate_total' => $serviceRateTotal,
                    'principal_frequency' => $principalFrequency,
                    'interest_frequency' => $interestFrequency,
                    'principal_grace_months' => $principalGraceMonths,
                    'interest_grace_months' => $interestGraceMonths,
                    'notes' => $data['allocation_notes'] ?? $defaultNotes,
                    'changed_by_user_id' => $userId,
                    'changed_at' => now(),
                ]);

                return $loan->fresh();
            }

            $loan->loadMissing('beneficiaries');
            $byMember = $loan->beneficiaries->keyBy('member_row_id');
            foreach ($data['beneficiaries'] as $row) {
                $memberId = (int) $row['member_row_id'];
                $beneficiary = $byMember->get($memberId);
                if ($beneficiary !== null) {
                    $beneficiary->update(['allocated_amount' => (float) $row['allocated_amount']]);
                }
            }

            $totalAllocated = collect($data['beneficiaries'])->sum(fn ($row) => (float) $row['allocated_amount']);
            $allocatedPrincipal = (float) ($data['allocated_principal'] ?? $totalAllocated);
            $verification = $loan->statusHistories()
                ->where('to_status', 'verified')
                ->orderByDesc('changed_at')
                ->first();
            $termMonths = $this->optionalInteger($data, 'term_months', (int) ($verification?->term_months ?? $loan->term_months));
            $serviceRateTotal = $this->optionalFloat($data, 'service_rate_total', (float) ($verification?->service_rate_total ?? $loan->service_rate_total));
            $principalFrequency = $data['principal_frequency'] ?? (string) ($verification?->principal_frequency ?? $loan->principal_frequency);
            $interestFrequency = $data['interest_frequency'] ?? (string) ($verification?->interest_frequency ?? $loan->interest_frequency);
            $principalGraceMonths = $this->optionalInteger($data, 'principal_grace_months', (int) ($verification?->principal_grace_months ?? $loan->principal_grace_months));
            $interestGraceMonths = $this->optionalInteger($data, 'interest_grace_months', (int) ($verification?->interest_grace_months ?? $loan->interest_grace_months));

            $loan->update([
                'approved_at' => $data['approved_at'],
                'funded_at' => $data['planned_disbursed_at'],
                'principal_amount' => $totalAllocated,
                'term_months' => $termMonths,
                'service_rate_total' => $serviceRateTotal,
                'principal_frequency' => $principalFrequency,
                'interest_frequency' => $interestFrequency,
                'principal_grace_months' => $principalGraceMonths,
                'interest_grace_months' => $interestGraceMonths,
                'status' => 'waiting',
            ]);

            $this->regenerateInstallmentSchedule($loan, $totalAllocated);

            $defaultNotes = sprintf('Alokasi ditetapkan untuk %d anggota dengan total %s. Rencana pencairan: %s.', count($data['beneficiaries']), number_format($totalAllocated, 2, ',', '.'), $data['planned_disbursed_at']);

            $loan->statusHistories()->create([
                'from_status' => $fromStatus,
                'to_status' => 'waiting',
                'principal_amount' => $totalAllocated,
                'product_row_id' => $loan->loan_product_row_id,
                'term_months' => $termMonths,
                'service_rate_total' => $serviceRateTotal,
                'principal_frequency' => $principalFrequency,
                'interest_frequency' => $interestFrequency,
                'principal_grace_months' => $principalGraceMonths,
                'interest_grace_months' => $interestGraceMonths,
                'notes' => $data['allocation_notes'] ?? $defaultNotes,
                'changed_by_user_id' => $userId,
                'changed_at' => now(),
            ]);

            return $loan->fresh();
        });
    }

    public function disburse(Loan $loan, array $data, int $userId): Loan
    {
        return DB::connection('tenant')->transaction(function () use ($loan, $data, $userId): Loan {
            // Mirror SIUPK original (PelaporanController::pinjamanCair):
            // - tgl_cair TIDAK boleh sebelum tgl_setujui.
            // - tgl_cair TIDAK boleh sebelum tgl_pakai_aplikasi.
            $disbursedAt = (string) $data['disbursed_at'];
            if ($loan->approved_at && $disbursedAt < $loan->approved_at->toDateString()) {
                throw new DomainException(sprintf(
                    'Tanggal cair (%s) tidak boleh sebelum Tanggal Setujui (%s).',
                    $disbursedAt,
                    $loan->approved_at->toDateString(),
                ));
            }
            $appStartDate = $this->resolveApplicationStartDate();
            if ($appStartDate !== null && $disbursedAt < $appStartDate) {
                throw new DomainException(sprintf(
                    'Tanggal cair (%s) tidak boleh sebelum Tanggal Pakai Aplikasi (%s).',
                    $disbursedAt,
                    $appStartDate,
                ));
            }

            $fromStatus = $loan->status;
            $isMemberLoan = (string) $loan->legacy_source === 'member_loan';
            $totalAllocated = $isMemberLoan
                ? (float) $loan->principal_amount
                : (float) $loan->beneficiaries()->sum('allocated_amount');

            $loan->update([
                'disbursed_at' => $data['disbursed_at'],
                'disbursement_account_row_id' => (int) $data['disbursement_account_row_id'],
                'disbursement_notes' => $data['disbursement_notes'] ?? null,
                'status' => 'active',
                'spk_no' => array_key_exists('spk_no', $data) && trim((string) $data['spk_no']) !== ''
                    ? (string) $data['spk_no']
                    : $loan->spk_no,
                'disbursement_slot' => $data['disbursement_slot'] ?? $loan->disbursement_slot,
                'funding_source' => array_key_exists('funding_source', $data) && $data['funding_source'] !== null && $data['funding_source'] !== ''
                    ? (int) $data['funding_source']
                    : $loan->funding_source,
                'verification_remarks' => $data['verification_remarks'] ?? $loan->verification_remarks,
            ]);

            // Pacuan meregenerasi rencana angsuran saat pencairan (`generate($id)` dengan
            // `?save=true`), memakai tgl_cair terbaru. Lakukan hal yang sama supaya jadwal
            // aktif memakai tanggal cair aktual, bukan tanggal rencana.
            if ($isMemberLoan) {
                $this->regenerateIndividualSchedule(
                    loan: $loan,
                    principal: $totalAllocated,
                    termMonths: (int) $loan->term_months,
                    serviceRateTotal: (float) ($loan->service_rate_total ?? 0),
                    principalFrequency: $this->mapFrequencyToSystemId(
                        (string) ($loan->principal_frequency ?: 'monthly'),
                        (int) ($loan->principal_grace_months ?? 0),
                    ),
                    interestFrequency: $this->mapFrequencyToSystemId(
                        (string) ($loan->interest_frequency ?: $loan->principal_frequency ?: 'monthly'),
                        (int) ($loan->interest_grace_months ?? 0),
                    ),
                    principalGraceMonths: (int) ($loan->principal_grace_months ?? 0),
                    interestGraceMonths: (int) ($loan->interest_grace_months ?? 0),
                    disbursementDate: CarbonImmutable::parse($disbursedAt),
                );
            } else {
                // Legacy juga memanggil generate(save) saat pencairan kelompok,
                // sehingga jatuh tempo mengikuti tgl_cair aktual.
                $this->regenerateInstallmentSchedule(
                    loan: $loan,
                    principal: $totalAllocated,
                    scheduleDate: CarbonImmutable::parse($disbursedAt),
                );
            }

            $loan->statusHistories()->create([
                'from_status' => $fromStatus,
                'to_status' => 'active',
                'principal_amount' => $totalAllocated,
                'product_row_id' => $loan->loan_product_row_id,
                'term_months' => (int) $loan->term_months,
                'service_rate_total' => (float) $loan->service_rate_total,
                'principal_frequency' => $loan->principal_frequency,
                'interest_frequency' => $loan->interest_frequency,
                'principal_grace_months' => (int) $loan->principal_grace_months,
                'interest_grace_months' => (int) $loan->interest_grace_months,
                'notes' => $data['disbursement_notes'] ?? null,
                'changed_by_user_id' => $userId,
                'changed_at' => now(),
            ]);

            if ($totalAllocated > 0) {
                $cashAccount = Account::on('tenant')
                    ->where('row_id', (int) $data['disbursement_account_row_id'])
                    ->lockForUpdate()
                    ->firstOrFail();
                $productCode = (string) ($loan->product?->code ?? '');
                $receivableAccount = $this->resolveReceivableAccount($productCode, $loan);
                $disbursedAt = CarbonImmutable::parse((string) $data['disbursed_at'])->toDateString();

                // Cegah pencairan yang membuat saldo kas/bank negatif. Saldo
                // dihitung dari jurnal posted + saldo awal pada tanggal cair.
                // Tenant yang belum memiliki saldo awal/jurnal kas sama sekali
                // (mis. data uji/migrasi belum lengkap) tetap diizinkan agar
                // alur lama tidak terhenti; penjagaan aktif setelah kas punya
                // riwayat saldo.
                $cashBalance = $this->balances
                    ->asOfRaw($cashAccount, CarbonImmutable::parse($disbursedAt))['signed'];

                if ($this->cashAccountHasHistory($cashAccount) && round($cashBalance, 2) < round($totalAllocated, 2)) {
                    throw ValidationException::withMessages([
                        'disbursement_account_row_id' => sprintf(
                            'Saldo %s tidak mencukupi. Saldo tersedia Rp %s, kebutuhan pencairan Rp %s.',
                            $cashAccount->name,
                            number_format((float) $cashBalance, 2, ',', '.'),
                            number_format((float) $totalAllocated, 2, ',', '.'),
                        ),
                    ]);
                }

                $this->ensureFiscalPeriod($disbursedAt);
                $this->createDisbursementJournal(
                    loan: $loan,
                    cashAccount: $cashAccount,
                    receivableAccount: $receivableAccount,
                    totalAmount: $totalAllocated,
                    disbursedAt: $disbursedAt,
                    userId: $userId,
                );
            }

            return $loan->fresh();
        });
    }

    private function cashAccountHasHistory(Account $account): bool
    {
        $tenantId = $this->tenantContext->id();

        $hasJournal = DB::connection('tenant')
            ->table('journal_lines as lines')
            ->join('journal_entries as entries', function ($join): void {
                $join->on('entries.tenant_id', '=', 'lines.tenant_id')
                    ->on('entries.row_id', '=', 'lines.journal_entry_row_id');
            })
            ->where('lines.tenant_id', $tenantId)
            ->where('lines.account_row_id', (int) $account->row_id)
            ->where('entries.status', 'posted')
            ->exists();

        if ($hasJournal) {
            return true;
        }

        return DB::connection('tenant')
            ->table('account_opening_balances')
            ->where('tenant_id', $tenantId)
            ->where('account_row_id', (int) $account->row_id)
            ->exists();
    }

    private function resolveReceivableAccount(string $productCode, ?Loan $loan = null): Account
    {
        $legacy = $this->legacyAccount($loan, 'principal');
        if ($legacy !== null) {
            return $legacy;
        }

        return $this->resolveAccountByKey(
            productCode: $productCode,
            settingKey: 'account.pencairan_',
            defaultCodes: self::DEFAULT_RECEIVABLE_CODES,
            label: 'receivable',
        );
    }

    private function optionalInteger(array $data, string $key, int $fallback): int
    {
        return array_key_exists($key, $data) && $data[$key] !== null && $data[$key] !== ''
            ? (int) $data[$key]
            : $fallback;
    }

    private function optionalFloat(array $data, string $key, float $fallback): float
    {
        return array_key_exists($key, $data) && $data[$key] !== null && $data[$key] !== ''
            ? (float) $data[$key]
            : $fallback;
    }

    /**
     * Map nilai frekuensi (string/Next) ke sistem angsuran id (integer/pacuan).
     *
     * Pacuan memakai id integer 1/2/3/6/12/14/15/20 untuk 23 sistem angsuran legacy.
     * Next menyimpan frekuensi sebagai string ('weekly', 'biweekly', 'monthly', dst).
     * Untuk dipakai oleh MemberLoanScheduleCalculator yang expect pacuan-style integer id,
     * string frekuensi dipetakan ke id yang relevan.
     */
    private function mapFrequencyToSystemId(string $frequency, int $graceMonths = 0): string
    {
        // Kalau sudah berupa id integer (legacy import / direct call), kembalikan apa adanya.
        if (preg_match('/^\d+$/', $frequency) === 1) {
            return $frequency;
        }

        $frequency = trim($frequency);
        $grace = max(0, $graceMonths);

        if ($frequency === 'monthly') {
            return match ($grace) {
                24 => '11', // M24
                12 => '20', // M12
                6 => '26',  // M6
                3 => '14',  // M3
                2 => '15',  // M2
                1 => '25',  // M1
                default => '1',
            };
        }

        if ($frequency === 'weekly' || $frequency === 'biweekly') {
            return '12'; // Mingguan (+x*7 days)
        }

        return match ($frequency) {
            'bimonthly' => '9',        // 2 Bulan
            'quarterly' => '2',        // 3 Bulan
            'every_4_months' => '3',   // 4 Bulan
            'every_5_months' => '6',   // 5 Bulan
            'every_6_months' => '4',   // 6 Bulan
            'every_7_months' => '7',   // 7 Bulan
            'every_8_months' => '8',   // 8 Bulan
            'every_9_months' => '13',  // 9 Bulan
            'every_10_months' => '21', // 10 Bulan
            'every_11_months' => '24', // 11 Bulan
            'every_12_months' => '10', // 12 Bulan
            'every_24_months' => '22', // 24 Bulan
            'every_36_months' => '23', // 36 Bulan
            'at_maturity' => '22',     // 24 Bulan (fallback)
            default => $frequency,
        };
    }

    /**
     * Normalisasi data jaminan (collateral) dari payload Form Request menjadi array siap JSON.
     *
     * Struktur collateral yang didukung (legacy pacuan):
     *  - type        : 'kendaraan' | 'sertifikat_tanah' | 'bpkb' | 'lainnya'
     *  - description : string deskripsi (mis. "Sertifikat Hak Milik No. 123")
     *  - value       : float estimasi nilai jaminan (Rupiah)
     *  - reference   : string nomor dokumen (opsional, mis. No. BPKB / No. SHM)
     *
     * Mendukung tiga bentuk input:
     *  1. Array asosiatif dengan key di atas.
     *  2. JSON string valid.
     *  3. Null / string kosong → null.
     *
     * @return array<string, mixed>|null
     */
    private function normalizeCollateral(mixed $raw): ?array
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $raw = $decoded;
            } else {
                return null;
            }
        }

        if (! is_array($raw) || $raw === []) {
            return null;
        }

        $type = isset($raw['type']) ? trim((string) $raw['type']) : 'lainnya';
        $allowedTypes = ['kendaraan', 'sertifikat_tanah', 'bpkb', 'sk_pegawai', 'lainnya'];
        if (! in_array($type, $allowedTypes, true)) {
            $type = 'lainnya';
        }

        $description = isset($raw['description']) ? trim((string) $raw['description']) : null;
        $value = isset($raw['value']) && $raw['value'] !== '' && $raw['value'] !== null ? (float) $raw['value'] : null;
        $reference = isset($raw['reference']) ? trim((string) $raw['reference']) : null;

        // Normalisasi: string kosong ('') diperlakukan sebagai null
        if ($description === '') {
            $description = null;
        }
        if ($reference === '') {
            $reference = null;
        }

        // Rincian jaminan legacy: field per jenis jaminan, disimpan sebagai string
        // seperti request SIUPK asli (`data_jaminan[...]`).
        $detailKeys = [
            'nomor_sertifikat', 'nama_pemilik', 'alamat', 'luas', 'nilai_jual_tanah',
            'nomor', 'jenis_kendaraan', 'nopol', 'nilai_jual_kendaraan',
            'nama_pegawai', 'nama_kuitansi_penerbit',
            'nama_jaminan', 'keterangan', 'nilai_jaminan',
        ];
        $details = [];
        if (isset($raw['details']) && is_array($raw['details'])) {
            foreach ($detailKeys as $key) {
                if (! array_key_exists($key, $raw['details'])) {
                    continue;
                }

                $detail = $raw['details'][$key];
                if ($detail === null || is_array($detail) || is_object($detail)) {
                    continue;
                }

                $detail = trim((string) $detail);
                if ($detail === '') {
                    continue;
                }

                // Legacy membuang pemisah ribuan pada semua field `nilai`.
                if (str_starts_with($key, 'nilai')) {
                    $detail = (string) preg_replace('/[^\d-]/', '', $detail);
                }

                $details[$key] = $detail;
            }
        }

        if ($description === null && $value === null && $reference === null && $details === []) {
            return null;
        }

        return [
            'type' => $type,
            'description' => $description,
            'value' => $value,
            'reference' => $reference,
            'details' => $details,
            'recorded_at' => now()->toDateString(),
        ];
    }

    private function resolveRevenueAccount(string $productCode, ?Loan $loan = null): Account
    {
        $legacy = $this->legacyAccount($loan, 'revenue');
        if ($legacy !== null) {
            return $legacy;
        }

        return $this->resolveAccountByKey(
            productCode: $productCode,
            settingKey: 'account.penerimaan_jasa_',
            defaultCodes: self::DEFAULT_REVENUE_CODES,
            label: 'revenue',
        );
    }

    private function resolvePenaltyAccount(string $productCode, ?Loan $loan = null): Account
    {
        $normalized = strtolower(trim($productCode));
        $candidates = [];

        // Pinjaman hasil migrasi: kode denda pacuan adalah 4.1.02.{kode produk},
        // bukan akun yang kebetulan bernama "denda" pada chart lama Next.
        $legacy = $this->legacyAccount($loan, 'penalty');
        if ($legacy !== null) {
            return $legacy;
        }

        $configured = $this->settings->get('account.penerimaan_denda_'.$normalized);
        if (is_string($configured) && $configured !== '') {
            $account = Account::on('tenant')
                ->where('code', $configured)
                ->where('is_active', true)
                ->first();

            if ($account !== null) {
                return $account;
            }
        }

        foreach (self::DEFAULT_PENALTY_CODES[$normalized] ?? [] as $code) {
            $candidates[] = $code;
        }

        $accounts = Account::on('tenant')
            ->whereIn('code', array_values(array_unique($candidates)))
            ->where('is_active', true)
            ->get()
            ->keyBy('code');

        // Prioritaskan akun yang memang bernama "denda" agar chart lama Next
        // (denda di 4.1.01.04-06) maupun chart pacuan (denda di 4.1.02.xx)
        // sama-sama mengarah ke akun yang benar.
        foreach (array_unique($candidates) as $code) {
            $account = $accounts->get($code);
            if ($account !== null && str_contains(mb_strtolower((string) $account->name), 'denda')) {
                return $account;
            }
        }

        foreach (array_unique($candidates) as $code) {
            $account = $accounts->get($code);
            if ($account !== null) {
                return $account;
            }
        }

        throw new RuntimeException("No penalty account configured for loan product [{$productCode}].");
    }

    /**
     * Akun pacuan untuk pinjaman hasil migrasi. Kode diambil dari kolom
     * `loans.legacy_account_codes` (paling akurat), lalu snapshot migrasi,
     * lalu fallback pola `{prefix}{kode produk legacy}` untuk data lama.
     */
    private function legacyAccount(?Loan $loan, string $kind): ?Account
    {
        if ($loan === null) {
            return null;
        }

        $codes = $this->resolveLegacyAccountCodes($loan);
        $code = $codes[$kind] ?? null;
        if ($code === null) {
            return null;
        }

        return Account::on('tenant')
            ->where('code', $code)
            ->where('is_active', true)
            ->first();
    }

    /**
     * @return array{principal: ?string, revenue: ?string, penalty: ?string}
     */
    private function resolveLegacyAccountCodes(Loan $loan): array
    {
        $rowId = (int) $loan->row_id;
        $cacheKey = (int) $loan->tenant_id.':'.$rowId;
        if (array_key_exists($cacheKey, $this->legacyAccountCodeCache)) {
            return $this->legacyAccountCodeCache[$cacheKey];
        }

        $codes = [
            'principal' => null,
            'revenue' => null,
            'penalty' => null,
        ];

        $snapshot = DB::connection('tenant')->table('legacy_record_mappings')
            ->where('tenant_id', $loan->tenant_id)
            ->where('target_table', 'loans')
            ->where('target_row_id', $rowId)
            ->value('source_snapshot');

        $decoded = is_string($snapshot) && $snapshot !== ''
            ? json_decode($snapshot, true)
            : null;

        // 1) Fallback pola pacuan untuk data lama yang belum punya kode eksplisit.
        $kode = LegacyProductKode::normalize($loan->legacy_product_kode ?? null);
        if ($kode === null && is_array($decoded)) {
            $kode = LegacyProductKode::normalize($decoded['jpp_kode'] ?? null)
                ?? LegacyProductKode::fromJenisPp($decoded['jenis_pp'] ?? null);
        }
        if ($kode !== null) {
            if (in_array($kode, self::DERIVABLE_PRINCIPAL_KODES, true)) {
                $codes['principal'] = '1.1.03.'.$kode;
            }

            $number = (int) $kode;
            if ($number >= 1 && $number <= 9) {
                $codes['revenue'] = '4.1.01.'.$kode;
                $codes['penalty'] = '4.1.02.'.$kode;
            }
        }

        // 2) Kode eksplisit dari snapshot migrasi. Kehadiran key (walau null)
        // berarti snapshot baru sudah memeriksa chart legacy; null = akun itu
        // memang tidak ada dan harus fallback, bukan diturunkan dari pola.
        if (is_array($decoded)) {
            foreach (['principal', 'revenue', 'penalty'] as $kind) {
                $key = 'jpp_'.$kind.'_account';
                if (array_key_exists($key, $decoded)) {
                    $codes[$kind] = $this->normalizeAccountCode($decoded[$key], $kind);
                }
            }
        }

        // 3) Kolom loan adalah sumber utama (diisi loader/backfill). Array yang
        // ada bersifat otoritatif untuk ketiga jenis: key yang tidak ada berarti
        // akun legacy-nya tidak ada, jadi jangan diisi ulang dari pola kode.
        $stored = $loan->legacy_account_codes;
        if (is_string($stored)) {
            $stored = json_decode($stored, true);
        }
        if (is_array($stored) && $stored !== []) {
            foreach (['principal', 'revenue', 'penalty'] as $kind) {
                $codes[$kind] = $this->normalizeAccountCode($stored[$kind] ?? null, $kind);
            }
        }

        return $this->legacyAccountCodeCache[$cacheKey] = $codes;
    }

    private function normalizeAccountCode(mixed $code, string $kind): ?string
    {
        $prefix = self::LEGACY_ACCOUNT_PREFIXES[$kind] ?? null;
        $value = trim((string) $code);
        if ($prefix === null || $value === '' || ! str_starts_with($value, $prefix)) {
            return null;
        }

        return $value;
    }

    /**
     * @param  array<string, string>  $defaultCodes
     */
    private function resolveAccountByKey(string $productCode, string $settingKey, array $defaultCodes, string $label): Account
    {
        $normalized = strtolower(trim($productCode));
        $key = $settingKey.$normalized;
        $code = $this->settings->get($key);

        if (! is_string($code) || $code === '') {
            $code = $defaultCodes[$normalized] ?? null;
        }

        if (! is_string($code) || $code === '') {
            throw new RuntimeException("No {$label} account configured for loan product [{$productCode}].");
        }

        return Account::on('tenant')
            ->where('code', $code)
            ->where('is_active', true)
            ->firstOr(function () use ($code, $label): never {
                throw new RuntimeException(ucfirst($label)." account [{$code}] not found or inactive.");
            });
    }

    private function ensureFiscalPeriod(string $date): FiscalPeriod
    {
        $carbon = CarbonImmutable::parse($date);
        $year = (int) $carbon->year;
        $month = (int) $carbon->month;
        $startsAt = $carbon->startOfMonth()->toDateString();
        $endsAt = $carbon->endOfMonth()->toDateString();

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
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'status' => 'open',
        ]);
    }

    private function createDisbursementJournal(
        Loan $loan,
        Account $cashAccount,
        Account $receivableAccount,
        float $totalAmount,
        string $disbursedAt,
        int $userId,
    ): JournalEntry {
        $entry = JournalEntry::query()->create([
            'journal_number' => null,
            'transaction_date' => $disbursedAt,
            'sequence_number' => 0,
            'source_type' => 'loan',
            'source_row_id' => (int) $loan->row_id,
            'description' => sprintf('Pencairan pinjaman #%s', $loan->loan_number ?? (string) $loan->row_id),
            'status' => 'draft',
            'created_by_user_id' => $userId,
        ]);

        $entry->lines()->create([
            'line_number' => 1,
            'account_row_id' => (int) $receivableAccount->row_id,
            'organization_unit_row_id' => null,
            'description' => 'Piutang pinjaman',
            'debit' => $totalAmount,
            'credit' => 0,
        ]);

        $entry->lines()->create([
            'line_number' => 2,
            'account_row_id' => (int) $cashAccount->row_id,
            'organization_unit_row_id' => null,
            'description' => 'Kas/Bank sumber dana',
            'debit' => 0,
            'credit' => $totalAmount,
        ]);

        return $this->journalPosting->post($entry, $userId);
    }

    public function recordInstallmentPayment(array $data, int $userId): JournalEntry
    {
        $principalAmount = (float) $data['principal_amount'];
        $interestAmount = (float) $data['interest_amount'];
        $penaltyAmount = (float) ($data['penalty_amount'] ?? 0);
        $totalAmount = round($principalAmount + $interestAmount + $penaltyAmount, 2);

        if ($totalAmount <= 0) {
            throw new RuntimeException('Total nominal pokok, jasa, dan denda harus lebih dari 0.');
        }

        $transactionDate = CarbonImmutable::parse($data['transaction_date'])->toDateString();
        $this->ensureFiscalPeriod($transactionDate);

        return DB::connection('tenant')->transaction(function () use ($principalAmount, $interestAmount, $penaltyAmount, $totalAmount, $transactionDate, $data, $userId): JournalEntry {
            // 1) Lock loan row untuk mencegah double-payment dari request bersamaan.
            $loan = Loan::query()
                ->with('product')
                ->where('row_id', $data['loan_id'])
                ->lockForUpdate()
                ->firstOrFail();

            // 2) Validasi status & tanggal seperti SIUPK original.
            //    - loan harus aktif/cair/active.
            //    - tgl_transaksi TIDAK boleh sebelum tgl_cair (mirror siupk line 857).
            //    - tgl_transaksi TIDAK boleh sebelum tgl_pakai_aplikasi (mirror siupk line 873).
            if (! in_array($loan->status, ['active', 'disbursed'], true)) {
                throw new RuntimeException(
                    'Pinjaman #'.$loan->id.' berstatus "'.$loan->status.'" tidak dapat menerima angsuran. Hanya pinjaman aktif yang menerima angsuran.',
                );
            }
            if ($loan->disbursed_at && $transactionDate < $loan->disbursed_at->toDateString()) {
                throw new RuntimeException(
                    'Tanggal transaksi tidak boleh sebelum Tanggal Cair ('.$loan->disbursed_at->toDateString().').',
                );
            }
            $appStartDate = $this->resolveApplicationStartDate();
            if ($appStartDate !== null && $transactionDate < $appStartDate) {
                throw new RuntimeException(
                    'Tanggal transaksi tidak boleh sebelum Tanggal Pakai Aplikasi ('.$appStartDate.').',
                );
            }

            // 3) Validasi installment row/number konsistensi.
            $installmentRowId = isset($data['installment_row_id']) ? (int) $data['installment_row_id'] : 0;
            $installmentNumber = (int) ($data['installment_number'] ?? 0);

            // 4) Resolve akun COA (mirror siupk: '1.1.01.xx' kas umum + 1.1.03.xx piutang + 4.1.01.xx jasa + 4.1.02.xx denda).
            $cashAccount = Account::on('tenant')
                ->where('row_id', $data['cash_account_row_id'])
                ->where('is_active', true)
                ->where('is_postable', true)
                ->lockForUpdate()
                ->firstOrFail();

            $productCode = (string) ($loan->product?->code ?? '');
            $receivableAccount = $this->resolveReceivableAccount($productCode, $loan);
            $revenueAccount = $this->resolveRevenueAccount($productCode, $loan);

            // 5) Buat jurnal entry (mirror siupk: 1 baris per komponen yang > 0).
            $entry = JournalEntry::query()->create([
                'journal_number' => null,
                'transaction_date' => $transactionDate,
                'sequence_number' => 0,
                'source_type' => 'loan_installment',
                'source_row_id' => (int) $loan->row_id,
                'transaction_type' => 'angsuran',
                'description' => $data['description'],
                'status' => 'draft',
                'created_by_user_id' => $userId,
            ]);

            $lineNumber = 1;
            $entry->lines()->create([
                'line_number' => $lineNumber++,
                'account_row_id' => (int) $cashAccount->row_id,
                'organization_unit_row_id' => null,
                'description' => 'Penerimaan kas angsuran',
                'debit' => $totalAmount,
                'credit' => 0,
            ]);

            if ($principalAmount > 0) {
                $entry->lines()->create([
                    'line_number' => $lineNumber++,
                    'account_row_id' => (int) $receivableAccount->row_id,
                    'organization_unit_row_id' => null,
                    'description' => 'Angsuran pokok pinjaman',
                    'debit' => 0,
                    'credit' => $principalAmount,
                ]);
            }
            if ($interestAmount > 0) {
                $entry->lines()->create([
                    'line_number' => $lineNumber++,
                    'account_row_id' => (int) $revenueAccount->row_id,
                    'organization_unit_row_id' => null,
                    'description' => 'Pendapatan jasa pinjaman',
                    'debit' => 0,
                    'credit' => $interestAmount,
                ]);
            }
            if ($penaltyAmount > 0) {
                $penaltyAccount = $this->resolvePenaltyAccount($productCode, $loan);
                $entry->lines()->create([
                    'line_number' => $lineNumber++,
                    'account_row_id' => (int) $penaltyAccount->row_id,
                    'organization_unit_row_id' => null,
                    'description' => 'Pendapatan denda',
                    'debit' => 0,
                    'credit' => $penaltyAmount,
                ]);
            }

            $posted = $this->journalPosting->post($entry, $userId);

            // 6) Update loan_installments: principal_paid, interest_paid, penalty_paid, paid_at, running_*.
            //    KUNCI PARITAS DENGAN SIUPK: baris yang SUDAH ADA installments wajib di-update
            //    agar laporan saldo & kolek tidak selalu 0.
            $installmentTargets = $this->applyInstallmentAllocations(
                loan: $loan,
                principalPaid: $principalAmount,
                interestPaid: $interestAmount,
                penaltyPaid: $penaltyAmount,
                installmentRowId: $installmentRowId,
                installmentNumber: $installmentNumber,
                paidAt: $transactionDate,
            );

            // 6b) Catat pembayaran ke ledger `loan_payments` + alokasi komponen.
            //     Laporan LPP/kolektibilitas/OJK membaca tabel ini, bukan hanya
            //     kolom paid pada `loan_installments`.
            $this->recordLoanPayment(
                loan: $loan,
                posted: $posted,
                principalAmount: $principalAmount,
                interestAmount: $interestAmount,
                penaltyAmount: $penaltyAmount,
                installmentTargets: $installmentTargets,
                transactionDate: $transactionDate,
                data: $data,
                userId: $userId,
            );

            // 7) Catatan alokasi per-anggota (untuk pinjaman kelompok).
            // Untuk pembayaran awal (belum ada angsuran yang jatuh tempo), nomor
            // angsuran bisa kosong. Infer dari baris angsuran yang benar-benar
            // menerima pembayaran agar tracking per-anggota tetap tercatat.
            $allocations = $data['member_allocations'] ?? [];
            $trackingInstallmentNumber = $installmentNumber;
            if ($trackingInstallmentNumber <= 0) {
                $targetRowId = $installmentTargets['principal'] ?? $installmentTargets['interest'] ?? null;
                if ($targetRowId !== null) {
                    $trackingInstallmentNumber = (int) LoanInstallment::query()
                        ->where('row_id', (int) $targetRowId)
                        ->value('installment_number');
                }
            }
            if ($trackingInstallmentNumber > 0 && is_array($allocations) && $allocations !== []) {
                $this->tracking->recordMemberAllocations(
                    (int) $loan->row_id,
                    $trackingInstallmentNumber,
                    (int) $posted->row_id,
                    $allocations,
                    CarbonImmutable::parse($transactionDate),
                );
            }

            // 8) Auto-complete: jika saldo pokok sudah 0, set status completed (mirror siupk auto-L pada pelunasan).
            $this->maybeAutoComplete($loan, $userId);

            return $posted;
        });
    }

    /**
     * Simpan pembayaran angsuran ke `loan_payments` dan pecah komponennya
     * ke `loan_payment_allocations`.
     *
     * Sebelumnya hanya mobile/desktop sync yang menulis ledger ini, sehingga
     * pembayaran dari web tidak muncul di LPP, kolektibilitas, CKPN, dan OJK.
     *
     * @param  array<string, int|null>  $installmentTargets
     * @param  array<string, mixed>  $data
     */
    private function recordLoanPayment(
        Loan $loan,
        JournalEntry $posted,
        float $principalAmount,
        float $interestAmount,
        float $penaltyAmount,
        array $installmentTargets,
        string $transactionDate,
        array $data,
        int $userId,
    ): void {
        $paymentNumber = trim((string) ($data['payment_number'] ?? ''));
        if ($paymentNumber === '') {
            $paymentNumber = 'RA-'.$posted->row_id;
        }

        $reference = $data['reference_number'] ?? ($data['reference'] ?? null);

        $payment = LoanPayment::query()->create([
            'loan_row_id' => (int) $loan->row_id,
            'payment_number' => $paymentNumber,
            'paid_at' => CarbonImmutable::parse($transactionDate)->startOfDay(),
            'amount' => round($principalAmount + $interestAmount + $penaltyAmount, 2),
            'payment_method' => (string) ($data['payment_method'] ?? 'cash'),
            'reference_number' => $reference !== null && $reference !== '' ? (string) $reference : null,
            'journal_entry_row_id' => (int) $posted->row_id,
            'created_by_user_id' => $userId > 0 ? $userId : null,
        ]);

        foreach ([
            'principal' => $principalAmount,
            'interest' => $interestAmount,
            'penalty' => $penaltyAmount,
        ] as $component => $amount) {
            if (round($amount, 2) <= 0.0) {
                continue;
            }

            $payment->allocations()->create([
                'installment_row_id' => $installmentTargets[$component] ?? null,
                'component' => $component,
                'amount' => round($amount, 2),
            ]);
        }
    }

    /**
     * Update baris `loan_installments` untuk pembayaran angsuran.
     *
     * Algoritma paritas dengan SIUPK original (TransaksiController::angsuran):
     *   - Ambil angsuran yang due_date <= tgl_transaksi, sorted ascending by due_date.
     *   - Untuk angsuran #1, #2, dst: kurangi sisa_pokok_atau_jasa dengan pembayaran.
     *   - Set `paid_at` jika pembayaran >= jatuh tempo angsuran tsb.
     *   - Recompute `running_principal` & `running_interest` (alokasi - paid).
     *
     * @return array{principal: int|null, interest: int|null, penalty: int|null}
     *                                                                           row_id angsuran terakhir yang menerima tiap komponen; dipakai
     *                                                                           untuk menautkan `loan_payment_allocations.installment_row_id`.
     */
    private function applyInstallmentAllocations(
        Loan $loan,
        float $principalPaid,
        float $interestPaid,
        float $penaltyPaid,
        int $installmentRowId,
        int $installmentNumber,
        string $paidAt,
    ): array {
        // Jadwal angsuran dapat tersimpan dalam dua bentuk:
        //  - combined  : satu baris per angsuran (principal_due + interest_due), atau
        //  - split     : baris terpisah per `component` (principal / interest).
        // Karena itu pembayaran harus dialokasikan per kelompok nomor angsuran,
        // bukan menulis pokok + jasa ke baris pertama yang ditemukan.
        $query = $loan->installments()->orderBy('installment_number')->orderBy('component');
        $targets = ['principal' => null, 'interest' => null, 'penalty' => null];

        if ($installmentRowId > 0) {
            $target = $query->clone()->where('row_id', $installmentRowId)->lockForUpdate()->first();
            if ($target) {
                $rows = $query->clone()
                    ->where('installment_number', (int) $target->installment_number)
                    ->lockForUpdate()
                    ->get();
                $this->applyToInstallmentGroup($rows, $principalPaid, $interestPaid, $penaltyPaid, $paidAt);
                $targets = $this->mergeInstallmentTargets($targets, $this->groupTargetRows($rows));
            }
        } elseif ($installmentNumber > 0) {
            $rows = $query->clone()
                ->where('installment_number', $installmentNumber)
                ->lockForUpdate()
                ->get();
            if ($rows->isNotEmpty()) {
                $this->applyToInstallmentGroup($rows, $principalPaid, $interestPaid, $penaltyPaid, $paidAt);
                $targets = $this->mergeInstallmentTargets($targets, $this->groupTargetRows($rows));
            }
        } else {
            // Walk: bayar angsuran tertua dulu (mirror siupk), tetap per kelompok
            // nomor angsuran agar baris split tidak saling menimpa.
            $remainingP = $principalPaid;
            $remainingI = $interestPaid;
            $remainingD = $penaltyPaid;
            $rows = $loan->installments()
                ->whereNotNull('due_date')
                ->orderBy('due_date')
                ->orderBy('installment_number')
                ->orderBy('component')
                ->lockForUpdate()
                ->get();

            foreach ($rows->groupBy('installment_number') as $group) {
                if ($remainingP <= 0 && $remainingI <= 0 && $remainingD <= 0) {
                    break;
                }

                $applied = $this->applyToInstallmentGroup(
                    $group->values(),
                    $remainingP,
                    $remainingI,
                    $remainingD,
                    $paidAt,
                );

                if ($applied['principal'] > 0 || $applied['interest'] > 0 || $applied['penalty'] > 0) {
                    $targets = $this->mergeInstallmentTargets($targets, $this->groupTargetRows($group->values()));
                }

                $remainingP = round($remainingP - $applied['principal'], 2);
                $remainingI = round($remainingI - $applied['interest'], 2);
                $remainingD = round($remainingD - $applied['penalty'], 2);
            }
        }

        // Refresh running totals di seluruh installments (computed property).
        $this->recomputeRunningTotals($loan);

        return $targets;
    }

    /**
     * Tentukan baris target per komponen untuk satu kelompok angsuran.
     *
     * @param  Collection<int, LoanInstallment>  $rows
     * @return array{principal: int|null, interest: int|null, penalty: int|null}
     */
    private function groupTargetRows(Collection $rows): array
    {
        if ($rows->isEmpty()) {
            return ['principal' => null, 'interest' => null, 'penalty' => null];
        }

        $isSplit = $rows->contains(
            fn (LoanInstallment $row): bool => in_array((string) $row->component, ['principal', 'interest', 'penalty'], true),
        );

        if (! $isSplit) {
            $rowId = (int) $rows->first()->row_id;

            return ['principal' => $rowId, 'interest' => $rowId, 'penalty' => $rowId];
        }

        $principalRow = $rows->first(fn (LoanInstallment $row): bool => (string) $row->component === 'principal');
        $interestRow = $rows->first(fn (LoanInstallment $row): bool => (string) $row->component === 'interest');
        $penaltyRow = $rows->first(fn (LoanInstallment $row): bool => (string) $row->component === 'penalty');
        $penaltyFallback = $penaltyRow ?? $interestRow ?? $principalRow;

        return [
            'principal' => $principalRow?->row_id !== null ? (int) $principalRow->row_id : null,
            'interest' => $interestRow?->row_id !== null ? (int) $interestRow->row_id : null,
            'penalty' => $penaltyFallback?->row_id !== null ? (int) $penaltyFallback->row_id : null,
        ];
    }

    /**
     * @param  array{principal: int|null, interest: int|null, penalty: int|null}  $base
     * @param  array{principal: int|null, interest: int|null, penalty: int|null}  $next
     * @return array{principal: int|null, interest: int|null, penalty: int|null}
     */
    private function mergeInstallmentTargets(array $base, array $next): array
    {
        foreach (['principal', 'interest', 'penalty'] as $component) {
            if ($next[$component] !== null) {
                $base[$component] = $next[$component];
            }
        }

        return $base;
    }

    /**
     * Alokasikan pembayaran ke satu kelompok angsuran (combined atau split component).
     *
     * @param  Collection<int, LoanInstallment>  $rows
     * @return array{principal: float, interest: float, penalty: float} nominal yang benar-benar diterapkan
     */
    private function applyToInstallmentGroup(
        Collection $rows,
        float $principalPaid,
        float $interestPaid,
        float $penaltyPaid,
        string $paidAt,
    ): array {
        if ($rows->isEmpty()) {
            return ['principal' => 0.0, 'interest' => 0.0, 'penalty' => 0.0];
        }

        $isSplit = $rows->contains(
            fn (LoanInstallment $row): bool => in_array((string) $row->component, ['principal', 'interest', 'penalty'], true),
        );

        if (! $isSplit) {
            // Combined row: pokok & jasa berada pada baris yang sama.
            return $this->incrementInstallment($rows->first(), $principalPaid, $interestPaid, $penaltyPaid, $paidAt);
        }

        $principalRow = $rows->first(fn (LoanInstallment $row): bool => (string) $row->component === 'principal');
        $interestRow = $rows->first(fn (LoanInstallment $row): bool => (string) $row->component === 'interest');
        $penaltyRow = $rows->first(fn (LoanInstallment $row): bool => (string) $row->component === 'penalty');

        $appliedPrincipal = $principalRow !== null
            ? $this->incrementInstallmentComponent($principalRow, 'principal', $principalPaid, $paidAt)
            : 0.0;
        $appliedInterest = $interestRow !== null
            ? $this->incrementInstallmentComponent($interestRow, 'interest', $interestPaid, $paidAt)
            : 0.0;

        // Denda tidak punya baris jadwal tersendiri pada jadwal legacy; simpan pada
        // baris bunga (fallback pokok) seperti perilaku sebelumnya.
        $penaltyTarget = $penaltyRow ?? $interestRow ?? $principalRow;
        $appliedPenalty = $penaltyTarget !== null
            ? $this->incrementInstallmentPenalty($penaltyTarget, $penaltyPaid, $paidAt)
            : 0.0;

        return [
            'principal' => $appliedPrincipal,
            'interest' => $appliedInterest,
            'penalty' => $appliedPenalty,
        ];
    }

    /**
     * @return array{principal: float, interest: float, penalty: float}
     */
    private function incrementInstallment(
        LoanInstallment $installment,
        float $principalPaid,
        float $interestPaid,
        float $penaltyPaid,
        string $paidAt,
    ): array {
        $appliedPrincipal = $this->applyAmount(
            (float) $installment->principal_paid,
            (float) $installment->principal_due,
            $principalPaid,
        );
        $appliedInterest = $this->applyAmount(
            (float) $installment->interest_paid,
            (float) $installment->interest_due,
            $interestPaid,
        );
        $appliedPenalty = $this->applyAmount(
            (float) $installment->penalty_paid,
            (float) $installment->penalty_due,
            $penaltyPaid,
            capToDue: $penaltyPaid > 0 && (float) $installment->penalty_due > 0,
        );

        if ($appliedPrincipal + $appliedInterest + $appliedPenalty <= 0) {
            return ['principal' => 0.0, 'interest' => 0.0, 'penalty' => 0.0];
        }

        $newPrincipal = round((float) $installment->principal_paid + $appliedPrincipal, 2);
        $newInterest = round((float) $installment->interest_paid + $appliedInterest, 2);
        $newPenalty = round((float) $installment->penalty_paid + $appliedPenalty, 2);

        $fullyPaid = $newPrincipal >= round((float) $installment->principal_due, 2)
            && $newInterest >= round((float) $installment->interest_due, 2);

        $installment->update([
            'principal_paid' => $newPrincipal,
            'interest_paid' => $newInterest,
            'penalty_paid' => $newPenalty,
            'paid_at' => $fullyPaid ? $paidAt : $installment->paid_at,
            'status' => $fullyPaid ? 'paid' : 'partial',
        ]);

        return [
            'principal' => $appliedPrincipal,
            'interest' => $appliedInterest,
            'penalty' => $appliedPenalty,
        ];
    }

    /**
     * Update satu baris komponen (jadwal split) tanpa menyentuh komponen lain.
     */
    private function incrementInstallmentComponent(
        LoanInstallment $installment,
        string $component,
        float $amount,
        string $paidAt,
    ): float {
        if ($amount <= 0) {
            return 0.0;
        }

        $paidField = $component === 'interest' ? 'interest_paid' : 'principal_paid';
        $dueField = $component === 'interest' ? 'interest_due' : 'principal_due';

        $applied = $this->applyAmount(
            (float) $installment->{$paidField},
            (float) $installment->{$dueField},
            $amount,
        );

        if ($applied <= 0) {
            return 0.0;
        }

        $newPaid = round((float) $installment->{$paidField} + $applied, 2);
        $fullyPaid = $newPaid >= round((float) $installment->{$dueField}, 2);

        $installment->update([
            $paidField => $newPaid,
            'paid_at' => $fullyPaid ? $paidAt : $installment->paid_at,
            'status' => $fullyPaid ? 'paid' : 'partial',
        ]);

        return $applied;
    }

    private function incrementInstallmentPenalty(
        LoanInstallment $installment,
        float $amount,
        string $paidAt,
    ): float {
        if ($amount <= 0) {
            return 0.0;
        }

        $penaltyDue = round((float) $installment->penalty_due, 2);
        $applied = $this->applyAmount(
            (float) $installment->penalty_paid,
            $penaltyDue,
            $amount,
            capToDue: $penaltyDue > 0,
        );

        if ($applied <= 0) {
            return 0.0;
        }

        $installment->update([
            'penalty_paid' => round((float) $installment->penalty_paid + $applied, 2),
            'paid_at' => $installment->paid_at ?? $paidAt,
        ]);

        return $applied;
    }

    private function applyAmount(float $paid, float $due, float $amount, bool $capToDue = true): float
    {
        if ($amount <= 0) {
            return 0.0;
        }

        if (! $capToDue) {
            return round($amount, 2);
        }

        $remaining = max(0.0, round($due - $paid, 2));

        return round(min($amount, $remaining), 2);
    }

    /**
     * Recompute running_principal & running_interest untuk seluruh angsuran
     * pinjaman setelah pembayaran. `running_*` = sisa tagihan kumulatif
     * (alokasi - paid) sesuai field di LoanInstallment::$casts.
     */
    private function recomputeRunningTotals(Loan $loan): void
    {
        $totalPrincipal = (float) $loan->principal_amount;
        $installments = $loan->installments()
            ->orderBy('installment_number')
            ->get();

        $cumPaidPrincipal = 0.0;
        foreach ($installments as $row) {
            $cumPaidPrincipal += (float) $row->principal_paid;
            $runningPrincipal = round($totalPrincipal - $cumPaidPrincipal, 2);
            $runningInterest = round(
                max(0.0, (float) $row->interest_due - (float) $row->interest_paid),
                2,
            );
            $row->update([
                'running_principal' => max(0, $runningPrincipal),
                'running_interest' => max(0, $runningInterest),
            ]);
        }
    }

    /**
     * Jika seluruh angsuran pokok sudah lunas → auto-`completed` (mirror siupk auto-L).
     */
    private function maybeAutoComplete(Loan $loan, int $userId): void
    {
        if (! in_array($loan->status, ['active', 'disbursed'], true)) {
            return;
        }
        $loan->loadMissing('installments');
        $principalRemaining = $this->principalRemaining($loan);
        if ($principalRemaining <= 0.005) {
            $this->complete($loan, [
                'completed_at' => now()->toDateString(),
                'notes' => 'Auto-lunas: saldo pokok telah mencapai 0 setelah angsuran terakhir.',
            ], $userId);
        }
    }

    /**
     * Tentukan tanggal pakai aplikasi untuk validasi `transaction_date >= app_start_date`.
     * Sumber: setting `application_start_date` (tenant) atau fallback ke `OrganizationProfile.operational_start_date`.
     */
    private function resolveApplicationStartDate(): ?string
    {
        $profile = OrganizationProfile::query()->first();
        $start = $profile?->operational_start_date ?? $profile?->operational_start_date_v2;
        if ($start instanceof \DateTimeInterface) {
            return $start->format('Y-m-d');
        }

        return null;
    }

    public function revertToDraft(Loan $loan, int $userId): Loan
    {
        if (! in_array($loan->status, ['verified', 'waiting', 'approved'], true)) {
            throw new RuntimeException('Pinjaman hanya dapat dikembalikan ke draft dari status verified, waiting, atau approved.');
        }

        return DB::connection('tenant')->transaction(function () use ($loan, $userId): Loan {
            $fromStatus = $loan->status;

            $loan->update(['status' => 'draft']);

            $loan->statusHistories()->create([
                'from_status' => $fromStatus,
                'to_status' => 'draft',
                'notes' => 'Dikembalikan ke status proposal.',
                'changed_by_user_id' => $userId,
                'changed_at' => now(),
            ]);

            return $loan->fresh();
        });
    }

    /**
     * Write off remaining principal (penghapusan piutang kelompok).
     * Mirrors legacy /perguliran/hapus: status → written_off + journal allowance vs receivable.
     */
    public function writeOff(Loan $loan, array $data, int $userId): Loan
    {
        if (! in_array($loan->status, ['active', 'disbursed'], true)) {
            throw new RuntimeException('Penghapusan hanya untuk pinjaman aktif.');
        }

        return DB::connection('tenant')->transaction(function () use ($loan, $data, $userId): Loan {
            $loan->loadMissing(['product', 'installments', 'borrower.group']);

            $principalRemaining = $this->principalRemaining($loan);
            $interestRemaining = $this->interestRemaining($loan);

            if ($principalRemaining <= 0) {
                throw new RuntimeException('Sisa pokok harus lebih dari 0 untuk penghapusan.');
            }

            $writtenOffAt = CarbonImmutable::parse((string) $data['written_off_at']);
            $reason = isset($data['reason']) ? trim((string) $data['reason']) : '';
            $productCode = (string) ($loan->product?->code ?? '');

            $receivable = $this->resolveReceivableAccount($productCode, $loan);
            $allowance = $this->resolveAllowanceAccount($productCode);
            $this->ensureFiscalPeriod($writtenOffAt->toDateString());

            $entry = JournalEntry::query()->create([
                'journal_number' => null,
                'transaction_date' => $writtenOffAt->toDateString(),
                'sequence_number' => 0,
                'source_type' => 'loan_write_off',
                'source_row_id' => (int) $loan->row_id,
                'description' => sprintf(
                    'Penghapusan piutang pinjaman #%s%s',
                    $loan->loan_number ?? (string) $loan->row_id,
                    $reason !== '' ? ' — '.$reason : '',
                ),
                'status' => 'draft',
                'created_by_user_id' => $userId,
            ]);

            // Debit cadangan, credit piutang (legacy 1.1.04 → 1.1.03).
            $entry->lines()->create([
                'line_number' => 1,
                'account_row_id' => (int) $allowance->row_id,
                'organization_unit_row_id' => null,
                'description' => 'Cadangan kerugian piutang',
                'debit' => $principalRemaining,
                'credit' => 0,
            ]);
            $entry->lines()->create([
                'line_number' => 2,
                'account_row_id' => (int) $receivable->row_id,
                'organization_unit_row_id' => null,
                'description' => 'Piutang pinjaman dihapus',
                'debit' => 0,
                'credit' => $principalRemaining,
            ]);
            $posted = $this->journalPosting->post($entry, $userId);

            LoanWriteOff::query()->create([
                'loan_row_id' => $loan->row_id,
                'principal_balance' => $principalRemaining,
                'interest_balance' => $interestRemaining,
                'written_off_at' => $writtenOffAt,
                'reason' => $reason !== '' ? $reason : null,
                'journal_entry_row_id' => $posted->row_id,
                'approved_by_user_id' => $userId,
            ]);

            $fromStatus = $loan->status;
            $loan->update([
                'status' => 'written_off',
                'completed_at' => $writtenOffAt->toDateString(),
                'guidance_notes' => $reason !== '' ? $reason : $loan->guidance_notes,
            ]);

            $loan->statusHistories()->create([
                'from_status' => $fromStatus,
                'to_status' => 'written_off',
                'principal_amount' => $principalRemaining,
                'product_row_id' => $loan->loan_product_row_id,
                'term_months' => (int) $loan->term_months,
                'notes' => $reason !== '' ? $reason : 'Penghapusan piutang.',
                'changed_by_user_id' => $userId,
                'changed_at' => now(),
            ]);

            return $loan->fresh();
        });
    }

    /**
     * Write off a single beneficiary's remaining principal in an active loan.
     *
     * Use case: anggota meninggal/keluar mid-loan. Pinjaman kelompok tetap aktif,
     * hanya piutang anggota tersebut yang dihapusbukukan. Tercatat sebagai jurnal
     * (debit cadangan, kredit piutang) dan tambahan baris write_off pada rencana
     * angsuran di posisi N+1, dengan sisa angsuran setelahnya direduksi proporsional.
     */
    public function writeOffBeneficiary(Loan $loan, int $memberRowId, array $data, int $userId): Loan
    {
        if (! in_array($loan->status, ['active', 'disbursed'], true)) {
            throw new RuntimeException('Penghapusan pemanfaatan hanya untuk pinjaman aktif.');
        }

        return DB::connection('tenant')->transaction(function () use ($loan, $memberRowId, $data, $userId): Loan {
            $loan->loadMissing(['product', 'installments', 'beneficiaries']);

            $beneficiary = $loan->beneficiaries->firstWhere('member_row_id', $memberRowId);
            if ($beneficiary === null) {
                throw new RuntimeException('Pemanfaat tidak ditemukan pada pinjaman ini.');
            }
            if ($beneficiary->written_off_at !== null) {
                throw new RuntimeException('Pemanfaat sudah dihapusbukukan sebelumnya.');
            }

            // 1) Compute write-off amount from tracking.
            $principalPaid = (float) DB::connection('tenant')
                ->table('loan_installment_tracking')
                ->where('loan_row_id', $loan->row_id)
                ->where('member_row_id', $memberRowId)
                ->sum('principal_paid');

            $allocated = (float) $beneficiary->allocated_amount;
            $writeOffAmount = round($allocated - $principalPaid, 2);

            if ($writeOffAmount <= 0) {
                throw new RuntimeException('Tidak ada sisa pokok yang dapat dihapusbukukan (sudah lunas atau lebih).');
            }

            $N = (int) $data['installment_number'];
            $writtenOffAt = CarbonImmutable::parse((string) $data['written_off_at']);
            $reason = trim((string) ($data['reason'] ?? ''));

            // 2) Identify remaining principal periods after write-off insertion point.
            $remainingPrincipalRows = $loan->installments
                ->where('component', 'principal')
                ->where('installment_number', '>', $N)
                ->sortBy('installment_number')
                ->values();

            $R = $remainingPrincipalRows->count();

            if ($R === 0) {
                throw new RuntimeException('Tidak ada periode tersisa setelah angsuran ke-'.$N.' untuk menyerap pengurangan.');
            }

            // Validate N is within the actual schedule.
            $totalPrincipalPeriods = $loan->installments
                ->where('component', 'principal')
                ->count();
            if ($N < 1 || $N >= $totalPrincipalPeriods) {
                throw new RuntimeException('Angsuran ke-'.$N.' di luar jangkauan jadwal pinjaman (1-'.($totalPrincipalPeriods - 1).').');
            }

            $productCode = (string) ($loan->product?->code ?? '');
            $receivable = $this->resolveReceivableAccount($productCode, $loan);
            $allowance = $this->resolveAllowanceAccount($productCode);
            $this->ensureFiscalPeriod($writtenOffAt->toDateString());

            // 3) Journal entry: debit allowance, credit receivable.
            $entry = JournalEntry::query()->create([
                'journal_number' => null,
                'transaction_date' => $writtenOffAt->toDateString(),
                'sequence_number' => 0,
                'source_type' => 'loan_beneficiary_write_off',
                'source_row_id' => (int) $loan->row_id,
                'transaction_type' => 'hapus_bukuan_pemanfaat',
                'description' => sprintf(
                    'Hapus bukukan pemanfaat #%d (%s) pada pinjaman #%s%s',
                    $memberRowId,
                    $beneficiary->member?->person?->full_name ?? '—',
                    $loan->loan_number ?? (string) $loan->row_id,
                    $reason !== '' ? ' — '.$reason : ''
                ),
                'status' => 'draft',
                'created_by_user_id' => $userId,
            ]);
            $entry->lines()->create([
                'line_number' => 1,
                'account_row_id' => (int) $allowance->row_id,
                'organization_unit_row_id' => null,
                'description' => 'Cadangan kerugian piutang (pemanfaat)',
                'debit' => $writeOffAmount,
                'credit' => 0,
            ]);
            $entry->lines()->create([
                'line_number' => 2,
                'account_row_id' => (int) $receivable->row_id,
                'organization_unit_row_id' => null,
                'description' => 'Piutang pemanfaat dihapusbukukan',
                'debit' => 0,
                'credit' => $writeOffAmount,
            ]);
            $posted = $this->journalPosting->post($entry, $userId);

            // 4) UNIQUE-safe renumber via temp-offset pattern (installments > N).
            DB::connection('tenant')->statement(
                'UPDATE loan_installments SET installment_number = -(installment_number + 1) '
                ."WHERE loan_row_id = ? AND component IN ('principal', 'interest') AND installment_number > ?",
                [$loan->row_id, $N]
            );
            DB::connection('tenant')->statement(
                'UPDATE loan_installments SET installment_number = -installment_number '
                .'WHERE loan_row_id = ? AND installment_number < 0',
                [$loan->row_id]
            );

            // Same for tracking table.
            DB::connection('tenant')->statement(
                'UPDATE loan_installment_tracking SET installment_number = -(installment_number + 1) '
                .'WHERE loan_row_id = ? AND installment_number > ?',
                [$loan->row_id, $N]
            );
            DB::connection('tenant')->statement(
                'UPDATE loan_installment_tracking SET installment_number = -installment_number '
                .'WHERE loan_row_id = ? AND installment_number < 0',
                [$loan->row_id]
            );

            // 5) Proportional reduction on remaining principal rows (now at N+2..end+1).
            $perPeriod = round($writeOffAmount / $R, 2);
            $assigned = 0.0;
            $count = $R;
            foreach ($remainingPrincipalRows as $index => $row) {
                $newNumber = $row->installment_number + 1;
                if ($index === $count - 1) {
                    $reduction = round($writeOffAmount - $assigned, 2);
                } else {
                    $reduction = $perPeriod;
                    $assigned = round($assigned + $reduction, 2);
                }
                DB::connection('tenant')->table('loan_installments')
                    ->where('loan_row_id', $loan->row_id)
                    ->where('component', 'principal')
                    ->where('installment_number', $newNumber)
                    ->update([
                        'principal_due' => round((float) $row->principal_due - $reduction, 2),
                    ]);
            }

            // 6) Insert write_off row at installment_number = N+1.
            $writeOffDueDate = $loan->installments
                ->where('component', 'principal')
                ->where('installment_number', $N)
                ->first()?->due_date ?? $writtenOffAt->toDateString();

            LoanInstallment::query()->create([
                'loan_row_id' => $loan->row_id,
                'component' => 'write_off',
                'installment_number' => $N + 1,
                'due_date' => $writeOffDueDate,
                'principal_due' => $writeOffAmount,
                'interest_due' => 0,
                'principal_paid' => $writeOffAmount,
                'interest_paid' => 0,
                'penalty_due' => 0,
                'penalty_paid' => 0,
                'status' => 'paid',
                'paid_at' => $writtenOffAt,
            ]);

            // 7) Mark beneficiary.
            $beneficiary->update([
                'written_off_at' => $writtenOffAt,
                'written_off_amount' => $writeOffAmount,
            ]);

            // 8) Insert audit row.
            LoanBeneficiaryWriteOff::query()->create([
                'loan_row_id' => $loan->row_id,
                'member_row_id' => $memberRowId,
                'principal_balance' => $writeOffAmount,
                'installment_number' => $N,
                'written_off_at' => $writtenOffAt,
                'reason' => $reason !== '' ? $reason : null,
                'journal_entry_row_id' => $posted->row_id,
                'approved_by_user_id' => $userId,
            ]);

            return $loan->fresh(['installments', 'beneficiaries', 'product']);
        });
    }

    /**
     * Reschedule active loan: close old as rescheduled, open new loan with remaining principal.
     * Mirrors legacy /perguliran/rescedule.
     */
    public function reschedule(Loan $loan, array $data, int $userId): Loan
    {
        if (! in_array($loan->status, ['active', 'disbursed'], true)) {
            throw new RuntimeException('Reschedule hanya untuk pinjaman aktif.');
        }

        return DB::connection('tenant')->transaction(function () use ($loan, $data, $userId): Loan {
            $loan->loadMissing(['product', 'installments', 'borrower', 'committee', 'beneficiaries']);

            $principalRemaining = $this->principalRemaining($loan);
            if ($principalRemaining <= 0) {
                throw new RuntimeException('Sisa pokok harus lebih dari 0 untuk reschedule.');
            }

            $rescheduledAt = CarbonImmutable::parse((string) $data['rescheduled_at']);
            $term = (int) $data['term_months'];
            $serviceRateTotal = (float) $data['service_rate_total'];
            $method = (string) $data['installment_method'];
            $principalFreq = (string) $data['principal_frequency'];
            $interestFreq = (string) $data['interest_frequency'];
            $principalGraceMonths = (int) ($data['principal_grace_months'] ?? $loan->principal_grace_months);
            $interestGraceMonths = (int) ($data['interest_grace_months'] ?? $loan->interest_grace_months);

            $principalPeriods = $this->periods($principalFreq, $term, $principalGraceMonths);
            $interestPeriods = $this->periods($interestFreq, $term, $interestGraceMonths);
            $principalRatePerPeriod = $principalPeriods > 0 ? round($serviceRateTotal / $principalPeriods, 4) : 0.0;
            $interestRatePerPeriod = $interestPeriods > 0 ? round($serviceRateTotal / $interestPeriods, 4) : 0.0;

            $productCode = (string) ($loan->product?->code ?? '');
            $receivable = $this->resolveReceivableAccount($productCode, $loan);
            $cashAccountRowId = (int) ($loan->disbursement_account_row_id ?? 0);
            if ($cashAccountRowId <= 0) {
                throw new RuntimeException('Akun sumber dana pinjaman tidak ditemukan. Tidak dapat reschedule.');
            }
            $cashAccount = Account::on('tenant')->where('row_id', $cashAccountRowId)->firstOrFail();
            $this->ensureFiscalPeriod($rescheduledAt->toDateString());

            // 1) Close remaining principal as artificial settlement (legacy Angs. Resc.).
            $closeEntry = JournalEntry::query()->create([
                'journal_number' => null,
                'transaction_date' => $rescheduledAt->toDateString(),
                'sequence_number' => 0,
                'source_type' => 'loan_reschedule_close',
                'source_row_id' => (int) $loan->row_id,
                'description' => sprintf('Angs. Resc. pinjaman #%s', $loan->loan_number ?? (string) $loan->row_id),
                'status' => 'draft',
                'created_by_user_id' => $userId,
            ]);
            // Match legacy: debit kas, credit piutang.
            $closeEntry->lines()->create([
                'line_number' => 1,
                'account_row_id' => (int) $cashAccount->row_id,
                'organization_unit_row_id' => null,
                'description' => 'Pelunasan reschedule',
                'debit' => $principalRemaining,
                'credit' => 0,
            ]);
            $closeEntry->lines()->create([
                'line_number' => 2,
                'account_row_id' => (int) $receivable->row_id,
                'organization_unit_row_id' => null,
                'description' => 'Piutang dilunasi reschedule',
                'debit' => 0,
                'credit' => $principalRemaining,
            ]);
            $this->journalPosting->post($closeEntry, $userId);

            $fromStatus = $loan->status;
            $loan->update([
                'status' => 'rescheduled',
                'completed_at' => $rescheduledAt->toDateString(),
            ]);
            $loan->statusHistories()->create([
                'from_status' => $fromStatus,
                'to_status' => 'rescheduled',
                'principal_amount' => $principalRemaining,
                'product_row_id' => $loan->loan_product_row_id,
                'term_months' => (int) $loan->term_months,
                'notes' => sprintf('Reschedule. Sisa pokok %s dialihkan ke pinjaman baru.', number_format($principalRemaining, 2, ',', '.')),
                'changed_by_user_id' => $userId,
                'changed_at' => now(),
            ]);

            // 2) New loan active with remaining principal.
            $newLoan = Loan::query()->create([
                'legacy_source' => $loan->legacy_source ?: 'group_loan',
                'loan_product_row_id' => $loan->loan_product_row_id,
                // Pinjaman reschedule turunan pinjaman migrasi tetap memakai
                // kode produk & akun legacy yang sama, jangan kembali ke
                // pemetaan produk Next yang bisa berbeda.
                'legacy_product_kode' => $loan->legacy_product_kode,
                'legacy_account_codes' => $loan->legacy_account_codes,
                'sequence_number' => ((int) $loan->sequence_number) + 1,
                'proposed_at' => $rescheduledAt->toDateString(),
                'verified_at' => $rescheduledAt->toDateString(),
                'approved_at' => $rescheduledAt->toDateString(),
                'funded_at' => $rescheduledAt->toDateString(),
                'disbursed_at' => $rescheduledAt->toDateString(),
                'principal_amount' => $principalRemaining,
                'interest_rate' => $principalRatePerPeriod,
                'service_rate_total' => $serviceRateTotal,
                'term_months' => $term,
                'installment_method' => $method,
                'principal_frequency' => $principalFreq,
                'interest_frequency' => $interestFreq,
                'principal_grace_months' => $principalGraceMonths,
                'interest_grace_months' => $interestGraceMonths,
                'rounding_step' => isset($data['rounding_step']) && $data['rounding_step'] !== '' ? (int) $data['rounding_step'] : $loan->rounding_step,
                'status' => 'active',
                'verification_notes' => $loan->verification_notes,
                'disbursement_account_row_id' => $cashAccountRowId,
                'rescheduled_from_loan_row_id' => (int) $loan->row_id,
                'disbursement_notes' => sprintf('Pencairan reschedule dari pinjaman #%s', $loan->loan_number ?? (string) $loan->row_id),
                'created_by_user_id' => $userId,
            ]);

            $newLoan->borrower()->create([
                'member_row_id' => $loan->borrower?->member_row_id,
                'group_row_id' => $loan->borrower?->group_row_id,
            ]);

            foreach ($loan->committee as $member) {
                LoanCommittee::query()->create([
                    'loan_row_id' => $newLoan->row_id,
                    'position' => $member->position,
                    'member_row_id' => $member->member_row_id,
                    'member_name_snapshot' => $member->member_name_snapshot,
                    'snapshot_at' => $rescheduledAt->toDateString(),
                ]);
            }

            $isMemberLoan = (string) $loan->legacy_source === 'member_loan';
            if (! $isMemberLoan) {
                $totalAllocated = (float) $loan->beneficiaries
                    ->filter(fn ($b) => $b->written_off_at === null)
                    ->sum(fn ($b) => (float) $b->allocated_amount);
                $assigned = 0.0;
                $beneficiaries = $loan->beneficiaries
                    ->filter(fn ($b) => $b->written_off_at === null)
                    ->values();
                $count = $beneficiaries->count();
                foreach ($beneficiaries as $index => $beneficiary) {
                    if ($totalAllocated > 0) {
                        $share = $index === $count - 1
                            ? round($principalRemaining - $assigned, 2)
                            : round($principalRemaining * ((float) $beneficiary->allocated_amount / $totalAllocated), 2);
                    } else {
                        $share = $index === $count - 1
                            ? round($principalRemaining - $assigned, 2)
                            : round($principalRemaining / max(1, $count), 2);
                    }
                    $assigned = round($assigned + $share, 2);
                    LoanBeneficiary::query()->create([
                        'loan_row_id' => $newLoan->row_id,
                        'member_row_id' => $beneficiary->member_row_id,
                        'proposed_amount' => $share,
                        'verified_amount' => $share,
                        'allocated_amount' => $share,
                    ]);
                }
            }

            if ($isMemberLoan) {
                $calc = app(MemberLoanScheduleCalculator::class);
                $calc->recalculate(
                    loan: $newLoan,
                    term: $term,
                    principal: $principalRemaining,
                    principalSystem: $this->mapFrequencyToSystemId($principalFreq, $principalGraceMonths),
                    interestSystem: $this->mapFrequencyToSystemId($interestFreq, $interestGraceMonths),
                    serviceRateTotal: $serviceRateTotal,
                    interestMethod: $method,
                    disbursementDate: $rescheduledAt,
                    principalGraceMonths: $principalGraceMonths,
                    interestGraceMonths: $interestGraceMonths,
                );
            } else {
                $this->regenerateInstallmentSchedule($newLoan, $principalRemaining, $rescheduledAt);
            }

            foreach (['draft', 'verified', 'waiting', 'active'] as $to) {
                $newLoan->statusHistories()->create([
                    'from_status' => $to === 'draft' ? null : match ($to) {
                        'verified' => 'draft',
                        'waiting' => 'verified',
                        'active' => 'waiting',
                        default => null,
                    },
                    'to_status' => $to,
                    'principal_amount' => $principalRemaining,
                    'product_row_id' => $newLoan->loan_product_row_id,
                    'term_months' => $term,
                    'notes' => $to === 'draft'
                        ? sprintf('Pinjaman reschedule dari #%s.', $loan->loan_number ?? (string) $loan->row_id)
                        : ($to === 'active' ? 'Pencairan reschedule.' : null),
                    'changed_by_user_id' => $userId,
                    'changed_at' => now(),
                ]);
            }

            // 3) Redisburse new loan (legacy Pencairan Resc.: debit piutang, credit kas).
            $openEntry = JournalEntry::query()->create([
                'journal_number' => null,
                'transaction_date' => $rescheduledAt->toDateString(),
                'sequence_number' => 0,
                'source_type' => 'loan_reschedule_open',
                'source_row_id' => (int) $newLoan->row_id,
                'description' => sprintf('Pencairan Resc. pinjaman #%s', $newLoan->loan_number ?? (string) $newLoan->row_id),
                'status' => 'draft',
                'created_by_user_id' => $userId,
            ]);
            $openEntry->lines()->create([
                'line_number' => 1,
                'account_row_id' => (int) $receivable->row_id,
                'organization_unit_row_id' => null,
                'description' => 'Piutang pinjaman reschedule',
                'debit' => $principalRemaining,
                'credit' => 0,
            ]);
            $openEntry->lines()->create([
                'line_number' => 2,
                'account_row_id' => (int) $cashAccount->row_id,
                'organization_unit_row_id' => null,
                'description' => 'Kas/Bank sumber dana reschedule',
                'debit' => 0,
                'credit' => $principalRemaining,
            ]);
            $this->journalPosting->post($openEntry, $userId);

            return $newLoan->fresh(['product', 'borrower.group', 'committee', 'beneficiaries', 'installments']);
        });
    }

    public function cancelReschedule(Loan $newLoan, array $data, int $userId): Loan
    {
        if ($newLoan->rescheduled_from_loan_row_id === null) {
            throw new RuntimeException('Pinjaman ini bukan hasil reschedule.');
        }
        if (! in_array($newLoan->status, ['active', 'disbursed'], true)) {
            throw new RuntimeException('Cancel reschedule hanya untuk pinjaman aktif.');
        }

        return DB::connection('tenant')->transaction(function () use ($newLoan, $data, $userId): Loan {
            $newLoan->loadMissing(['installments', 'payments']);
            $oldLoan = Loan::query()->where('row_id', $newLoan->rescheduled_from_loan_row_id)->firstOrFail();

            // 1) Precondition: no payments on new loan.
            $principalPaid = (float) $newLoan->installments->sum('principal_paid');
            if ($principalPaid > 0.0) {
                throw new RuntimeException('Tidak dapat membatalkan reschedule: sudah ada angsuran dibayar.');
            }

            // 2) Find original status of old loan (from history).
            $historyEntry = $oldLoan->statusHistories()
                ->where('to_status', 'rescheduled')
                ->orderByDesc('changed_at')
                ->first();
            if ($historyEntry === null) {
                throw new RuntimeException('Histori reschedule loan asal tidak ditemukan.');
            }
            $restoreTo = (string) $historyEntry->from_status;
            if (! in_array($restoreTo, ['active', 'disbursed'], true)) {
                throw new RuntimeException("Status asal loan tidak valid: {$restoreTo}");
            }

            // 3) Hard-delete the 2 offsetting journal entries.
            // Posted jurnal normally immutable (JournalEntry booted hooks), but cancel
            // reschedule is a legitimate reverse — bypass hooks via raw query.
            $closeEntry = JournalEntry::query()
                ->where('source_type', 'loan_reschedule_close')
                ->where('source_row_id', $oldLoan->row_id)
                ->first();
            $openEntry = JournalEntry::query()
                ->where('source_type', 'loan_reschedule_open')
                ->where('source_row_id', $newLoan->row_id)
                ->first();

            if ($closeEntry === null || $openEntry === null) {
                throw new RuntimeException('Jurnal reschedule tidak ditemukan. Cancel gagal.');
            }
            DB::connection('tenant')->table('journal_entries')->where('row_id', $closeEntry->row_id)->delete();
            DB::connection('tenant')->table('journal_entries')->where('row_id', $openEntry->row_id)->delete();

            // 4) Hard-delete new loan (cascade beneficiaries/installments/committees/borrower).
            // Note: loan_payments restrictOnDelete, but precondition guarantees none exist.
            $newLoanNumber = $newLoan->loan_number ?? (string) $newLoan->row_id;
            $newLoan->delete();

            // 5) Restore old loan.
            $oldLoan->update([
                'status' => $restoreTo,
                'completed_at' => null,
            ]);
            $reason = trim((string) ($data['reason'] ?? ''));
            $oldLoan->statusHistories()->create([
                'from_status' => 'rescheduled',
                'to_status' => $restoreTo,
                'principal_amount' => $oldLoan->principal_amount,
                'product_row_id' => $oldLoan->loan_product_row_id,
                'term_months' => (int) $oldLoan->term_months,
                'notes' => sprintf('Cancel reschedule ke pinjaman #%s.%s', $newLoanNumber, $reason !== '' ? ' Alasan: '.$reason : ''),
                'changed_by_user_id' => $userId,
                'changed_at' => now(),
            ]);

            return $oldLoan->fresh(['product', 'borrower.group', 'committee', 'beneficiaries', 'installments']);
        });
    }

    private function principalRemaining(Loan $loan): float
    {
        $remaining = 0.0;
        foreach ($loan->installments as $installment) {
            $remaining += (float) $installment->principal_due - (float) $installment->principal_paid;
        }

        return round(max(0, $remaining), 2);
    }

    private function interestRemaining(Loan $loan): float
    {
        $remaining = 0.0;
        foreach ($loan->installments as $installment) {
            $remaining += (float) $installment->interest_due - (float) $installment->interest_paid;
        }

        return round(max(0, $remaining), 2);
    }

    private function resolveAllowanceAccount(string $productCode): Account
    {
        return $this->resolveAccountByKey(
            productCode: $productCode,
            settingKey: 'account.cadangan_kerugian_',
            defaultCodes: self::DEFAULT_ALLOWANCE_CODES,
            label: 'allowance',
        );
    }

    public static function intervalMonths(string $frequency): int
    {
        return match ($frequency) {
            'bimonthly' => 2,
            'quarterly' => 3,
            'every_4_months' => 4,
            'every_5_months' => 5,
            'every_6_months' => 6,
            'every_7_months' => 7,
            'every_8_months' => 8,
            'every_9_months' => 9,
            'every_10_months' => 10,
            'every_11_months' => 11,
            'every_12_months' => 12,
            'every_24_months' => 24,
            'every_36_months' => 36,
            'at_maturity' => 0,
            default => 1,
        };
    }

    private function periods(string $frequency, int $term, int $graceMonths = 0): int
    {
        if ($frequency === 'at_maturity') {
            return 1;
        }

        $interval = self::intervalMonths($frequency);
        $firstPeriod = $graceMonths + $interval;

        return max(1, (int) floor(($term - $firstPeriod) / $interval) + 1);
    }

    public function resolveRoundingStep(Loan $loan): int
    {
        if ($loan->rounding_step !== null) {
            return (int) $loan->rounding_step;
        }

        $loan->loadMissing('product');
        $productRounding = (string) ($loan->product?->rounding_method ?? '0');
        if (is_numeric($productRounding)) {
            return (int) $productRounding;
        }

        return match ($productRounding) {
            'ceil_100', 'floor_100' => 100,
            'rupiah_bersih' => 1,
            default => 0,
        };
    }

    public function applyRounding(float $amount, int $step): float
    {
        if ($step <= 0) {
            return round($amount, 2);
        }

        return (float) (round($amount / $step) * $step);
    }

    private function generatePrincipalSchedule(Loan $loan, float $principal, int $periods, float $ratePerPeriod, string $frequency, string $startDate, int $graceMonths = 0): void
    {
        $start = CarbonImmutable::parse($startDate);
        $roundingStep = $this->resolveRoundingStep($loan);
        $rawPerPeriod = $principal / max(1, $periods);
        $roundedPerPeriod = $this->applyRounding($rawPerPeriod, $roundingStep);
        $totalScheduled = 0.0;

        for ($i = 1; $i <= $periods; $i++) {
            if ($i === $periods) {
                $amount = round($principal - $totalScheduled, 2);
            } else {
                $amount = $roundedPerPeriod;
                $totalScheduled = round($totalScheduled + $amount, 2);
            }

            $due = $frequency === 'at_maturity'
                ? $start->addMonths((int) $loan->term_months)
                : $this->advance($start, $frequency, $i + $graceMonths);

            LoanInstallment::query()->create([
                'loan_row_id' => $loan->row_id,
                'component' => 'principal',
                'installment_number' => $i,
                'due_date' => $due->toDateString(),
                'principal_due' => $amount,
                'interest_due' => 0,
                'status' => 'pending',
            ]);
        }
    }

    private function generateInterestSchedule(Loan $loan, float $principal, int $periods, float $ratePerPeriod, string $method, string $frequency, string $startDate, int $graceMonths = 0): void
    {
        $start = CarbonImmutable::parse($startDate);
        $roundingStep = $this->resolveRoundingStep($loan);

        if ($method === 'flat') {
            $rawPerPeriod = $principal * ($ratePerPeriod / 100);
            $perPeriod = $this->applyRounding($rawPerPeriod, $roundingStep);

            for ($i = 1; $i <= $periods; $i++) {
                LoanInstallment::query()->create([
                    'loan_row_id' => $loan->row_id,
                    'component' => 'interest',
                    'installment_number' => $i,
                    'due_date' => $this->advance($start, $frequency, $i + $graceMonths)->toDateString(),
                    'principal_due' => 0,
                    'interest_due' => $perPeriod,
                    'status' => 'pending',
                ]);
            }
        } elseif ($method === 'annuity') {
            $r = $ratePerPeriod / 100;
            $rawInstallment = $r > 0
                ? $principal * ($r * (1 + $r) ** $periods) / ((1 + $r) ** $periods - 1)
                : $principal / $periods;
            $installment = $this->applyRounding($rawInstallment, $roundingStep);
            $balance = $principal;

            for ($i = 1; $i <= $periods; $i++) {
                $rawInterestPart = $balance * $r;
                $interestPart = $this->applyRounding($rawInterestPart, $roundingStep);
                $principalPart = round($installment - $interestPart, 2);

                if ($i === $periods) {
                    $principalPart = round($balance, 2);
                    $installment = round($principalPart + $interestPart, 2);
                }

                LoanInstallment::query()->create([
                    'loan_row_id' => $loan->row_id,
                    'component' => 'interest',
                    'installment_number' => $i,
                    'due_date' => $this->advance($start, $frequency, $i + $graceMonths)->toDateString(),
                    'principal_due' => 0,
                    'interest_due' => $interestPart,
                    'status' => 'pending',
                ]);
                $balance -= $principalPart;
            }
        } else {
            $r = $ratePerPeriod / 100;
            $balance = $principal;
            $rawPerPeriod = $principal / max(1, $periods);
            $perPeriod = $this->applyRounding($rawPerPeriod, $roundingStep);

            for ($i = 1; $i <= $periods; $i++) {
                $rawInterestPart = $balance * $r;
                $interestPart = $this->applyRounding($rawInterestPart, $roundingStep);

                if ($i === $periods) {
                    $perPeriod = round($balance, 2);
                }

                LoanInstallment::query()->create([
                    'loan_row_id' => $loan->row_id,
                    'component' => 'interest',
                    'installment_number' => $i,
                    'due_date' => $this->advance($start, $frequency, $i + $graceMonths)->toDateString(),
                    'principal_due' => 0,
                    'interest_due' => $interestPart,
                    'status' => 'pending',
                ]);
                $balance -= $perPeriod;
            }
        }
    }

    private function advance(CarbonImmutable $start, string $frequency, int $multiplier): CarbonImmutable
    {
        $step = self::FREQUENCY_STEP[$frequency];
        $date = $start;
        foreach ($step as $unit => $value) {
            $date = $date->add($unit, $value * $multiplier);
        }

        return $date;
    }

    public function complete(Loan $loan, array $data, int $userId): Loan
    {
        return DB::connection('tenant')->transaction(function () use ($loan, $data, $userId): Loan {
            if (! in_array($loan->status, ['active', 'disbursed', 'completed'], true)) {
                throw new DomainException('Hanya pinjaman aktif/cair yang dapat divalidasi lunas.');
            }

            // Mirror SIUPK original: hanya boleh lunas bila pokok sudah 0 (kecuali
            // flag `force` di-request untuk pelunasan administratif).
            $force = (bool) ($data['force'] ?? false);
            $loan->loadMissing('installments');
            $principalRemaining = $this->principalRemaining($loan);
            if (! $force && $principalRemaining > 0.005) {
                throw new DomainException(sprintf(
                    'Tidak dapat melunasi: sisa pokok masih %s. Lakukan angsuran pelunasan terlebih dahulu atau gunakan flag force=true untuk pelunasan administratif.',
                    number_format($principalRemaining, 0, ',', '.'),
                ));
            }

            $fromStatus = $loan->status;
            $completedAt = $data['completed_at'] ?? now()->toDateString();
            $notes = ! empty($data['notes']) ? $data['notes'] : 'Validasi pelunasan pinjaman.';

            $loan->update([
                'status' => 'completed',
                'completed_at' => $completedAt,
            ]);

            $loan->statusHistories()->create([
                'from_status' => $fromStatus,
                'to_status' => 'completed',
                'principal_amount' => (float) $loan->principal_amount,
                'product_row_id' => $loan->loan_product_row_id,
                'term_months' => (int) $loan->term_months,
                'notes' => $notes,
                'changed_by_user_id' => $userId,
                'changed_at' => now(),
            ]);

            return $loan->fresh();
        });
    }

    private function regenerateInstallmentSchedule(Loan $loan, float $principal, ?CarbonImmutable $scheduleDate = null): void
    {
        $principalFreq = (string) ($loan->principal_frequency ?: 'monthly');
        $interestFreq = (string) ($loan->interest_frequency ?: $principalFreq);
        $term = (int) $loan->term_months;
        $serviceRateTotal = (float) ($loan->service_rate_total ?? $loan->interest_rate ?? 0);

        $principalGraceMonths = (int) ($loan->principal_grace_months ?? 0);
        $interestGraceMonths = (int) ($loan->interest_grace_months ?? 0);

        $startDate = $scheduleDate ?? CarbonImmutable::parse(
            (string) ($loan->approved_at?->toDateString()
                ?? $loan->verified_at?->toDateString()
                ?? $loan->proposed_at?->toDateString()
                ?? now()->toDateString())
        );

        $loan->installments()->delete();
        $loan->refresh();

        if ($principal <= 0) {
            return;
        }

        // Rumus kelompok legacy identik dengan individu (PinjamanKelompokController::generate).
        // Simpan sebagai dua baris komponen per angsuran agar konsisten dengan
        // hasil migrasi rencana_angsuran dan seluruh laporan/dokumen.
        //
        // Catatan: kombinasi frekuensi non-bulanan + grace tidak ada di pacuan
        // (kode `sa_*` legacy hanya mengenal grace untuk bulanan). Untuk kombinasi
        // itu kita pertahankan perilaku Next sebelumnya agar fitur tidak hilang.
        $legacyCompatible = ($principalFreq === 'monthly' || $principalGraceMonths === 0)
            && ($interestFreq === 'monthly' || $interestGraceMonths === 0);

        if ($legacyCompatible) {
            app(MemberLoanScheduleCalculator::class)->recalculate(
                loan: $loan,
                term: $term,
                principal: $principal,
                principalSystem: $this->mapFrequencyToSystemId($principalFreq, $principalGraceMonths),
                interestSystem: $this->mapFrequencyToSystemId($interestFreq, $interestGraceMonths),
                serviceRateTotal: $serviceRateTotal,
                interestMethod: (string) ($loan->installment_method ?: 'flat'),
                disbursementDate: $startDate,
                principalGraceMonths: $principalGraceMonths,
                interestGraceMonths: $interestGraceMonths,
                splitComponents: true,
                includeHeaderRow: false,
            );

            return;
        }

        $method = (string) ($loan->installment_method ?: 'flat');
        $principalPeriods = $this->periods($principalFreq, $term, $principalGraceMonths);
        $interestPeriods = $this->periods($interestFreq, $term, $interestGraceMonths);
        $principalRatePerPeriod = $principalPeriods > 0 ? round($serviceRateTotal / $principalPeriods, 4) : 0.0;
        $interestRatePerPeriod = $interestPeriods > 0 ? round($serviceRateTotal / $interestPeriods, 4) : 0.0;

        $this->generatePrincipalSchedule($loan, $principal, $principalPeriods, $principalRatePerPeriod, $principalFreq, $startDate->toDateString(), $principalGraceMonths);
        $this->generateInterestSchedule($loan, $principal, $interestPeriods, $interestRatePerPeriod, $method, $interestFreq, $startDate->toDateString(), $interestGraceMonths);
    }

    /**
     * Generate schedule pinjaman individu via MemberLoanScheduleCalculator (copy rumus pacuan).
     */
    private function regenerateIndividualSchedule(
        Loan $loan,
        float $principal,
        int $termMonths,
        float $serviceRateTotal,
        string $principalFrequency,
        string $interestFrequency,
        int $principalGraceMonths,
        int $interestGraceMonths,
        CarbonImmutable $disbursementDate,
    ): void {
        $calc = app(MemberLoanScheduleCalculator::class);
        $calc->recalculate(
            loan: $loan,
            term: $termMonths,
            principal: $principal,
            principalSystem: $principalFrequency,
            interestSystem: $interestFrequency,
            serviceRateTotal: $serviceRateTotal,
            interestMethod: (string) ($loan->installment_method ?: 'flat'),
            disbursementDate: $disbursementDate,
            principalGraceMonths: $principalGraceMonths,
            interestGraceMonths: $interestGraceMonths,
        );
    }

    /**
     * Tolak pinjaman individu (Tidak Layak) — pacuan: status='T' / 'rejected'.
     * Hanya untuk legacy_source='member_loan'.
     */
    public function rejectMemberLoan(Loan $loan, int $userId, ?string $notes = null): Loan
    {
        if ((string) $loan->legacy_source !== 'member_loan') {
            throw new DomainException('Reject hanya untuk pinjaman individu.');
        }

        return $this->rejectLoan($loan, $userId, $notes ?? 'Pinjaman individu ditolak (Tidak Layak).');
    }

    /**
     * Tolak pinjaman KELOMPOK (Tidak Layak) — pacuan: status='T' / 'rejected'.
     * Hanya untuk legacy_source != 'member_loan'.
     */
    public function rejectGroupLoan(Loan $loan, int $userId, string $notes): Loan
    {
        if ((string) $loan->legacy_source === 'member_loan') {
            throw new DomainException('Reject kelompok tidak untuk pinjaman individu.');
        }

        return $this->rejectLoan($loan, $userId, $notes);
    }

    /**
     * Tolak pinjaman (Tidak Layak) — generic implementation.
     * Hanya untuk status draft/verified.
     */
    private function rejectLoan(Loan $loan, int $userId, string $notes): Loan
    {
        if (! in_array($loan->status, ['draft', 'verified'], true)) {
            throw new DomainException('Hanya pinjaman dengan status draft atau verified yang dapat ditolak.');
        }

        return DB::connection('tenant')->transaction(function () use ($loan, $userId, $notes): Loan {
            $fromStatus = $loan->status;

            $loan->update([
                'status' => 'rejected',
            ]);

            $loan->statusHistories()->create([
                'from_status' => $fromStatus,
                'to_status' => 'rejected',
                'principal_amount' => (float) $loan->principal_amount,
                'product_row_id' => $loan->loan_product_row_id,
                'term_months' => (int) $loan->term_months,
                'service_rate_total' => (float) $loan->service_rate_total,
                'principal_frequency' => $loan->principal_frequency,
                'interest_frequency' => $loan->interest_frequency,
                'principal_grace_months' => (int) $loan->principal_grace_months,
                'interest_grace_months' => (int) $loan->interest_grace_months,
                'notes' => $notes,
                'changed_by_user_id' => $userId,
                'changed_at' => now(),
            ]);

            return $loan->fresh();
        });
    }

    /**
     * Sync rounding from product defaults to all draft/verified loans and regenerate their schedules.
     *
     * @return int Number of loans updated.
     */
    public function syncRoundingFromProducts(): int
    {
        return DB::connection('tenant')->transaction(function (): int {
            $loans = Loan::query()
                ->with('product')
                ->whereIn('status', ['draft', 'verified'])
                ->get();

            $count = 0;

            foreach ($loans as $loan) {
                $productRounding = (string) ($loan->product?->rounding_method ?? '0');
                $step = is_numeric($productRounding) ? (int) $productRounding : match ($productRounding) {
                    'ceil_100', 'floor_100' => 100,
                    'rupiah_bersih' => 1,
                    default => 0,
                };

                $loan->update(['rounding_step' => $step > 0 ? $step : null]);
                $this->regenerateInstallmentSchedule($loan, (float) $loan->principal_amount);
                $count++;
            }

            return $count;
        });
    }

    /**
     * Sinkronisasi ulang jadwal angsuran (installments) dari parameter loan
     * terkini. Hanya untuk status draft/verified (sebelum pencairan).
     *
     * Mirror SIUPK original `sinkronisasiKelompok`/`sinkronisasiIndividu`.
     *
     * @return int Jumlah angsuran yang dihasilkan
     */
    public function syncSchedule(Loan $loan, int $userId): Loan
    {
        if (! in_array($loan->status, ['draft', 'verified'], true)) {
            throw new DomainException(
                'Sinkronisasi jadwal hanya untuk pinjaman dengan status draft atau verified.'
            );
        }

        return DB::connection('tenant')->transaction(function () use ($loan, $userId): Loan {
            $isMemberLoan = (string) $loan->legacy_source === 'member_loan';

            if ($isMemberLoan) {
                $this->regenerateIndividualSchedule(
                    loan: $loan,
                    principal: (float) $loan->principal_amount,
                    termMonths: (int) $loan->term_months,
                    serviceRateTotal: (float) ($loan->service_rate_total ?? 0),
                    principalFrequency: (string) ($loan->principal_frequency ?: 'monthly'),
                    interestFrequency: (string) ($loan->interest_frequency ?: $loan->principal_frequency ?: 'monthly'),
                    principalGraceMonths: (int) ($loan->principal_grace_months ?? 0),
                    interestGraceMonths: (int) ($loan->interest_grace_months ?? 0),
                    disbursementDate: CarbonImmutable::parse(
                        (string) ($loan->funded_at ?? $loan->approved_at ?? now()->toDateString())
                    ),
                );
            } else {
                $totalAllocated = (float) $loan->beneficiaries()->sum('allocated_amount');
                $principal = $totalAllocated > 0 ? $totalAllocated : (float) $loan->principal_amount;
                $this->regenerateInstallmentSchedule($loan, $principal);
            }

            $loan->statusHistories()->create([
                'from_status' => $loan->status,
                'to_status' => $loan->status,
                'principal_amount' => (float) $loan->principal_amount,
                'product_row_id' => $loan->loan_product_row_id,
                'term_months' => (int) $loan->term_months,
                'notes' => 'Sinkronisasi ulang jadwal angsuran.',
                'changed_by_user_id' => $userId,
                'changed_at' => now(),
            ]);

            return $loan->fresh();
        });
    }
}
