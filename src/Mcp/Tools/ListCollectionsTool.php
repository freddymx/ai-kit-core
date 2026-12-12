<?php

declare(strict_types=1);

namespace SolutionForest\AiKit\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Enums\Extension;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use SolutionForest\AiKit\Mcp\KnowledgeBaseSkills;
use SolutionForest\AiKit\Models\Collection;

/**
 * MCP tool: list the available knowledge bases + their stats.
 *
 * When the client supports the Skills extension, each entry also carries the
 * skill name and URI, so it can read the skill that documents that collection.
 */
final class ListCollectionsTool extends Tool
{
    public function name(): string
    {
        return 'list_collections';
    }

    public function description(): string
    {
        return 'List the available knowledge bases (collections), with document and '
            . 'chunk counts, so you can pick one to search or ask.';
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    public function handle(Request $request): Response
    {
        $withSkills = $request->clientSupportsExtension(Extension::Skills);

        $collections = KnowledgeBaseSkills::collections()
            ->map(function (Collection $collection) use ($withSkills): array {
                $entry = [
                    'slug' => $collection->slug,
                    'name' => $collection->name,
                    'description' => $collection->description,
                    'documents' => $collection->documents_count,
                    'chunks' => $collection->chunks_count,
                ];

                if ($withSkills) {
                    $entry['skill'] = [
                        'name' => KnowledgeBaseSkills::nameFor((string) $collection->slug),
                        'uri' => KnowledgeBaseSkills::uriFor((string) $collection->slug),
                    ];
                }

                return $entry;
            })
            ->values()
            ->all();

        return Response::json(['collections' => $collections]);
    }
}
