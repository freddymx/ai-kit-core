<?php

declare(strict_types=1);

namespace SolutionForest\AiKit\Mcp;

use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Laravel\Mcp\Server\Skill;
use SolutionForest\AiKit\AiKit;
use SolutionForest\AiKit\Models\Collection;
use Throwable;

/**
 * Builds one MCP skill per knowledge base (collection), so clients that support
 * the Skills extension can discover what each collection covers and how to
 * query it.
 *
 * Safety:
 *  - with tenancy enabled and no active tenant, no skill is exposed (a global
 *    list would leak other tenants' knowledge bases);
 *  - when `ai-kit.mcp.default_collection` is set (the MCP "pin"), only that
 *    collection is listed, matching what the tools will actually query;
 *  - a missing table or database error degrades to "no skills", never a boot
 *    failure.
 */
final class KnowledgeBaseSkills
{
    /** Skill names must be <= 64 chars of lowercase letters, digits and dashes. */
    private const NAME_PREFIX = 'kb-';

    private const NAME_MAX = 64;

    /**
     * @return list<Skill>
     */
    public static function skills(): array
    {
        try {
            $skills = [];

            foreach (self::collections() as $collection) {
                $name = self::nameFor((string) $collection->slug);

                // De-duplicate normalized names (e.g. an empty slug).
                $skills[$name] ??= self::make($collection);
            }

            return array_values($skills);
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Collections visible to this MCP server, with the counts the list tool
     * shows. Applies the tenancy guard and the collection pin.
     *
     * @return EloquentCollection<int, Collection>
     */
    public static function collections(): EloquentCollection
    {
        $context = app(AiKit::class);

        if ($context->tenancyEnabled() && ! $context->hasTenant()) {
            return new EloquentCollection();
        }

        $query = Collection::query()
            ->withCount(['documents', 'chunks'])
            ->orderBy('name');

        $pinned = config('ai-kit.mcp.default_collection');

        if (is_string($pinned) && $pinned !== '') {
            $query->where('slug', $pinned);
        }

        return $query->get();
    }

    public static function nameFor(string $slug): string
    {
        $slug = preg_replace('/[^a-z0-9]+/', '-', strtolower($slug)) ?? '';
        $slug = trim($slug, '-');

        if ($slug === '') {
            $slug = 'collection';
        }

        return rtrim(substr(self::NAME_PREFIX . $slug, 0, self::NAME_MAX), '-');
    }

    public static function uriFor(string $slug): string
    {
        return 'skill://' . rawurlencode(self::nameFor($slug)) . '/SKILL.md';
    }

    private static function make(Collection $collection): Skill
    {
        $slug = (string) $collection->slug;
        $name = self::nameFor($slug);
        $title = trim((string) $collection->name) ?: $slug;

        $description = trim((string) ($collection->description ?? ''));

        if ($description === '') {
            $description = "Knowledge base \"{$title}\" ({$slug}).";
        }

        $description = mb_substr($description, 0, 1024);
        $documents = (int) ($collection->documents_count ?? 0);

        $instructions = <<<MARKDOWN
        # Knowledge base: {$title} (`{$slug}`)

        {$description}

        Use `search_knowledge_base` for raw passages and `ask_knowledge_base` for
        a written answer with citations. Always pass `collection: "{$slug}"`.

        The collection currently indexes {$documents} document(s).
        MARKDOWN;

        return Skill::make($name, $description, $instructions);
    }
}
