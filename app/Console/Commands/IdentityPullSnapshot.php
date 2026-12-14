<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Identity\IdentityAuthorityClient;
use App\Services\Identity\IdentityAuthorityUnavailable;
use Illuminate\Console\Command;

final class IdentityPullSnapshot extends Command
{
    protected $signature = 'identity:pull-snapshot {public_id}';

    protected $description = 'Pull an identity snapshot from the configured authority';

    public function handle(IdentityAuthorityClient $authority): int
    {
        if (! $authority->isConfigured()) {
            $this->error('Identity authority is not configured.');

            return self::FAILURE;
        }

        try {
            $payload = $authority->snapshot((string) $this->argument('public_id'));
        } catch (IdentityAuthorityUnavailable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->line(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
