<?php

declare(strict_types=1);

namespace SolutionForest\AiKit\Http\Concerns;

/**
 * Minimal Server-Sent Events writer shared by the chat endpoints.
 */
trait StreamsServerSentEvents
{
    /**
     * @param  array<string, mixed>  $data
     */
    private function sse(string $event, array $data): void
    {
        echo "event: {$event}\n";
        echo 'data: ' . json_encode($data, JSON_THROW_ON_ERROR) . "\n\n";

        if (function_exists('ob_flush')) {
            @ob_flush();
        }

        flush();
    }
}
