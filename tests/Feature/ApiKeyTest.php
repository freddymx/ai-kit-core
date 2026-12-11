<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use SolutionForest\AiKit\Agents\RagAgent;
use SolutionForest\AiKit\AiKit;
use SolutionForest\AiKit\Models\ApiKey;
use SolutionForest\AiKit\Services\ApiKeyService;

uses(RefreshDatabase::class);

/**
 * Create a key and return [ApiKey, plaintext token].
 *
 * @param  array<int, string>  $collections
 * @return array{0: ApiKey, 1: string}
 */
function makeTestApiKey(array $collections = [], ?DateTimeInterface $expiresAt = null): array
{
    $result = app(ApiKeyService::class)->create('Acme client', $collections, $expiresAt);

    return [$result['key'], $result['token']];
}

it('stores only a hash of the token and returns the plaintext once', function (): void {
    [$key, $token] = makeTestApiKey(['kb']);

    expect($token)->toStartWith('aik_')
        ->and($key->prefix)->toBe(substr($token, 0, 12))
        ->and($key->allowedCollections())->toBe(['kb'])
        ->and($key->key_hash)->toBe(hash('sha256', $token))
        ->and($key->isActive())->toBeTrue();

    // A fresh lookup by token resolves the same key.
    expect(app(ApiKeyService::class)->find($token)?->id)->toBe($key->id)
        ->and(app(ApiKeyService::class)->find('aik_wrong'))->toBeNull();
});

it('manages API keys from the CLI', function (): void {
    $this->artisan('ai-kit:key', [
        'action' => 'new',
        'name' => 'Production',
        '--collection' => ['kb', 'faq'],
        '--expires' => '30',
    ])->expectsOutputToContain('aik_')->assertSuccessful();

    $key = ApiKey::sole();

    expect($key->name)->toBe('Production')
        ->and($key->allowedCollections())->toBe(['kb', 'faq'])
        ->and($key->expires_at)->not->toBeNull();

    $this->artisan('ai-kit:key', ['action' => 'list', '--json' => true])
        ->expectsOutputToContain('Production')
        ->assertSuccessful();

    $this->artisan('ai-kit:key', ['action' => 'revoke', 'name' => (string) $key->id, '--no-interaction' => true])
        ->assertSuccessful();

    expect($key->fresh()->isRevoked())->toBeTrue();
});

it('accepts an absolute expiry date and rejects a past one', function (): void {
    $this->artisan('ai-kit:key', ['action' => 'new', 'name' => 'Dated', '--expires' => '2035-01-01'])
        ->assertSuccessful();

    expect(ApiKey::sole()->expires_at->toDateString())->toBe('2035-01-01');

    $this->artisan('ai-kit:key', ['action' => 'new', 'name' => 'Too late', '--expires' => '2000-01-01'])
        ->assertFailed();

    $this->artisan('ai-kit:key', ['action' => 'new', 'name' => 'Zero days', '--expires' => '0'])
        ->assertFailed();

    expect(ApiKey::count())->toBe(1);
});

it('rejects a request with no API key', function (): void {
    $this->postJson('/api/ai-kit/v1/search', ['query' => 'refunds'])
        ->assertUnauthorized()
        ->assertJsonPath('message', fn (string $message): bool => str_contains($message, 'API key is required'));
});

it('rejects an unknown API key', function (): void {
    $this->postJson('/api/ai-kit/v1/search', ['query' => 'refunds'], [
        'Authorization' => 'Bearer aik_not-a-real-token',
    ])->assertUnauthorized();
});

it('searches the knowledge base named by the key', function (): void {
    seedCollection('kb');
    [, $token] = makeTestApiKey();

    $this->postJson('/api/ai-kit/v1/search', [
        'query' => 'refunds',
        'collection' => 'kb',
    ], ['Authorization' => "Bearer {$token}"])
        ->assertOk()
        ->assertJsonPath('collection', 'kb')
        ->assertJsonStructure(['collection', 'results' => [['document_title', 'chunk_index', 'score', 'content']]]);
});

