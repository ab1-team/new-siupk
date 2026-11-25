<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Platform\Tenant;
use App\Models\User;
use App\Services\TenantRegistrationService;
use App\Tenancy\Services\PublicSiteResolver;
use App\Tenancy\Services\TenantPurgeService;
use App\Tenancy\Services\TenantRegistrySynchronizer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Reset deterministik tenant demo untuk pengujian manual maupun otomatis.
 *
 * Menghapus tenant demo yang ada (lewat TenantPurgeService), membuat ulang
 * dengan data wilayah + akun role, memasang kembali custom domain, dan
 * mencetak kredensial. Aman diulang berkali-kali (idempotent).
 */
final class RecreateDemoTenantCommand extends Command
{
    protected $signature = 'tenancy:recreate-demo
        {--password= : Password awal untuk semua akun role}
        {--domain= : Custom domain tenant demo}
        {--district-code= : Kode kecamatan (6 digit)}
        {--force : Izinkan di luar environment local/testing}';

    protected $description = 'Hapus dan buat ulang tenant demo secara idempotent (aman untuk pengujian berulang).';

    public function handle(
        TenantPurgeService $purger,
        TenantRegistrationService $registration,
        TenantRegistrySynchronizer $registry,
        PublicSiteResolver $publicSites,
    ): int {
        if (! $this->option('force') && ! app()->environment(['local', 'testing'])) {
            $this->error('Command ini hanya boleh dijalankan di local/testing (atau pakai --force).');

            return self::FAILURE;
        }

        $code = (string) config('tenancy.demo_tenant_code', 'demo');
        $name = (string) config('tenancy.demo_reset.name', 'Demo');
        $domain = (string) ($this->option('domain') ?: config('tenancy.demo_reset.domain', 'demo.siupknext.test'));
        $district = (string) ($this->option('district-code') ?: config('tenancy.demo_reset.district_code', '320104'));
        $password = (string) ($this->option('password') ?: config('tenancy.demo_reset.password', 'Demo#2026!'));

        $this->line("Reset tenant [{$code}] (domain {$domain}, kecamatan {$district})...");

        $existing = Tenant::query()->where('code', $code)->first();
        if ($existing !== null) {
            $result = $purger->purge($existing);
            $this->line(sprintf(
                '  - tenant lama dihapus: %d baris shard, %d tabel modul.',
                array_sum($result['shard']),
                count($result['dropped_tables']),
            ));
        } else {
            // Registry bisa tertinggal dari purge manual lama meski baris tenant
            // platform sudah tidak ada. Bersihkan agar kode bisa dipakai lagi.
            $stale = (int) DB::connection((string) config('tenancy.tenant_connection', 'tenant'))
                ->table('tenant_registry')
                ->where('code', $code)
                ->delete();

            if ($stale > 0) {
                $this->line("  - registry basi dibersihkan: {$stale} baris.");
            }
        }

        // Pastikan akun role baru memakai password yang sudah diketahui penguji.
        config([
            'tenancy.seed_users.enabled' => true,
            'tenancy.seed_users.password' => $password,
        ]);

        $created = $registration->register([
            'name' => $name,
            'code' => $code,
            'district_code' => $district,
            'with_simpanan' => true,
        ]);

        $tenant = $created['tenant'];

        $metadata = is_array($tenant->metadata) ? $tenant->metadata : [];
        $metadata['domains'] = [$domain];

        $tenant->forceFill([
            'status' => 'active',
            'suspended_at' => null,
            'metadata' => $metadata,
        ])->save();

        $registry->sync($tenant);
        $publicSites->flush();

        $this->newLine();
        $this->info("Tenant [{$tenant->code}] siap dipakai (row_id {$tenant->row_id}).");
        $this->line("  URL      : http://{$domain}/login");
        $this->line("  Username : {$tenant->code}.admin");
        $this->line("  Password : {$password} (semua akun role memakai password ini)");
        $this->line('  Akun role: '.User::query()->where('tenant_id', $tenant->row_id)->pluck('username')->implode(', '));

        return self::SUCCESS;
    }
}
