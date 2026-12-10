<?php

declare(strict_types=1);

namespace SolutionForest\AiKit\Models;

use SolutionForest\AiKit\Models\Concerns\BelongsToTenant;
/**
 * An API key that authenticates requests to the ai-kit HTTP API.
 *
 * The plaintext token is never stored: only its SHA-256 hash. It is shown once
 * by ApiKeyService::create()/rotate() and cannot be recovered afterwards.
 *
 * Each key may be scoped to a set of collection slugs; an empty set means the
 * key can query every knowledge base. Keys are always scoped to a tenant when
 * tenancy is enabled (the key's tenant becomes the active tenant for the
 * request).
 *
 * @property int $id
 * @property string|null $tenant_id
 * @property string $name
 * @property string $key_hash
 * @property string $prefix
 * @property array<int, string>|null $collections
 * @property \Illuminate\Support\Carbon|null $last_used_at
 * @property \Illuminate\Support\Carbon|null $expires_at
 * @property \Illuminate\Support\Carbon|null $revoked_at
 */
final class ApiKey extends AiKitModel
{
    use BelongsToTenant;

    protected string $baseTable = 'api_keys';

    protected $guarded = ['id', 'key_hash'];

    protected $hidden = ['key_hash'];

    protected $casts = [
        'collections' => 'array',
        'last_used_at' => 'datetime',
        'expires_at' => 'datetime',
        'revoked_at' => 'datetime',
    ];

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public function isActive(): bool
    {
        return ! $this->isRevoked() && ! $this->isExpired();
    }

    public function status(): string
    {
        return match (true) {
            $this->isRevoked() => 'revoked',
            $this->isExpired() => 'expired',
            default => 'active',
        };
    }

    /**
     * @return list<string>
     */
    public function allowedCollections(): array
    {
        return array_values(array_filter(
            (array) ($this->collections ?? []),
            fn ($slug): bool => is_string($slug) && $slug !== '',
        ));
    }

    public function allowsCollection(?string $slug): bool
    {
        $allowed = $this->allowedCollections();

        // Unrestricted key.
        if ($allowed === []) {
            return true;
        }

        return $slug !== null && $slug !== '' && in_array($slug, $allowed, true);
    }

    /**
     * Record usage, throttled so a busy key does not write on every request.
     */
    public function markUsed(): void
    {
        $interval = (int) config('ai-kit.api_keys.touch_interval', 60);

        if ($this->last_used_at !== null && $this->last_used_at->gt(now()->subSeconds($interval))) {
            return;
        }

        $this->forceFill(['last_used_at' => now()])->saveQuietly();
    }
}
