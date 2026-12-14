<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection((string) config('tenancy.platform_connection', 'platform'))
            ->table('users', function (Blueprint $table): void {
                $table->char('identity_public_id', 26)
                    ->nullable()
                    ->comment('Kunci global dari otoritas website');
                $table->index(['tenant_id', 'identity_public_id'], 'users_tenant_identity_public_id_index');
            });
    }

    public function down(): void
    {
        Schema::connection((string) config('tenancy.platform_connection', 'platform'))
            ->table('users', function (Blueprint $table): void {
                $table->dropIndex('users_tenant_identity_public_id_index');
                $table->dropColumn('identity_public_id');
            });
    }
};