it('accepts the key in the configured header', function (): void {
    seedCollection('kb');
    [, $token] = makeTestApiKey();

    $this->postJson('/api/ai-kit/v1/search', ['query' => 'refunds', 'collection' => 'kb'], [
        'X-Api-Key' => $token,
    ])->assertOk()->assertJsonPath('collection', 'kb');
});

it('infers the only allowed collection when the request omits it', function (): void {
    seedCollection('kb');
    [, $token] = makeTestApiKey(['kb']);

    $this->postJson('/api/ai-kit/v1/search', ['query' => 'refunds'], [
        'Authorization' => "Bearer {$token}",
    ])->assertOk()->assertJsonPath('collection', 'kb');
});

it('requires an explicit collection when the key allows several', function (): void {
    [, $token] = makeTestApiKey(['kb', 'faq']);

    $this->postJson('/api/ai-kit/v1/search', ['query' => 'refunds'], [
        'Authorization' => "Bearer {$token}",
    ])->assertStatus(422);
});

it('refuses a collection the key is not scoped to', function (): void {
    seedCollection('kb');
    [, $token] = makeTestApiKey(['kb']);

    $this->postJson('/api/ai-kit/v1/search', ['query' => 'refunds', 'collection' => 'faq'], [
        'Authorization' => "Bearer {$token}",
    ])->assertForbidden();
});

it('answers a question over the key-authenticated API', function (): void {
    seedCollection('kb');
    [, $token] = makeTestApiKey(['kb']);
    RagAgent::fake(['Refunds take fourteen days.']);

    $this->postJson('/api/ai-kit/v1/ask', ['message' => 'How long do refunds take?'], [
        'Authorization' => "Bearer {$token}",
    ])
        ->assertOk()
        ->assertJsonPath('collection', 'kb')
        ->assertJsonPath('answer', 'Refunds take fourteen days.')
        ->assertJsonStructure(['collection', 'answer', 'citations', 'usage']);
});

it('rejects revoked and expired keys', function (): void {
    [$revoked, $revokedToken] = makeTestApiKey(['kb']);
    app(ApiKeyService::class)->revoke($revoked);

    [, $expiredToken] = makeTestApiKey(['kb'], now()->subDay());

    foreach ([$revokedToken, $expiredToken] as $token) {
        $this->postJson('/api/ai-kit/v1/search', ['query' => 'refunds', 'collection' => 'kb'], [
            'Authorization' => "Bearer {$token}",
        ])->assertUnauthorized();
    }
});

it('rotates a key so the old token stops working', function (): void {
    [$key, $oldToken] = makeTestApiKey(['kb']);
    ['token' => $newToken] = app(ApiKeyService::class)->rotate($key);

    seedCollection('kb');

    $this->postJson('/api/ai-kit/v1/search', ['query' => 'refunds', 'collection' => 'kb'], [
        'Authorization' => "Bearer {$oldToken}",
    ])->assertUnauthorized();

    $this->postJson('/api/ai-kit/v1/search', ['query' => 'refunds', 'collection' => 'kb'], [
        'Authorization' => "Bearer {$newToken}",
    ])->assertOk();
});

it('throttles requests per API key', function (): void {
    config()->set('ai-kit.api_keys.throttle.max_attempts', 2);

    seedCollection('kb');
    [, $token] = makeTestApiKey(['kb']);

    $request = fn () => $this->postJson('/api/ai-kit/v1/search', ['query' => 'refunds'], [
        'Authorization' => "Bearer {$token}",
    ]);

    $request()->assertOk();
    $request()->assertOk();
    $request()->assertStatus(429);
});

it('records when a key was last used', function (): void {
    seedCollection('kb');
    [$key, $token] = makeTestApiKey(['kb']);

    $this->postJson('/api/ai-kit/v1/search', ['query' => 'refunds'], [
        'Authorization' => "Bearer {$token}",
    ])->assertOk();

    expect($key->fresh()->last_used_at)->not->toBeNull();
});

