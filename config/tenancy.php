<?php

declare(strict_types=1);

return [
    'platform_connection' => 'platform',
    'tenant_connection' => 'tenant',

    'route_parameter' => env('TENANCY_ROUTE_PARAMETER', 'tenant'),
    'allow_header' => (bool) env('TENANCY_ALLOW_HEADER', false),
    'header' => env('TENANCY_HEADER', 'X-Tenant-Code'),
    'local_tenant' => env('TENANCY_LOCAL_TENANT', 'local'),

    /*
    |--------------------------------------------------------------------------
    | Demo Tenant
    |--------------------------------------------------------------------------
    |
    | Kode tenant yang landing page-nya menampilkan kartu akses sandbox.
    | Tidak ada kredensial yang diekspos; kartu hanya mengarah ke /login.
    |
    */
    'demo_tenant_code' => env('TENANCY_DEMO_TENANT', 'demo'),

    /*
    |--------------------------------------------------------------------------
    | Destructive Operations
    |--------------------------------------------------------------------------
    |
    | Allowlist kode tenant yang boleh dihapus lewat `tenancy:purge` tanpa
    | `--force`. Sengaja dibatasi ke tenant demo agar agen penguji/AI tidak
    | bisa menghapus tenant produksi karena salah perintah.
    |
    */

    'purge_allowlist' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('TENANCY_PURGE_ALLOWLIST', 'demo')),
    ))),

    /*
    |--------------------------------------------------------------------------
    | Demo Tenant Reset
    |--------------------------------------------------------------------------
    |
    | Nilai default untuk `php artisan tenancy:recreate-demo`, dipakai oleh
    | pengujian manual maupun otomatis supaya hasilnya deterministik.
    |
    */

    'demo_reset' => [
        'name' => env('TENANCY_DEMO_NAME', 'Demo'),
        'domain' => env('TENANCY_DEMO_DOMAIN', 'demo.siupknext.test'),
        'district_code' => env('TENANCY_DEMO_DISTRICT_CODE', '320104'),
        // Kosongkan untuk memakai password acak bawaan provisioning.
        'password' => (string) env('TENANCY_DEMO_PASSWORD', 'Demo#2026!'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Example Credential Store
    |--------------------------------------------------------------------------
    |
    | Production should replace ConfigShardCredentialProvider with an adapter
    | to a secret manager or encrypted credential store. The JSON object is
    | keyed by database_shards.credential_reference.
    |
    */
    'shard_credentials' => json_decode(
        (string) env('TENANCY_SHARD_CREDENTIALS_JSON', '{}'),
        true,
        flags: JSON_THROW_ON_ERROR,
    ),

    'shard_migration_path' => 'database/migrations/shard',
    'platform_migration_path' => 'database/migrations/platform',

    /*
    |--------------------------------------------------------------------------
    | Tenant Login Accounts
    |--------------------------------------------------------------------------
    |
    | When a tenant is provisioned, one login account is seeded for every role
    | in config/permissions.php so the new location can be accessed without
    | creating users manually. Usernames follow "{tenant code}.{role code}".
    |
    | Set TENANCY_SEED_USERS=false to skip automatic account creation. The
    | password below is only used for newly created accounts; existing users
    | keep their current password when provisioning is re-run.
    |
    */

    'seed_users' => [
        'enabled' => (bool) env('TENANCY_SEED_USERS', true),

        // Kosongkan untuk membiarkan sistem membuat password acak per provisioning.
        // Password acak ditampilkan sekali kepada superadmin yang mendaftarkan
        // tenant dan tidak pernah disimpan dalam bentuk plaintext.
        'password' => (string) env('TENANCY_SEED_USERS_PASSWORD', ''),
    ],
];
