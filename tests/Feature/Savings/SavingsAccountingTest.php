<?php

declare(strict_types=1);

namespace Tests\Feature\Savings;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Services\AccountBalanceQuery;
use App\Domain\Membership\Models\Member;
use App\Domain\Membership\Models\OrganizationProfile;
use App\Domain\Membership\Models\Person;
use App\Domain\Savings\Models\SavingsInterestRun;
use App\Domain\Savings\Models\SavingsProduct;
use App\Domain\Savings\Models\SavingsTransaction;
use App\Domain\Savings\Services\SavingsAccountingService;
use App\Domain\Savings\Services\SavingsModuleManager;
use App\Domain\Savings\Services\SavingsService;
use App\Models\Tenant\OrganizationUnit;
use App\Models\User;
use App\Tenancy\Middleware\ResolveTenant;
use App\Tenancy\Services\DefaultChartOfAccountsProvisioner;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsTenantTestDatabase;
use Tests\TestCase;

final class SavingsAccountingTest extends TestCase
{
    use BuildsTenantTestDatabase;

    private User $user;

    private Member $member;

    private SavingsProduct $product;

    private Account $cash;

    protected function setUp(): void
    {
        parent::setUp();
        $this->rebuildTenantTestDatabases();
        $this->withoutMiddleware([ResolveTenant::class, PreventRequestForgery::class]);

        $this->user = User::query()->create([
            'public_id' => (string) Str::ulid(),
            'tenant_id' => $this->testTenant->row_id,
            'name' => 'Petugas Simpanan',
            'email' => 'savings-accounting@example.test',
            'username' => 'savings_accounting_user',
            'password' => 'password',
            'status' => 'active',
        ]);

        OrganizationProfile::query()->create([
            'id' => 1,
            'legal_name' => 'Koperasi Simpan Pinjam Test',
            'short_name' => 'KSP Test',
            'address' => 'Jl. Simpanan No. 1',
            'phone' => '08123456789',
        ]);

        $unit = OrganizationUnit::query()->create([
            'id' => 1,
            'code' => 'V001',
            'name' => 'Desa Simpanan',
            'type' => 'village',
            'is_active' => true,
        ]);

        $person = Person::query()->create([
            'public_id' => (string) Str::ulid(),
            'full_name' => 'Anggota Simpanan',
            'national_identity_number' => '3201234567890099',
            'gender' => 'L',
            'phone' => '081200000000',
        ]);

        $this->member = Member::query()->create([
            'public_id' => (string) Str::ulid(),
            'person_row_id' => $person->row_id,
            'organization_unit_row_id' => $unit->row_id,
            'member_number' => 'AGT-SIMP-001',
            'registered_at' => '2026-01-01',
            'status' => 'active',
        ]);

        app(SavingsModuleManager::class)->enable((int) $this->testTenant->row_id);
        app(DefaultChartOfAccountsProvisioner::class)->ensureDefaults();

        $this->product = SavingsProduct::query()->where('code', '1')->firstOrFail();
        $this->cash = Account::query()->where('code', '1.1.01.01')->firstOrFail();
    }

    protected function tearDown(): void
    {
        $this->clearTenantTestContext();
        parent::tearDown();
    }

