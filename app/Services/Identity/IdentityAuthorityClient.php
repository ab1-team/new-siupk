<?php

declare(strict_types=1);

namespace App\Services\Identity;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use JsonException;

final class IdentityAuthorityClient
{
    private const VERIFY_PATH = '/api/v1/identity/verify';

    private const SNAPSHOT_PATH = '/api/v1/identity/snapshot/';

    public function isConfigured(): bool
    {
        return trim((string) config('services.identity_authority.url')) !== ''
            && (string) config('services.identity_authority.secret') !== '';
    }

    /**
     * @return array{valid: true, user: array<string, mixed>, tenants: array<int, mixed>}|null
     */
    public function verify(string $email, string $password): ?array
    {
        if (! $this->isConfigured()) {
            throw new IdentityAuthorityUnavailable('Identity authority is not configured.');
        }

        $timestamp = (string) ((int) floor(microtime(true) * 1000));

        try {
            $body = json_encode([
                'email' => $email,
                'password' => $password,
            ], JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new IdentityAuthorityUnavailable('Identity authority request could not be encoded.', previous: $exception);
        }

        $keyHash = hash('sha256', (string) config('services.identity_authority.secret'));
        $signature = hash_hmac('sha256', $timestamp.'.'.$body, $keyHash);
        $timeout = (int) config('services.identity_authority.timeout', 5);

        try {
            $response = Http::timeout($timeout > 0 ? $timeout : 5)
                ->withHeaders([
                    'X-Orchestrator-Timestamp' => $timestamp,
                    'X-Orchestrator-Signature' => $signature,
                    'X-Orchestrator-Key-Hash' => $keyHash,
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/json',
                ])
                ->withBody($body, 'application/json')
                ->post($this->endpoint());
        } catch (ConnectionException $exception) {
            throw new IdentityAuthorityUnavailable('Identity authority is unreachable.', previous: $exception);
        }

        if ($response->status() === 401) {
            return null;
        }

        if (! $response->successful()) {
            throw new IdentityAuthorityUnavailable('Identity authority returned an unusable response.');
        }

        $payload = $response->json();

        if (! is_array($payload)) {
            throw new IdentityAuthorityUnavailable('Identity authority returned an invalid payload.');
        }

        if (($payload['valid'] ?? null) === false) {
            return null;
        }

        if (($payload['valid'] ?? null) !== true
            || ! is_array($payload['user'] ?? null)
            || ! is_array($payload['tenants'] ?? null)) {
            throw new IdentityAuthorityUnavailable('Identity authority returned an invalid payload.');
        }

        return [
            'valid' => true,
            'user' => $payload['user'],
            'tenants' => $payload['tenants'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function snapshot(string $publicId): array
    {
        if (! $this->isConfigured()) {
            throw new IdentityAuthorityUnavailable('Identity authority is not configured.');
        }

        $timestamp = (string) ((int) floor(microtime(true) * 1000));
        $body = '';
        $keyHash = hash('sha256', (string) config('services.identity_authority.secret'));
        $signature = hash_hmac('sha256', $timestamp.'.'.$body, $keyHash);
        $timeout = (int) config('services.identity_authority.timeout', 5);

        try {
            $response = Http::timeout($timeout > 0 ? $timeout : 5)
                ->withHeaders([
                    'X-Orchestrator-Timestamp' => $timestamp,
                    'X-Orchestrator-Signature' => $signature,
                    'X-Orchestrator-Key-Hash' => $keyHash,
                    'Accept' => 'application/json',
                ])
                ->get($this->endpoint(self::SNAPSHOT_PATH.$publicId));
        } catch (ConnectionException $exception) {
            throw new IdentityAuthorityUnavailable('Identity authority is unreachable.', previous: $exception);
        }

        if (! $response->successful()) {
            throw new IdentityAuthorityUnavailable('Identity authority returned an unusable response.');
        }

        $payload = $response->json();
        if (! is_array($payload)) {
            throw new IdentityAuthorityUnavailable('Identity authority returned an invalid payload.');
        }

        return $payload;
    }

    private function endpoint(string $path = self::VERIFY_PATH): string
    {
        $url = rtrim((string) config('services.identity_authority.url'), '/');

        return str_ends_with($url, $path) ? $url : $url.$path;
    }
}
