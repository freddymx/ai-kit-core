<?php

declare(strict_types=1);

namespace SolutionForest\AiKit\Services;

use DateTimeInterface;
use Illuminate\Support\Collection as Support;
use Illuminate\Support\Str;
use InvalidArgumentException;
use SolutionForest\AiKit\AiKit;
use SolutionForest\AiKit\Models\ApiKey;

/**
 * API key lifecycle shared by every surface: the CLI (`ai-kit:key`), the
 * Filament resource, and the HTTP middleware.
 *
 * Tokens are high-entropy and only their SHA-256 hash is persisted, so the
 * plaintext is returned exactly once — by create() or rotate().
 */
final class ApiKeyService
{
    /**
     * @return Support<int, ApiKey>
     */
    public function all(): Support
    {
        return ApiKey::query()->orderByDesc('id')->get();
    }

    public function findById(int|string $id): ?ApiKey
    {
        return ApiKey::query()->whereKey($id)->first();
    }

    /**
     * Resolve an API key from a plaintext token. Returns it even when revoked
     * or expired so the caller can answer with the right reason; use
     * ApiKey::isActive() to gate the request.
     */
    public function find(string $token): ?ApiKey
    {
        $token = trim($token);

        if ($token === '') {
            return null;
        }

        return ApiKey::query()->where('key_hash', self::hash($token))->first();
    }

    /**
     * Create a key and return it together with the plaintext token.
     *
     * @param  array<int, string>  $collections  Allowed slugs; empty = all.
     * @return array{key: ApiKey, token: string}
     */
    public function create(
        string $name,
        array $collections = [],
        ?DateTimeInterface $expiresAt = null,
        ?string $tenantId = null,
    ): array {
        $token = self::generateToken();
        $collections = $this->normalizeCollections($collections);
        $tenantId ??= app(AiKit::class)->tenant();

        // Fail closed: with tenancy enabled a key without a tenant would run
        // without tenant scope (and could resolve other tenants' collections).
        if ($tenantId === null && app(AiKit::class)->tenancyEnabled()) {
            throw new InvalidArgumentException(
                'Tenancy is enabled, so an API key must belong to a tenant. '
                . 'Create it with an active tenant or pass the tenant id explicitly.',
            );
        }

        $key = new ApiKey();
        $key->forceFill([
            'tenant_id' => $tenantId,
            'name' => $name,
            'key_hash' => self::hash($token),
            'prefix' => self::prefixOf($token),
            'collections' => $collections === [] ? null : $collections,
            'expires_at' => $expiresAt,
        ])->save();

        return ['key' => $key, 'token' => $token];
    }

    /**
     * Replace a key's token. The previous token stops working immediately.
     * Revoked keys are refused: rotating one would silently reactivate it, so
     * create a new key instead.
     *
     * @return array{key: ApiKey, token: string}
     */
    public function rotate(ApiKey|int|string $key): array
    {
        $key = $this->resolve($key);

        if ($key->isRevoked()) {
            throw new InvalidArgumentException(
                'A revoked API key cannot be rotated. Create a new key instead.',
            );
        }

        $token = self::generateToken();

        $key->forceFill([
            'key_hash' => self::hash($token),
            'prefix' => self::prefixOf($token),
            'last_used_at' => null,
        ])->save();

        return ['key' => $key, 'token' => $token];
    }

    /** @return bool Whether the key was active before this call. */
    public function revoke(ApiKey|int|string $key): bool
    {
        $key = $this->resolve($key);

        if ($key->isRevoked()) {
            return false;
        }

        $key->forceFill(['revoked_at' => now()])->save();

        return true;
    }

    public function delete(ApiKey|int|string $key): bool
    {
        return (bool) $this->resolve($key)->delete();
    }

    public function resolve(ApiKey|int|string $key): ApiKey
    {
        $model = $key instanceof ApiKey ? $key : $this->findById($key);

        if ($model === null) {
            throw new InvalidArgumentException('API key not found.');
        }

        return $model;
    }

    /**
     * Trim, drop blanks, de-duplicate — while preserving order.
     *
     * @param  array<int|string, mixed>  $collections
     * @return list<string>
     */
    public function normalizeCollections(array $collections): array
    {
        $slugs = array_map(
            fn ($slug): string => is_string($slug) ? trim($slug) : '',
            array_values($collections),
        );

        return array_values(array_unique(array_filter($slugs, fn (string $slug): bool => $slug !== '')));
    }

    private static function generateToken(): string
    {
        return (string) config('ai-kit.api_keys.prefix', 'aik_') . Str::random(48);
    }

    private static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    private static function prefixOf(string $token): string
    {
        return substr($token, 0, 12);
    }
}