    public function test_savings_mutations_post_balanced_cash_and_liability_journals(): void
    {
        $service = app(SavingsService::class);

        $account = $service->openAccount([
            'member_row_id' => $this->member->row_id,
            'product_row_id' => $this->product->row_id,
            'opened_at' => '2026-01-15',
            'opening_amount' => 100000,
            'opening_fee' => 0,
            'cash_account_row_id' => $this->cash->row_id,
        ], (int) $this->user->row_id);

        $service->postTransaction($account, [
            'type' => 'setoran',
            'amount' => 50000,
            'transaction_date' => '2026-01-16',
            'reference' => 'SETOR-UJI',
            'description' => 'Setoran uji',
            'cash_account_row_id' => $this->cash->row_id,
        ], (int) $this->user->row_id);

        $service->postTransaction($account, [
            'type' => 'penarikan',
            'amount' => 20000,
            'transaction_date' => '2026-01-17',
            'reference' => 'TARIK-UJI',
            'description' => 'Penarikan uji',
            'cash_account_row_id' => $this->cash->row_id,
        ], (int) $this->user->row_id);

        $transactions = SavingsTransaction::query()
            ->where('account_row_id', $account->row_id)
            ->orderBy('transaction_date')
            ->orderBy('row_id')
            ->get();

        $journals = JournalEntry::query()
            ->where('source_type', SavingsAccountingService::SOURCE_TYPE)
            ->whereIn('source_row_id', $transactions->pluck('row_id')->all())
            ->with('lines')
            ->get();

        self::assertCount($transactions->count(), $journals);

        foreach ($journals as $journal) {
            self::assertSame('posted', $journal->status);
            self::assertCount(2, $journal->lines);
            self::assertSame(
                round((float) $journal->lines->sum('debit'), 2),
                round((float) $journal->lines->sum('credit'), 2),
            );
        }

        self::assertSame(130000.0, (float) $account->fresh()->balance);

        $balances = app(AccountBalanceQuery::class);
        $asOf = CarbonImmutable::parse('2026-01-31');

        $cashBalance = $balances->asOfRaw($this->cash, $asOf)['signed'];
        self::assertSame(130000.0, $cashBalance);

        $savings = Account::query()->where('code', '2.1.12.01')->firstOrFail();
        $savingsBalance = $balances->asOfRaw($savings, $asOf)['signed'];
        self::assertSame(130000.0, $savingsBalance);
    }

    public function test_backfill_uses_offset_instead_of_cash(): void
    {
        $service = app(SavingsService::class);

        $account = $service->openAccount([
            'member_row_id' => $this->member->row_id,
            'product_row_id' => $this->product->row_id,
            'opened_at' => '2026-01-15',
            'opening_amount' => 100000,
            'opening_fee' => 0,
            'cash_account_row_id' => $this->cash->row_id,
        ], (int) $this->user->row_id);

        // Simulasikan mutasi lama yang belum berjurnal.
        $legacy = SavingsTransaction::query()->create([
            'account_row_id' => $account->row_id,
            'transaction_date' => '2026-01-20',
            'type' => SavingsTransaction::TYPE_DEPOSIT,
            'code' => SavingsTransaction::CODE_DEPOSIT,
            'direction' => 'in',
            'amount' => 25000,
            'balance_after' => 125000,
            'reference' => 'LEGACY-UJI',
            'description' => 'Mutasi lama',
            'created_by_user_id' => (int) $this->user->row_id,
        ]);

        $entry = app(SavingsAccountingService::class)->postTransaction(
            account: $account,
            transaction: $legacy,
            userId: (int) $this->user->row_id,
            backfillOffsetCode: '3.1.02.01',
        );

        self::assertNotNull($entry);
        self::assertSame('posted', $entry->status);

        $offset = Account::query()->where('code', '3.1.02.01')->firstOrFail();
        $offsetBalance = app(AccountBalanceQuery::class)->asOfRaw($offset, CarbonImmutable::parse('2026-01-31'))['signed'];

        // Deposit backfill: D Modal Lain-lain, K Simpanan. Modal normal C,
        // sehingga saldo menjadi negatif (debit) sebesar nominal deposit.
        self::assertSame(-25000.0, $offsetBalance);

        // Jurnal setoran awal tetap memakai kas; backfill tidak menambah kas.
        $cashBalance = app(AccountBalanceQuery::class)->asOfRaw($this->cash, CarbonImmutable::parse('2026-01-31'))['signed'];
        self::assertSame(100000.0, $cashBalance);
    }