it('refuses to create a key without a tenant when tenancy is enabled', function (): void {
    config()->set('ai-kit.tenancy.enabled', true);

    expect(fn () => app(ApiKeyService::class)->create('Global client'))
        ->toThrow(InvalidArgumentException::class);

    expect(ApiKey::count())->toBe(0);
});

it('rejects a global key when tenancy is enabled', function (): void {
    // Created while tenancy is off, so the key has no tenant.
    [, $token] = makeTestApiKey(['kb']);

    config()->set('ai-kit.tenancy.enabled', true);

    $this->postJson('/api/ai-kit/v1/search', ['query' => 'refunds', 'collection' => 'kb'], [
        'Authorization' => "Bearer {$token}",
    ])->assertForbidden();
});

it('scopes a tenant key to its tenant', function (): void {
    config()->set('ai-kit.tenancy.enabled', true);

    app(AiKit::class)->setTenant('acme');
    seedCollection('kb');
    ['token' => $token] = app(ApiKeyService::class)->create('Acme client', ['kb'], null, 'acme');
    app(AiKit::class)->setTenant(null);

    $response = $this->postJson('/api/ai-kit/v1/search', ['query' => 'refunds'], [
        'Authorization' => "Bearer {$token}",
    ])->assertOk()->assertJsonPath('collection', 'kb');

    expect($response->json('results'))->not->toBeEmpty();
});

it('rate limits failed authentication attempts per IP', function (): void {
    config()->set('ai-kit.api_keys.throttle.auth_failures', 2);

    $this->postJson('/api/ai-kit/v1/search', ['query' => 'refunds'])->assertUnauthorized();
    $this->postJson('/api/ai-kit/v1/search', ['query' => 'refunds'])->assertUnauthorized();
    $this->postJson('/api/ai-kit/v1/search', ['query' => 'refunds'])->assertStatus(429);
});

it('does not reveal whether a token exists', function (): void {
    [$key, $token] = makeTestApiKey(['kb']);
    app(ApiKeyService::class)->revoke($key);

    $revoked = $this->postJson('/api/ai-kit/v1/search', ['query' => 'refunds'], [
        'Authorization' => "Bearer {$token}",
    ])->json('message');

    $unknown = $this->postJson('/api/ai-kit/v1/search', ['query' => 'refunds'], [
        'Authorization' => 'Bearer aik_not-a-real-token',
    ])->json('message');

    expect($revoked)->toBe($unknown)
        ->and($revoked)->toBe('The API key is invalid, revoked, or expired.');
});

it('marks RAG responses as not cacheable', function (): void {
    seedCollection('kb');
    [, $token] = makeTestApiKey(['kb']);

    $this->postJson('/api/ai-kit/v1/search', ['query' => 'refunds'], [
        'Authorization' => "Bearer {$token}",
    ])->assertOk()->assertHeader('Cache-Control', 'no-store, private');
});

it('rate limits asks separately from search', function (): void {
    config()->set('ai-kit.api_keys.throttle.ask_max_attempts', 1);

    seedCollection('kb');
    [, $token] = makeTestApiKey(['kb']);
    RagAgent::fake(['Refunds take fourteen days.']);

    $headers = ['Authorization' => "Bearer {$token}"];

    $this->postJson('/api/ai-kit/v1/ask', ['message' => 'refund window?'], $headers)->assertOk();
    $this->postJson('/api/ai-kit/v1/ask', ['message' => 'refund window?'], $headers)->assertStatus(429);

    // The tighter bucket is ask-only; search keeps the general limit.
    $this->postJson('/api/ai-kit/v1/search', ['query' => 'refunds'], $headers)->assertOk();
});

it('refuses to rotate a revoked key', function (): void {
    [$key] = makeTestApiKey(['kb']);
    app(ApiKeyService::class)->revoke($key);

    expect(fn () => app(ApiKeyService::class)->rotate($key))
        ->toThrow(InvalidArgumentException::class, 'revoked');

    expect($key->fresh()->isRevoked())->toBeTrue();
});
