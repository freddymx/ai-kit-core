<?php

declare(strict_types=1);

namespace SolutionForest\AiKit\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Ai\Streaming\Events\TextDelta;
use Symfony\Component\HttpFoundation\StreamedResponse;
use SolutionForest\AiKit\AiKit;
use SolutionForest\AiKit\Contracts\Retriever;
use SolutionForest\AiKit\Data\RetrievalOptions;
use SolutionForest\AiKit\Http\Concerns\StreamsServerSentEvents;
use SolutionForest\AiKit\Http\Middleware\AuthenticateApiKey;
use SolutionForest\AiKit\Models\ApiKey;
use SolutionForest\AiKit\Services\ChatService;
use Throwable;

/**
 * Key-authenticated RAG API (POST {prefix}/v1/ask|search|ask/stream).
 *
 * Every request names — or inherits — a knowledge base, and the authenticated
 * key must be allowed to use it. Keys without an explicit collection list can
 * query any collection; keys with one can only query those.
 */
final class ApiKeyController
{
    use StreamsServerSentEvents;

    public function __construct(private readonly ChatService $chat)
    {
    }

    /**
     * POST /v1/ask — grounded answer + citations.
     */
    public function ask(Request $request): JsonResponse
    {
        $data = $this->validateAsk($request);
        $collection = $this->collection($request, $data['collection'] ?? null);

        $result = $this->chat->ask($data['message'], $collection);

        return response()->json([
            'collection' => $collection,
            ...$result->toArray(),
        ])->header('Cache-Control', 'no-store, private');
    }

    /**
     * POST /v1/search — raw retrieval, no LLM.
     */
    public function search(Request $request): JsonResponse
    {
        $data = $request->validate([
            'query' => ['required', 'string', 'max:8000'],
            'collection' => ['nullable', 'string', 'max:255'],
            'top' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $collection = $this->collection($request, $data['collection'] ?? null);

        $options = RetrievalOptions::fromConfig($collection)
            ->withTenant(app(AiKit::class)->tenant());

        if (isset($data['top'])) {
            $options = $options->withTopK((int) $data['top']);
        }

        $results = app(Retriever::class)->search($data['query'], $options);

        return response()->json([
            'collection' => $collection,
            'results' => $results->map(fn ($chunk): array => $chunk->toArray())->values()->all(),
        ])->header('Cache-Control', 'no-store, private');
    }

    /**
     * POST /v1/ask/stream — Server-Sent Events (token-by-token).
     */
    public function stream(Request $request): StreamedResponse
    {
        $data = $this->validateAsk($request);
        $collection = $this->collection($request, $data['collection'] ?? null);

        return response()->stream(function () use ($data, $collection): void {
            $full = '';

            try {
                foreach ($this->chat->stream($data['message'], $collection) as $event) {
                    if ($event instanceof TextDelta) {
                        $full .= $event->delta;
                        $this->sse('delta', ['delta' => $event->delta]);
                    }
                }
            } catch (Throwable $error) {
                report($error);
                $this->sse('error', ['message' => 'Generation failed.']);
            }

            $this->sse('done', ['content' => $full, 'collection' => $collection]);
        }, 200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-store, no-transform',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validateAsk(Request $request): array
    {
        return $request->validate([
            'message' => ['required', 'string', 'max:8000'],
            'collection' => ['nullable', 'string', 'max:255'],
        ]);
    }

    /**
     * Resolve the knowledge base for this request and enforce the key's scope.
     *
     * - Explicit collection → must be allowed by the key.
     * - Omitted + exactly one allowed → that one.
     * - Omitted + several allowed → 422 (ambiguous; the client must choose).
     * - Omitted + unrestricted → the configured default collection.
     */
    private function collection(Request $request, ?string $requested): string
    {
        $key = $request->attributes->get(AuthenticateApiKey::ATTRIBUTE);

        abort_unless($key instanceof ApiKey, 500, 'The API key context is missing.');

        if ($requested !== null && $requested !== '') {
            abort_unless(
                $key->allowsCollection($requested),
                403,
                "This API key is not allowed to use the [{$requested}] collection.",
            );

            return $requested;
        }

        $allowed = $key->allowedCollections();

        if (count($allowed) === 1) {
            return $allowed[0];
        }

        abort_if(
            $allowed !== [],
            422,
            'This API key can access several collections; send one of: ' . implode(', ', $allowed) . '.',
        );

        return (string) config('ai-kit.default_collection', 'default');
    }
}
