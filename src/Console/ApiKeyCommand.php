<?php

declare(strict_types=1);

namespace SolutionForest\AiKit\Console;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Console\Command;
use InvalidArgumentException;
use SolutionForest\AiKit\Models\ApiKey;
use SolutionForest\AiKit\Services\ApiKeyService;

/**
 * Manage API keys from the CLI.
 *
 *   ai-kit:key list
 *   ai-kit:key new "Production" --collection=handbook --expires=90
 *   ai-kit:key show 1
 *   ai-kit:key rotate 1
 *   ai-kit:key revoke 1
 *   ai-kit:key delete 1
 *
 * The plaintext token is printed exactly once (new/rotate) — only its hash is
 * stored, so it cannot be recovered later.
 */
final class ApiKeyCommand extends Command
{
    protected $signature = 'ai-kit:key
        {action=list : list|new|show|rotate|revoke|delete}
        {name? : Name (for new) or key id (for the other actions)}
        {--collection=* : Allowed collection slug (repeatable; omit to allow all)}
        {--expires= : Days until expiry (30) or a date (2026-12-31)}
        {--tenant= : Tenant id when tenancy is enabled}
        {--json}';

    protected $description = 'Manage ai-kit API keys (RAG HTTP API credentials)';

    public function handle(ApiKeyService $keys): int
    {
        return match ((string) $this->argument('action')) {
            'list' => $this->list($keys),
            'new' => $this->new($keys),
            'show' => $this->show($keys),
            'rotate' => $this->rotate($keys),
            'revoke' => $this->revoke($keys),
            'delete' => $this->delete($keys),
            default => $this->failWith('Unknown action. Use list|new|show|rotate|revoke|delete.'),
        };
    }

