<?php

declare(strict_types=1);

namespace App\Tenancy\Services;

use App\Models\Platform\DatabaseShard;
use App\Models\Platform\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * Penghapusan tenant secara menyeluruh (platform + shard).
 *
 * Latar belakang: sebelumnya tidak ada jalur resmi untuk menghapus tenant,
 * sehingga pembersihan dilakukan manual per-tabel dan mudah meninggalkan
 * sisa data (contoh nyata: `tenant_registry` tidak punya kolom `tenant_id`
 * sehingga barisnya tertinggal dan membuat provisioning ulang gagal dengan
 * "Duplicate entry" pada unique code).
 *
 * Layanan ini menjadi satu-satunya jalur yang dipakai controller, command,
 * dan proses rollback provisioning agar tidak ada lagi pembersihan ad-hoc.
 */
final class TenantPurgeService
{
    /**
     * Tabel shard yang tidak menyimpan data operasional per tenant dan tidak
     * boleh dihapus seluruhnya.
     *
     * @var list<string>
     */
    private const SHARD_SYSTEM_TABLES = ['migrations', 'outbox'];

    /**
     * @var list<string>
     */
    private const PLATFORM_SYSTEM_TABLES = ['tenants'];

    public function __construct(
        private readonly ShardConnectionManager $connections,
        private readonly TenantContext $context,
        private readonly PublicSiteResolver $publicSites,
    ) {}

    /**
     * Ringkasan data yang akan dihapus tanpa mengubah apa pun.
     *
     * @return array<string, mixed>
     */
    public function inspect(Tenant $tenant): array
    {
        $tenant->loadMissing('placement.shard');

        $summary = $this->emptySummary($tenant);

        $shard = $this->targetShard($tenant);
        if ($shard !== null) {
            try {
                $this->connections->connect($shard);
                if ($tenant->placement !== null) {
                    $this->context->initialize($tenant, $tenant->placement, $shard);
                }

                [$tenantTables, $suffixTables] = $this->shardTables(
                    DB::connection((string) config('tenancy.tenant_connection', 'tenant')),
                    (int) $tenant->row_id,
                );

                $connection = DB::connection((string) config('tenancy.tenant_connection', 'tenant'));
                foreach ($tenantTables as $table) {
                    $count = (int) $connection->table($table)->where('tenant_id', (int) $tenant->row_id)->count();
                    if ($count > 0) {
                        $summary['shard'][$table] = $count;
                    }
                }
                $summary['dropped_tables'] = $suffixTables;
            } finally {
                $this->context->clear();
                $this->connections->disconnect();
            }
        }

        $platform = DB::connection((string) config('tenancy.platform_connection', 'platform'));
        foreach ($this->platformTenantTables($platform) as $table) {
            $count = (int) $platform->table($table)->where('tenant_id', (int) $tenant->row_id)->count();
            if ($count > 0) {
                $summary['platform'][$table] = $count;
            }
        }

        return $summary;
    }

