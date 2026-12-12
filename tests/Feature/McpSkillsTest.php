<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Mcp\Enums\Extension;
use Laravel\Mcp\Enums\MetaKey;
use Laravel\Mcp\Request as McpRequest;
use Laravel\Mcp\Server\Contracts\Transport;
use SolutionForest\AiKit\AiKit;
use SolutionForest\AiKit\Mcp\AiKitServer;
use SolutionForest\AiKit\Mcp\KnowledgeBaseSkills;
use SolutionForest\AiKit\Mcp\Tools\ListCollectionsTool;
use SolutionForest\AiKit\Models\Collection;

uses(RefreshDatabase::class);

/**
 * @param  list<Laravel\Mcp\Server\Skill>  $skills
 * @return list<string>
 */
function skillNames(array $skills): array
{
    return array_map(fn ($skill): string => $skill->toArray()['frontmatter']['name'], $skills);
}

it('builds one skill per knowledge base', function (): void {
    Collection::create(['name' => 'FAQ', 'slug' => 'faq']);
    Collection::create(['name' => 'Handbook', 'slug' => 'handbook']);

    expect(skillNames(KnowledgeBaseSkills::skills()))->toBe(['kb-faq', 'kb-handbook']);
});

it('exposes the skill uri and the knowledge base details', function (): void {
    Collection::create(['name' => 'Handbook', 'slug' => 'handbook', 'description' => 'Company policies.']);

    $skill = KnowledgeBaseSkills::skills()[0];

    expect($skill->toArray()['uri'])->toBe('skill://kb-handbook/SKILL.md')
        ->and($skill->toArray()['frontmatter']['description'])->toBe('Company policies.')
        ->and($skill->read('SKILL.md'))->toContain('collection: "handbook"');
});

it('normalizes collection slugs into valid skill names', function (): void {
    expect(KnowledgeBaseSkills::nameFor('Some Slug!'))->toBe('kb-some-slug')
        ->and(KnowledgeBaseSkills::nameFor(''))->toBe('kb-collection')
        ->and(KnowledgeBaseSkills::nameFor(str_repeat('a', 100)))->toHaveLength(64);
});

it('lists only the pinned collection', function (): void {
    config()->set('ai-kit.mcp.default_collection', 'handbook');

    Collection::create(['name' => 'FAQ', 'slug' => 'faq']);
    Collection::create(['name' => 'Handbook', 'slug' => 'handbook']);

    expect(KnowledgeBaseSkills::skills())->toHaveCount(1)
        ->and(skillNames(KnowledgeBaseSkills::skills()))->toBe(['kb-handbook']);
});

it('does not expose skills across tenants', function (): void {
    config()->set('ai-kit.tenancy.enabled', true);

    app(AiKit::class)->setTenant('acme');
    Collection::create(['name' => 'Acme', 'slug' => 'acme']);
    app(AiKit::class)->setTenant(null);

    expect(KnowledgeBaseSkills::skills())->toBe([]);
});

it('scopes skills to the active tenant', function (): void {
    config()->set('ai-kit.tenancy.enabled', true);

    app(AiKit::class)->setTenant('acme');
    Collection::create(['name' => 'Acme', 'slug' => 'acme']);
    app(AiKit::class)->setTenant('globex');
    Collection::create(['name' => 'Globex', 'slug' => 'globex']);

    $names = skillNames(KnowledgeBaseSkills::skills());

    app(AiKit::class)->setTenant(null);

    expect($names)->toBe(['kb-globex']);
});

it('registers the skills on the MCP server', function (): void {
    Collection::create(['name' => 'Handbook', 'slug' => 'handbook']);

    $server = new AiKitServer($this->createMock(Transport::class));

    $boot = new ReflectionMethod($server, 'boot');
    $boot->setAccessible(true);
    $boot->invoke($server);

    $skills = (new ReflectionProperty($server, 'skills'))->getValue($server);

    expect($skills)->toHaveCount(1);
});

it('advertises the skill only to clients that support the skills extension', function (): void {
    Collection::create(['name' => 'Handbook', 'slug' => 'handbook']);

    $plain = json_decode((string) (new ListCollectionsTool())->handle(new McpRequest([]))->content(), true);

    expect($plain['collections'][0])->not->toHaveKey('skill');

    $supported = json_decode((string) (new ListCollectionsTool())->handle(new McpRequest([], [
        MetaKey::CLIENT_CAPABILITIES->value => [
            'extensions' => [Extension::Skills->value => []],
        ],
    ]))->content(), true);

    expect($supported['collections'][0]['skill'])->toBe([
        'name' => 'kb-handbook',
        'uri' => 'skill://kb-handbook/SKILL.md',
    ]);
});

it('does not list collections across tenants', function (): void {
    config()->set('ai-kit.tenancy.enabled', true);

    app(AiKit::class)->setTenant('acme');
    Collection::create(['name' => 'Acme', 'slug' => 'acme']);
    app(AiKit::class)->setTenant(null);

    $payload = json_decode((string) (new ListCollectionsTool())->handle(new McpRequest([]))->content(), true);

    expect($payload['collections'])->toBe([]);
});