    public function test_carry_forward_writes_year_openings_without_touching_other_liabilities(): void
    {
        $service = app(SavingsService::class);
        $userId = (int) $this->user->row_id;

        $account = $service->openAccount([
            'member_row_id' => $this->member->row_id,
            'product_row_id' => $this->product->row_id,
            'opened_at' => '2024-01-15',
            'opening_amount' => 100000,
            'opening_fee' => 0,
            'cash_account_row_id' => $this->cash->row_id,
        ], $userId);

        foreach ([
            ['date' => '2024-06-01', 'amount' => 50000, 'reference' => 'SETOR-2024'],
            ['date' => '2025-06-01', 'amount' => 25000, 'reference' => 'SETOR-2025'],
        ] as $row) {
            $service->postTransaction($account, [
                'type' => 'setoran',
                'amount' => $row['amount'],
                'transaction_date' => $row['date'],
                'reference' => $row['reference'],
                'description' => 'Setoran uji carry-forward',
                'cash_account_row_id' => $this->cash->row_id,
            ], $userId);
        }

        $result = app(SavingsAccountingService::class)->carryForwardOpenings(2026, '3.1.02.01', $userId);

        self::assertSame([], $result['errors']);
        $years = collect($result['years'])->keyBy('year');

        self::assertSame('ditulis', $years[2025]['status']);
        self::assertSame(150000.0, $years[2025]['total']);
        self::assertSame('ditulis', $years[2026]['status']);
        self::assertSame(175000.0, $years[2026]['total']);

        $savings = Account::query()->where('code', '2.1.12.01')->firstOrFail();
        $offset = Account::query()->where('code', '3.1.02.01')->firstOrFail();
        $otherLiability = Account::query()->where('code', '2.1.05.01')->firstOrFail();

        $openings = DB::connection('tenant')
            ->table('account_opening_balances')
            ->where('tenant_id', $this->testTenant->row_id)
            ->whereIn('fiscal_year', [2025, 2026])
            ->whereIn('account_row_id', [$savings->row_id, $offset->row_id, $otherLiability->row_id])
            ->get()
            ->keyBy(fn ($row): string => $row->fiscal_year.':'.$row->account_row_id);

        self::assertSame(150000.0, (float) $openings['2025:'.$savings->row_id]->credit);
        self::assertSame(150000.0, (float) $openings['2025:'.$offset->row_id]->debit);
        self::assertSame(175000.0, (float) $openings['2026:'.$savings->row_id]->credit);
        self::assertSame(175000.0, (float) $openings['2026:'.$offset->row_id]->debit);
        self::assertFalse($openings->has('2025:'.$otherLiability->row_id));
        self::assertFalse($openings->has('2026:'.$otherLiability->row_id));

        $again = app(SavingsAccountingService::class)->carryForwardOpenings(2026, '3.1.02.01', $userId);

        self::assertSame([], $again['errors']);
        foreach ($again['years'] as $year) {
            self::assertSame('dilewati (opening sudah ada)', $year['status']);
        }
    }

    public function test_voiding_interest_run_reverses_posted_journals(): void
    {
        $service = app(SavingsService::class);
        $userId = (int) $this->user->row_id;

        $service->openAccount([
            'member_row_id' => $this->member->row_id,
            'product_row_id' => $this->product->row_id,
            'opened_at' => '2026-01-15',
            'opening_amount' => 100000,
            'opening_fee' => 0,
            'cash_account_row_id' => $this->cash->row_id,
        ], $userId);

        $service->postInterest(2026, 2, $userId);

        $run = SavingsInterestRun::query()->where('period', '2026-02')->firstOrFail();
        $transactions = SavingsTransaction::query()
            ->where('interest_run_row_id', $run->row_id)
            ->get();

        self::assertNotEmpty($transactions);

        $journals = JournalEntry::query()
            ->where('source_type', SavingsAccountingService::SOURCE_TYPE)
            ->whereIn('source_row_id', $transactions->pluck('row_id')->all())
            ->get();

        self::assertCount($transactions->count(), $journals);

        $service->voidInterestRun($run, $userId);

        self::assertNull(SavingsInterestRun::query()->where('period', '2026-02')->first());
        self::assertSame(0, SavingsTransaction::query()->where('interest_run_row_id', $run->row_id)->count());

        foreach ($journals as $journal) {
            $reversal = JournalEntry::query()
                ->where('reversed_entry_row_id', $journal->row_id)
                ->first();

            self::assertNotNull($reversal);
            self::assertSame('posted', $reversal->status);
        }

        $savings = Account::query()->where('code', '2.1.12.01')->firstOrFail();
        $balance = app(AccountBalanceQuery::class)->asOfRaw($savings, CarbonImmutable::now())['signed'];

        self::assertSame(100000.0, $balance);
    }
}
