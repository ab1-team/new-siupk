<?php

declare(strict_types=1);

namespace App\Domain\Migration\Audit;

use App\Domain\Savings\SavingsModule;
use App\Tenancy\Services\TenantSequenceService;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Audit & repair deterministik untuk anomali data hasil migrasi legacy.
 *
 * Yang diperbaiki otomatis hanya relasi yang bisa dibuktikan dari data sumber
 * (beneficiary grup dan riwayat status). Anomali finansial seperti saldo
 * simpanan negatif atau angsuran jatuh tempo tetap dilaporkan, bukan diubah
 * diam-diam, karena membutuhkan keputusan bisnis/audit.
 */
final class LegacyMigrationAnomalyRepairer
{
    public function __construct(
        private TenantSequenceService $sequences,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function audit(int $tenantId): array
    {
        $db = $this->connection();

        return [
            'negative_savings' => $this->negativeSavings($db, $tenantId),
            'groups_without_active_members' => $this->groupsWithoutActiveMembers($db, $tenantId),
            'loan_status_mismatches' => $this->loanStatusMismatches($db, $tenantId),
            'overdue_installments' => $this->overdueInstallments($db, $tenantId),
        ];
    }

    /**
     * @return array{group_members_inserted: int, loan_statuses_updated: int, status_histories_inserted: int}
     */
    public function repair(int $tenantId, bool $dryRun = false): array
    {
        $db = $this->connection();

        $groupMembers = $this->groupMembershipCandidates($db, $tenantId);
        $loanStatuses = $this->loanStatusCandidates($db, $tenantId);
        $statusHistories = $this->statusHistoryCandidates($db, $tenantId);

        $result = [
            'group_members_inserted' => $groupMembers->count(),
            'loan_statuses_updated' => $loanStatuses->count(),
            'status_histories_inserted' => $statusHistories->count(),
        ];

        if ($dryRun) {
            return $result;
        }

        $this->ensureSequenceAtLeast($db, $tenantId, 'group_members');
        $this->ensureSequenceAtLeast($db, $tenantId, 'loan_status_histories');

        $db->transaction(function () use ($db, $tenantId, $groupMembers, $loanStatuses, $statusHistories, &$result): void {
            $result = [
                'group_members_inserted' => 0,
                'loan_statuses_updated' => 0,
                'status_histories_inserted' => 0,
            ];

            foreach ($groupMembers as $candidate) {
                $exists = $db->table('group_members')
                    ->where('tenant_id', $tenantId)
                    ->where('group_row_id', (int) $candidate->group_row_id)
                    ->where('member_row_id', (int) $candidate->member_row_id)
                    ->where('status', 'active')
                    ->exists();

                if ($exists) {
                    continue;
                }

                $joinedAt = $candidate->disbursed_at !== null
                    ? substr((string) $candidate->disbursed_at, 0, 10)
                    : ($candidate->created_at !== null
                        ? substr((string) $candidate->created_at, 0, 10)
                        : now()->toDateString());

                $db->table('group_members')->insert([
                    'tenant_id' => $tenantId,
                    'id' => $this->sequences->next('group_members'),
                    'group_row_id' => (int) $candidate->group_row_id,
                    'member_row_id' => (int) $candidate->member_row_id,
                    'joined_at' => $joinedAt,
                    'left_at' => null,
                    'status' => 'active',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                $result['group_members_inserted']++;
            }

            foreach ($loanStatuses as $candidate) {
                $db->table('loans')
                    ->where('tenant_id', $tenantId)
                    ->where('row_id', (int) $candidate->row_id)
                    ->update([
                        'status' => 'active',
                        'updated_at' => now(),
                    ]);

                $result['loan_statuses_updated']++;
            }

            foreach ($statusHistories as $candidate) {
                $changedAt = $candidate->completed_at ?? $candidate->disbursed_at ?? now()->toDateString();

                $db->table('loan_status_histories')->insert([
                    'tenant_id' => $tenantId,
                    'id' => $this->sequences->next('loan_status_histories'),
                    'loan_row_id' => (int) $candidate->row_id,
                    'from_status' => (string) $candidate->last_history_status,
                    'to_status' => (string) $candidate->status,
                    'principal_amount' => $candidate->principal_amount,
                    'product_row_id' => $candidate->loan_product_row_id,
                    'term_months' => $candidate->term_months,
                    'service_rate_total' => $candidate->interest_rate,
                    'principal_frequency' => $candidate->principal_frequency,
                    'interest_frequency' => $candidate->interest_frequency,
                    'principal_grace_months' => $candidate->principal_grace_months,
                    'interest_grace_months' => $candidate->interest_grace_months,
                    'notes' => 'Sinkronisasi status legacy.',
                    'changed_by_user_id' => null,
                    'changed_at' => substr((string) $changedAt, 0, 10).' 00:00:00',
                    'created_at' => now(),
                ]);

                $result['status_histories_inserted']++;
            }
        });

        return $result;
    }

    private function connection(): ConnectionInterface
    {
        return DB::connection($this->connectionName());
    }

    private function connectionName(): string
    {
        return (string) config('tenancy.tenant_connection', 'tenant');
    }

    private function ensureSequenceAtLeast(ConnectionInterface $db, int $tenantId, string $sequence): void
    {
        $max = (int) ($db->table($sequence)->where('tenant_id', $tenantId)->max('id') ?? 0);
        $this->sequences->initializeAtLeast($sequence, $max + 1);
    }

    /**
     * @return array{count: int, total: float, accounts: list<array<string, mixed>>}
     */
    private function negativeSavings(ConnectionInterface $db, int $tenantId): array
    {
        $table = SavingsModule::table('accounts', $tenantId);

        if (! Schema::connection($this->connectionName())->hasTable($table)) {
            return ['count' => 0, 'total' => 0.0, 'accounts' => []];
        }

        $rows = $db->table($table)
            ->where('tenant_id', $tenantId)
            ->where('balance', '<', 0)
            ->orderBy('row_id')
            ->get(['row_id', 'account_number', 'member_row_id', 'balance', 'status']);

        return [
            'count' => $rows->count(),
            'total' => (float) $rows->sum('balance'),
            'accounts' => $rows->map(static fn (object $row): array => [
                'row_id' => (int) $row->row_id,
                'account_number' => (string) $row->account_number,
                'member_row_id' => (int) $row->member_row_id,
                'balance' => (float) $row->balance,
                'status' => (string) $row->status,
            ])->all(),
        ];
    }

    /**
     * @return array{count: int, groups: list<array<string, mixed>>}
     */
    private function groupsWithoutActiveMembers(ConnectionInterface $db, int $tenantId): array
    {
        $rows = $db->table('groups as g')
            ->where('g.tenant_id', $tenantId)
            ->whereExists(function ($query) use ($tenantId): void {
                $query->selectRaw('1')
                    ->from('loan_borrowers as b')
                    ->whereColumn('b.group_row_id', 'g.row_id')
                    ->where('b.tenant_id', $tenantId);
            })
            ->whereNotExists(function ($query) use ($tenantId): void {
                $query->selectRaw('1')
                    ->from('group_members as gm')
                    ->whereColumn('gm.group_row_id', 'g.row_id')
                    ->where('gm.tenant_id', $tenantId)
                    ->where('gm.status', 'active');
            })
            ->select(['g.row_id', 'g.id', 'g.code', 'g.name', 'g.status'])
            ->selectSub(function ($query) use ($tenantId): void {
                $query->selectRaw('COUNT(*)')
                    ->from('loan_borrowers as b')
                    ->whereColumn('b.group_row_id', 'g.row_id')
                    ->where('b.tenant_id', $tenantId);
            }, 'loan_count')
            ->orderBy('g.row_id')
            ->get();

        return [
            'count' => $rows->count(),
            'groups' => $rows->map(static fn (object $row): array => [
                'row_id' => (int) $row->row_id,
                'id' => (int) $row->id,
                'code' => (string) $row->code,
                'name' => (string) $row->name,
                'status' => (string) $row->status,
                'loan_count' => (int) $row->loan_count,
            ])->all(),
        ];
    }

    /**
     * @return array{count: int, loans: list<array<string, mixed>>}
     */
    private function loanStatusMismatches(ConnectionInterface $db, int $tenantId): array
    {
        $lastHistory = $this->lastHistorySubquery($db, $tenantId);

        $rows = $db->table('loans as l')
            ->joinSub($lastHistory, 'last', static function ($join): void {
                $join->on('last.loan_row_id', '=', 'l.row_id');
            })
            ->join('loan_status_histories as h', 'h.row_id', '=', 'last.last_row_id')
            ->where('l.tenant_id', $tenantId)
            ->whereColumn('l.status', '!=', 'h.to_status')
            ->orderBy('l.row_id')
            ->get([
                'l.row_id',
                'l.id',
                'l.loan_number',
                'l.status',
                'h.to_status as last_history_status',
                'l.disbursed_at',
                'l.completed_at',
            ]);

        return [
            'count' => $rows->count(),
            'loans' => $rows->map(static fn (object $row): array => [
                'row_id' => (int) $row->row_id,
                'id' => (int) $row->id,
                'loan_number' => $row->loan_number !== null ? (string) $row->loan_number : null,
                'status' => (string) $row->status,
                'last_history_status' => (string) $row->last_history_status,
                'disbursed_at' => $row->disbursed_at !== null ? (string) $row->disbursed_at : null,
                'completed_at' => $row->completed_at !== null ? (string) $row->completed_at : null,
            ])->all(),
        ];
    }

    /**
     * @return array{count: int, loans: int, outstanding: float}
     */
    private function overdueInstallments(ConnectionInterface $db, int $tenantId): array
    {
        $row = $db->table('loan_installments as i')
            ->join('loans as l', static function ($join): void {
                $join->on('l.row_id', '=', 'i.loan_row_id')
                    ->on('l.tenant_id', '=', 'i.tenant_id');
            })
            ->where('i.tenant_id', $tenantId)
            ->where('i.due_date', '<', now()->toDateString())
            ->whereIn('i.status', ['pending', 'unpaid', 'partial'])
            ->selectRaw(
                'COUNT(*) as installments,
                 COUNT(DISTINCT i.loan_row_id) as loans,
                 COALESCE(SUM(i.principal_due + i.interest_due - i.principal_paid - i.interest_paid), 0) as outstanding'
            )
            ->first();

        return [
            'count' => (int) ($row->installments ?? 0),
            'loans' => (int) ($row->loans ?? 0),
            'outstanding' => (float) ($row->outstanding ?? 0),
        ];
    }

    private function lastHistorySubquery(ConnectionInterface $db, int $tenantId): Builder
    {
        return $db->table('loan_status_histories')
            ->select('loan_row_id')
            ->selectRaw('MAX(row_id) as last_row_id')
            ->where('tenant_id', $tenantId)
            ->groupBy('loan_row_id');
    }

    private function groupMembershipCandidates(ConnectionInterface $db, int $tenantId): Collection
    {
        return $db->table('loan_borrowers as b')
            ->join('loan_beneficiaries as lb', static function ($join): void {
                $join->on('lb.loan_row_id', '=', 'b.loan_row_id')
                    ->on('lb.tenant_id', '=', 'b.tenant_id');
            })
            ->join('loans as l', static function ($join): void {
                $join->on('l.row_id', '=', 'b.loan_row_id')
                    ->on('l.tenant_id', '=', 'b.tenant_id');
            })
            ->leftJoin('group_members as gm', static function ($join): void {
                $join->on('gm.group_row_id', '=', 'b.group_row_id')
                    ->on('gm.member_row_id', '=', 'lb.member_row_id')
                    ->on('gm.tenant_id', '=', 'b.tenant_id');
            })
            ->where('b.tenant_id', $tenantId)
            ->whereNotNull('b.group_row_id')
            ->whereNotNull('lb.member_row_id')
            ->whereNull('gm.row_id')
            ->select(['b.group_row_id', 'lb.member_row_id'])
            ->selectRaw('MIN(l.disbursed_at) as disbursed_at, MIN(b.created_at) as created_at')
            ->groupBy('b.group_row_id', 'lb.member_row_id')
            ->orderBy('b.group_row_id')
            ->get();
    }

    private function loanStatusCandidates(ConnectionInterface $db, int $tenantId): Collection
    {
        $lastHistory = $this->lastHistorySubquery($db, $tenantId);

        return $db->table('loans as l')
            ->joinSub($lastHistory, 'last', static function ($join): void {
                $join->on('last.loan_row_id', '=', 'l.row_id');
            })
            ->join('loan_status_histories as h', 'h.row_id', '=', 'last.last_row_id')
            ->where('l.tenant_id', $tenantId)
            ->whereIn('l.status', ['draft', 'proposed', 'verified', 'waiting'])
            ->whereNotNull('l.disbursed_at')
            ->where('h.to_status', 'active')
            ->select(['l.row_id', 'l.status'])
            ->orderBy('l.row_id')
            ->get();
    }

    private function statusHistoryCandidates(ConnectionInterface $db, int $tenantId): Collection
    {
        $lastHistory = $this->lastHistorySubquery($db, $tenantId);

        return $db->table('loans as l')
            ->joinSub($lastHistory, 'last', static function ($join): void {
                $join->on('last.loan_row_id', '=', 'l.row_id');
            })
            ->join('loan_status_histories as h', 'h.row_id', '=', 'last.last_row_id')
            ->where('l.tenant_id', $tenantId)
            ->whereColumn('l.status', '!=', 'h.to_status')
            ->whereIn('l.status', ['active', 'completed', 'written_off', 'rescheduled'])
            ->select([
                'l.row_id',
                'l.status',
                'l.principal_amount',
                'l.loan_product_row_id',
                'l.term_months',
                'l.interest_rate',
                'l.principal_frequency',
                'l.interest_frequency',
                'l.principal_grace_months',
                'l.interest_grace_months',
                'l.disbursed_at',
                'l.completed_at',
                'h.to_status as last_history_status',
            ])
            ->orderBy('l.row_id')
            ->get()
            ->filter(static function (object $row): bool {
                if ($row->status === 'active') {
                    return $row->disbursed_at !== null;
                }

                return true;
            })
            ->values();
    }
}
