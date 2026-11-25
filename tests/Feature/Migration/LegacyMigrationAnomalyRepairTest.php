<?php

declare(strict_types=1);

namespace Tests\Feature\Migration;

use App\Domain\Migration\Audit\LegacyMigrationAnomalyRepairer;
use App\Domain\Savings\SavingsModule;
use App\Domain\Savings\Services\SavingsModuleManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsTenantTestDatabase;
use Tests\TestCase;

final class LegacyMigrationAnomalyRepairTest extends TestCase
{
    use BuildsTenantTestDatabase;

    private LegacyMigrationAnomalyRepairer $repairer;

    private int $tenantId;

    private int $nextId = 1;

    protected function setUp(): void
    {
        parent::setUp();

        $this->rebuildTenantTestDatabases();
        $this->tenantId = $this->testTenant->row_id;

        app(SavingsModuleManager::class)->enable($this->tenantId);
        $this->repairer = app(LegacyMigrationAnomalyRepairer::class);
    }

    protected function tearDown(): void
    {
        $this->clearTenantTestContext();

        parent::tearDown();
    }

    public function test_audit_detects_negative_savings_orphan_groups_and_status_mismatch(): void
    {
        [$loanRowId, $groupRowId, $memberRowId] = $this->createGroupLoanWithBeneficiary();
        $this->createHistory($loanRowId, [
            [null, 'draft'],
            ['draft', 'verified'],
            ['verified', 'waiting'],
            ['waiting', 'active'],
        ]);
        $this->createInstallment($loanRowId, 1, '2025-01-01');
        $this->createNegativeSavingsAccount($memberRowId);

        $audit = $this->repairer->audit($this->tenantId);

        self::assertSame(1, $audit['negative_savings']['count']);
        self::assertSame(-300000.0, $audit['negative_savings']['total']);
        self::assertSame(1, $audit['groups_without_active_members']['count']);
        self::assertSame($groupRowId, $audit['groups_without_active_members']['groups'][0]['row_id']);
        self::assertSame(1, $audit['loan_status_mismatches']['count']);
        self::assertSame('waiting', $audit['loan_status_mismatches']['loans'][0]['status']);
        self::assertSame('active', $audit['loan_status_mismatches']['loans'][0]['last_history_status']);
        self::assertSame(1, $audit['overdue_installments']['count']);
    }

    public function test_repair_links_group_members_and_promotes_disbursed_loan_status(): void
    {
        [$loanRowId, $groupRowId, $memberRowId] = $this->createGroupLoanWithBeneficiary();
        $this->createHistory($loanRowId, [
            [null, 'draft'],
            ['draft', 'verified'],
            ['verified', 'waiting'],
            ['waiting', 'active'],
        ]);

        $result = $this->repairer->repair($this->tenantId);

        self::assertSame(1, $result['group_members_inserted']);
        self::assertSame(1, $result['loan_statuses_updated']);
        self::assertSame(0, $result['status_histories_inserted']);

        self::assertSame(1, DB::connection('tenant')->table('group_members')
            ->where('tenant_id', $this->tenantId)
            ->where('group_row_id', $groupRowId)
            ->where('member_row_id', $memberRowId)
            ->where('status', 'active')
            ->count());

        self::assertSame('active', DB::connection('tenant')->table('loans')
            ->where('tenant_id', $this->tenantId)
            ->where('row_id', $loanRowId)
            ->value('status'));

        $audit = $this->repairer->audit($this->tenantId);
        self::assertSame(0, $audit['groups_without_active_members']['count']);
        self::assertSame(0, $audit['loan_status_mismatches']['count']);

        $second = $this->repairer->repair($this->tenantId);
        self::assertSame(0, $second['group_members_inserted']);
        self::assertSame(0, $second['loan_statuses_updated']);
        self::assertSame(0, $second['status_histories_inserted']);
    }

    public function test_repair_appends_terminal_status_history_for_completed_loan(): void
    {
        [$loanRowId] = $this->createGroupLoanWithBeneficiary(status: 'completed');
        $this->createHistory($loanRowId, [
            [null, 'draft'],
            ['draft', 'verified'],
            ['verified', 'waiting'],
            ['waiting', 'active'],
        ]);

        $result = $this->repairer->repair($this->tenantId);

        self::assertSame(1, $result['group_members_inserted']);
        self::assertSame(0, $result['loan_statuses_updated']);
        self::assertSame(1, $result['status_histories_inserted']);

        $last = DB::connection('tenant')->table('loan_status_histories')
            ->where('tenant_id', $this->tenantId)
            ->where('loan_row_id', $loanRowId)
            ->orderByDesc('row_id')
            ->first(['from_status', 'to_status']);

        self::assertSame('active', $last->from_status);
        self::assertSame('completed', $last->to_status);
        self::assertSame(0, $this->repairer->audit($this->tenantId)['loan_status_mismatches']['count']);
    }

    public function test_dry_run_reports_candidates_without_writing(): void
    {
        [$loanRowId, $groupRowId, $memberRowId] = $this->createGroupLoanWithBeneficiary();
        $this->createHistory($loanRowId, [
            [null, 'draft'],
            ['draft', 'verified'],
            ['verified', 'waiting'],
            ['waiting', 'active'],
        ]);

        $result = $this->repairer->repair($this->tenantId, dryRun: true);

        self::assertSame(1, $result['group_members_inserted']);
        self::assertSame(1, $result['loan_statuses_updated']);
        self::assertSame(0, DB::connection('tenant')->table('group_members')
            ->where('tenant_id', $this->tenantId)
            ->where('group_row_id', $groupRowId)
            ->where('member_row_id', $memberRowId)
            ->count());
        self::assertSame('waiting', DB::connection('tenant')->table('loans')
            ->where('tenant_id', $this->tenantId)
            ->where('row_id', $loanRowId)
            ->value('status'));
    }