    /**
     * Hapus tenant dari seluruh penyimpanan.
     *
     * @return array<string, mixed>
     */
    public function purge(Tenant $tenant): array
    {
        $tenant->loadMissing('placement.shard');

        $id = (int) $tenant->row_id;
        $code = (string) $tenant->code;
        $summary = $this->emptySummary($tenant);

        $shard = $this->targetShard($tenant);
        if ($shard !== null) {
            try {
                $this->connections->connect($shard);
                if ($tenant->placement !== null) {
                    $this->context->initialize($tenant, $tenant->placement, $shard);
                }
                $this->purgeShard($tenant, $summary);
            } finally {
                $this->context->clear();
                $this->connections->disconnect();
            }
        }

        $this->purgePlatform($tenant, $summary);

        $this->publicSites->flush();

        $summary['tenant_deleted'] = Tenant::query()->whereKey($id)->doesntExist();
        $summary['code'] = $code;

        return $summary;
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    private function purgeShard(Tenant $tenant, array &$summary): void
    {
        $id = (int) $tenant->row_id;
        $connection = DB::connection((string) config('tenancy.tenant_connection', 'tenant'));
        $schema = $connection->getSchemaBuilder();

        [$tenantTables, $suffixTables] = $this->shardTables($connection, $id);

        // FK `tenant_id` mayoritas `restrictOnDelete` ke tenant_registry, jadi
        // pembersihan massal aman dilakukan dengan FK dimatikan sementara.
        $schema->disableForeignKeyConstraints();

        try {
            foreach ($tenantTables as $table) {
                $deleted = (int) $connection->table($table)->where('tenant_id', $id)->delete();
                if ($deleted > 0) {
                    $summary['shard'][$table] = $deleted;
                }
            }

            foreach ($suffixTables as $table) {
                $schema->dropIfExists($table);
                $summary['dropped_tables'][] = $table;
            }

            // Registry memakai primary key = tenants.row_id dan TIDAK punya
            // kolom tenant_id. `orWhere('code')` juga membersihkan baris sisa
            // dari purge lama yang mungkin sudah tidak sinkron.
            $registryDeleted = (int) $connection->table('tenant_registry')
                ->where('id', $id)
                ->orWhere('code', (string) $tenant->code)
                ->delete();

            if ($registryDeleted > 0) {
                $summary['shard']['tenant_registry'] = $registryDeleted;
            }
        } finally {
            $schema->enableForeignKeyConstraints();
        }
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    private function purgePlatform(Tenant $tenant, array &$summary): void
    {
        $id = (int) $tenant->row_id;
        $connection = DB::connection((string) config('tenancy.platform_connection', 'platform'));
        $schema = $connection->getSchemaBuilder();

        $schema->disableForeignKeyConstraints();

        try {
            foreach ($this->platformTenantTables($connection) as $table) {
                $deleted = (int) $connection->table($table)->where('tenant_id', $id)->delete();
                if ($deleted > 0) {
                    $summary['platform'][$table] = $deleted;
                }
            }

            $connection->table('tenants')->where('row_id', $id)->delete();
        } finally {
            $schema->enableForeignKeyConstraints();
        }
    }

    /**
     * @return array{0: list<string>, 1: list<string>} [tabel dengan tenant_id, tabel khusus tenant]
     */
    private function shardTables(Connection $connection, int $tenantId): array
    {
        $suffix = '_t'.$tenantId;
        $tenantTables = [];
        $suffixTables = [];

        foreach ($this->tableNames($connection) as $table) {
            if (in_array($table, self::SHARD_SYSTEM_TABLES, true)) {
                continue;
            }

            if ($table === 'tenant_registry') {
                continue;
            }

            if (str_ends_with($table, $suffix)) {
                $suffixTables[] = $table;

                continue;
            }

            if ($this->hasColumn($connection, $table, 'tenant_id')) {
                $tenantTables[] = $table;
            }
        }

        return [$tenantTables, $suffixTables];
    }

    /**
     * @return list<string>
     */
    private function platformTenantTables(Connection $connection): array
    {
        $tables = [];

        foreach ($this->tableNames($connection) as $table) {
            if (in_array($table, self::PLATFORM_SYSTEM_TABLES, true)) {
                continue;
            }

            if ($this->hasColumn($connection, $table, 'tenant_id')) {
                $tables[] = $table;
            }
        }

        return $tables;
    }

    /**
     * @return list<string>
     */
    private function tableNames(Connection $connection): array
    {
        return array_map(
            static fn (array $table): string => (string) $table['name'],
            $connection->getSchemaBuilder()->getTables(),
        );
    }

    private function hasColumn(Connection $connection, string $table, string $column): bool
    {
        foreach ($connection->getSchemaBuilder()->getColumns($table) as $definition) {
            if (($definition['name'] ?? null) === $column) {
                return true;
            }
        }

        return false;
    }

    /**
     * Shard yang dipakai untuk membersihkan data. Tenant tanpa placement
     * (mis. sisa provisioning lama) tetap dibersihkan dari shard aktif pertama
     * agar registry/tabel `_t{id}` tidak tertinggal.
     */
    private function targetShard(Tenant $tenant): ?DatabaseShard
    {
        $shard = $tenant->placement?->shard;

        if ($shard !== null) {
            return $shard;
        }

        return DatabaseShard::query()
            ->where('status', 'active')
            ->orderBy('row_id')
            ->first();
    }

    /**
     * @return array<string, mixed>
     */
    private function emptySummary(Tenant $tenant): array
    {
        return [
            'tenant_id' => (int) $tenant->row_id,
            'tenant_code' => (string) $tenant->code,
            'tenant_name' => (string) $tenant->name,
            'shard' => [],
            'platform' => [],
            'dropped_tables' => [],
            'tenant_deleted' => false,
        ];
    }
}
