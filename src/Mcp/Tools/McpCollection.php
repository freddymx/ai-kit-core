<?php

declare(strict_types=1);

namespace SolutionForest\AiKit\Mcp\Tools;

/**
 * Resolves the collection an MCP tool should act on.
 *
 * A configured `ai-kit.mcp.default_collection` is a **pin**, not a default: it
 * always wins, so a client cannot widen the scope of the MCP server. Without a
 * pin the explicit argument is honoured, falling back to the global default.
 */
final class McpCollection
{
    public static function resolve(mixed $collection): string
    {
        $pinned = config('ai-kit.mcp.default_collection');

        if (is_string($pinned) && $pinned !== '') {
            return $pinned;
        }

        if (is_string($collection) && $collection !== '') {
            return $collection;
        }

        return (string) config('ai-kit.default_collection', 'default');
    }
}