    private function list(ApiKeyService $keys): int
    {
        $rows = $keys->all()->map(fn (ApiKey $key): array => [
            'id' => $key->id,
            'name' => $key->name,
            'prefix' => $key->prefix,
            'collections' => $this->collectionsLabel($key),
            'status' => $key->status(),
            'last_used' => $key->last_used_at?->toDateTimeString() ?? '—',
            'expires' => $key->expires_at?->toDateTimeString() ?? 'never',
        ]);

        if ($this->option('json')) {
            $this->line($rows->values()->toJson(JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        $rows->isEmpty()
            ? $this->warn('No API keys. Create one: ai-kit:key new "Production" --collection=default')
            : $this->table(
                ['ID', 'Name', 'Prefix', 'Collections', 'Status', 'Last used', 'Expires'],
                $rows->map(fn (array $row): array => array_values($row))->all(),
            );

        return self::SUCCESS;
    }

    private function new(ApiKeyService $keys): int
    {
        $name = (string) $this->argument('name');

        if ($name === '') {
            return $this->failWith('Provide a name: ai-kit:key new "Production"');
        }

        try {
            $expiresAt = $this->expiresAt();
        } catch (InvalidArgumentException $error) {
            return $this->failWith($error->getMessage());
        }

        ['key' => $key, 'token' => $token] = $keys->create(
            $name,
            (array) $this->option('collection'),
            $expiresAt,
            $this->option('tenant'),
        );

        if ($this->option('json')) {
            $this->line(json_encode([
                'id' => $key->id,
                'name' => $key->name,
                'token' => $token,
                'collections' => $key->allowedCollections(),
                'expires_at' => $key->expires_at?->toIso8601String(),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        $this->components->info("Created API key [#{$key->id}] {$key->name}.");
        $this->newLine();
        $this->line("  Token: <fg=green;options=bold>{$token}</>");
        $this->newLine();
        $this->components->warn('Copy it now — only its hash is stored, so it cannot be shown again.');

        return self::SUCCESS;
    }

    private function show(ApiKeyService $keys): int
    {
        $key = $keys->findById((string) $this->argument('name'));

        if ($key === null) {
            return $this->failWith('API key not found.');
        }

        $payload = [
            'id' => $key->id,
            'name' => $key->name,
            'prefix' => $key->prefix,
            'tenant_id' => $key->tenant_id,
            'collections' => $key->allowedCollections(),
            'status' => $key->status(),
            'last_used_at' => $key->last_used_at?->toDateTimeString(),
            'expires_at' => $key->expires_at?->toDateTimeString(),
            'revoked_at' => $key->revoked_at?->toDateTimeString(),
            'created_at' => $key->created_at?->toDateTimeString(),
        ];

        if ($this->option('json')) {
            $this->line(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        $this->table(
            ['Field', 'Value'],
            collect($payload)
                ->map(fn ($value, string $field): array => [
                    $field,
                    is_array($value) ? ($value === [] ? 'all' : implode(', ', $value)) : (string) ($value ?? '—'),
                ])
                ->values()
                ->all(),
        );

        return self::SUCCESS;
    }

    private function rotate(ApiKeyService $keys): int
    {
        $key = $keys->findById((string) $this->argument('name'));

        if ($key === null) {
            return $this->failWith('API key not found.');
        }

        if ($key->isRevoked()) {
            return $this->failWith('A revoked key cannot be rotated. Create a new key instead.');
        }

        if (! $this->option('no-interaction') && ! $this->confirm("Rotate [{$key->name}]? The current token will stop working immediately.")) {
            return self::SUCCESS;
        }

        ['token' => $token] = $keys->rotate($key);

        if ($this->option('json')) {
            $this->line(json_encode(['id' => $key->id, 'token' => $token], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        $this->components->info("Rotated API key [#{$key->id}] {$key->name}.");
        $this->newLine();
        $this->line("  Token: <fg=green;options=bold>{$token}</>");
        $this->newLine();
        $this->components->warn('Copy it now — the previous token no longer works.');

        return self::SUCCESS;
    }

    private function revoke(ApiKeyService $keys): int
    {
        $key = $keys->findById((string) $this->argument('name'));

        if ($key === null) {
            return $this->failWith('API key not found.');
        }

        if (! $key->isRevoked()) {
            if ($this->option('no-interaction')) {
                $keys->revoke($key);
            } elseif ($this->confirm("Revoke [{$key->name}]? Requests using this token will start failing immediately.")) {
                $keys->revoke($key);
            } else {
                return self::SUCCESS;
            }
        }

        $this->components->info("Revoked API key [#{$key->id}] {$key->name}.");

        return self::SUCCESS;
    }

    private function delete(ApiKeyService $keys): int
    {
        $key = $keys->findById((string) $this->argument('name'));

        if ($key === null) {
            return $this->failWith('API key not found.');
        }

        if (! $this->option('no-interaction') && ! $this->confirm("Delete API key [{$key->name}] permanently?")) {
            return self::SUCCESS;
        }

        $keys->delete($key);
        $this->components->info("Deleted API key [#{$key->id}] {$key->name}.");

        return self::SUCCESS;
    }

    private function collectionsLabel(ApiKey $key): string
    {
        $allowed = $key->allowedCollections();

        return $allowed === [] ? 'all' : implode(', ', $allowed);
    }

    /**
     * Parse --expires: a number of days ("30") or an absolute date.
     */
    private function expiresAt(): ?DateTimeInterface
    {
        $value = $this->option('expires');

        if ($value === null || $value === '') {
            return null;
        }

        $value = trim((string) $value);

        if (ctype_digit($value)) {
            if ((int) $value <= 0) {
                throw new InvalidArgumentException('--expires must be a positive number of days.');
            }

            return now()->addDays((int) $value);
        }

        try {
            $date = CarbonImmutable::parse($value);
        } catch (InvalidArgumentException) {
            throw new InvalidArgumentException("Invalid --expires value [{$value}]. Use days (30) or a date (2026-12-31).");
        }

        if ($date->isPast()) {
            throw new InvalidArgumentException("The --expires date [{$value}] is in the past.");
        }

        return $date;
    }

    private function failWith(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }
}