    /**
     * @return array{0: int, 1: int, 2: int}
     */
    private function createGroupLoanWithBeneficiary(string $status = 'waiting'): array
    {
        $groupRowId = $this->createGroup();
        $memberRowId = $this->createMember();
        $productRowId = $this->createLoanProduct();

        $loanRowId = DB::connection('tenant')->table('loans')->insertGetId([
            'tenant_id' => $this->tenantId,
            'id' => $this->nextId++,
            'legacy_source' => 'group_loan',
            'public_id' => (string) Str::ulid(),
            'loan_number' => 'LOAN-'.$this->nextId,
            'loan_product_row_id' => $productRowId,
            'sequence_number' => 1,
            'principal_amount' => 1000000,
            'interest_rate' => 1.5,
            'term_months' => 12,
            'status' => $status,
            'disbursed_at' => '2025-02-26',
            'completed_at' => $status === 'completed' ? '2025-08-26' : null,
            'created_at' => now(),
            'updated_at' => now(),
        ], 'row_id');

        DB::connection('tenant')->table('loan_borrowers')->insert([
            'tenant_id' => $this->tenantId,
            'id' => $this->nextId++,
            'loan_row_id' => $loanRowId,
            'member_row_id' => null,
            'group_row_id' => $groupRowId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::connection('tenant')->table('loan_beneficiaries')->insert([
            'tenant_id' => $this->tenantId,
            'id' => $this->nextId++,
            'loan_row_id' => $loanRowId,
            'member_row_id' => $memberRowId,
            'allocated_amount' => 1000000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [$loanRowId, $groupRowId, $memberRowId];
    }

    private function createGroup(): int
    {
        return DB::connection('tenant')->table('groups')->insertGetId([
            'tenant_id' => $this->tenantId,
            'id' => $this->nextId++,
            'public_id' => (string) Str::ulid(),
            'code' => 'GROUP-'.$this->nextId,
            'name' => 'Kelompok Uji',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ], 'row_id');
    }

    private function createMember(): int
    {
        $personRowId = DB::connection('tenant')->table('people')->insertGetId([
            'tenant_id' => $this->tenantId,
            'id' => $this->nextId++,
            'public_id' => (string) Str::ulid(),
            'full_name' => 'Anggota Uji',
            'created_at' => now(),
            'updated_at' => now(),
        ], 'row_id');

        return DB::connection('tenant')->table('members')->insertGetId([
            'tenant_id' => $this->tenantId,
            'id' => $this->nextId++,
            'public_id' => (string) Str::ulid(),
            'person_row_id' => $personRowId,
            'member_number' => 'MEMBER-'.$this->nextId,
            'registered_at' => '2024-01-01',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ], 'row_id');
    }

    private function createLoanProduct(): int
    {
        return DB::connection('tenant')->table('loan_products')->insertGetId([
            'tenant_id' => $this->tenantId,
            'id' => $this->nextId++,
            'public_id' => (string) Str::ulid(),
            'code' => 'SPP-'.$this->nextId,
            'name' => 'SPP Uji',
            'interest_method' => 'flat',
            'default_interest_rate' => 1.5,
            'default_term_months' => 12,
            'minimum_amount' => 0,
            'maximum_amount' => 0,
            'borrower_scope' => 'group',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ], 'row_id');
    }

    /**
     * @param  list<array{0: string|null, 1: string}>  $stages
     */
    private function createHistory(int $loanRowId, array $stages): void
    {
        foreach ($stages as [$from, $to]) {
            DB::connection('tenant')->table('loan_status_histories')->insert([
                'tenant_id' => $this->tenantId,
                'id' => $this->nextId++,
                'loan_row_id' => $loanRowId,
                'from_status' => $from,
                'to_status' => $to,
                'changed_at' => '2025-02-26 00:00:00',
                'created_at' => now(),
            ]);
        }
    }

    private function createInstallment(int $loanRowId, int $number, string $dueDate): void
    {
        DB::connection('tenant')->table('loan_installments')->insert([
            'tenant_id' => $this->tenantId,
            'id' => $this->nextId++,
            'loan_row_id' => $loanRowId,
            'installment_number' => $number,
            'due_date' => $dueDate,
            'principal_due' => 100000,
            'interest_due' => 15000,
            'principal_paid' => 0,
            'interest_paid' => 0,
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createNegativeSavingsAccount(int $memberRowId): void
    {
        $table = SavingsModule::table('accounts', $this->tenantId);
        $productRowId = (int) DB::connection('tenant')->table(SavingsModule::table('products', $this->tenantId))
            ->where('tenant_id', $this->tenantId)
            ->value('row_id');

        DB::connection('tenant')->table($table)->insert([
            'tenant_id' => $this->tenantId,
            'account_number' => '1-001.52114-01',
            'member_row_id' => $memberRowId,
            'product_row_id' => $productRowId,
            'balance' => -300000,
            'interest_rate' => 1,
            'tax_rate' => 10,
            'admin_fee' => 3000,
            'opening_fee' => 0,
            'opened_at' => '2025-04-24',
            'status' => 'active',
            'authority_type' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
