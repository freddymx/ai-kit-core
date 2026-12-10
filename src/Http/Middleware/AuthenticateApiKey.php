<?php

declare(strict_types=1);

namespace SolutionForest\AiKit\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use SolutionForest\AiKit\AiKit;
use SolutionForest\AiKit\Models\ApiKey;
use SolutionForest\AiKit\Services\ApiKeyService;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates an ai-kit API request with an API key.
 *
 * The token is read from "Authorization: Bearer <token>" or from the header
 * configured in ai-kit.api_keys.header (X-Api-Key by default). On success the
 * key is attached to the request as attribute "ai_kit_api_key" and, when it is
 * bound to a tenant (and tenancy is enabled), that tenant becomes active for
 * the duration of the request.
 */
final class AuthenticateApiKey
{
    /** Request attribute holding the resolved ApiKey. */
    public const ATTRIBUTE = 'ai_kit_api_key';

    public function __construct(private readonly ApiKeyService $keys)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $token = $this->token($request);

        if ($token === null) {
            return $this->unauthorized(sprintf(
                'An API key is required. Send it as "Authorization: Bearer <key>" or in the "%s" header.',
                $this->header(),
            ));
        }

        $key = $this->keys->find($token);

        if (! $key instanceof ApiKey) {
            return $this->unauthorized('The API key is invalid.');
        }

        if (! $key->isActive()) {
            return $this->unauthorized(sprintf('The API key is %s.', $key->status()));
        }

        $key->markUsed();
        $request->attributes->set(self::ATTRIBUTE, $key);

        return $this->withTenant($key, $next, $request);
    }

    /**
     * Run the request with the key's tenant active, always restoring the
     * previous tenant so long-lived workers (Octane) do not leak scope.
     */
    private function withTenant(ApiKey $key, Closure $next, Request $request): Response
    {
        $context = app(AiKit::class);
        $previous = $context->tenant();
        $scoped = $key->tenant_id !== null && $context->tenancyEnabled();

        if ($scoped) {
            $context->setTenant($key->tenant_id);
        }

        try {
            return $next($request);
        } finally {
            if ($scoped) {
                $context->setTenant($previous);
            }
        }
    }

    private function token(Request $request): ?string
    {
        $token = $request->bearerToken() ?? $request->header($this->header());

        if (! is_string($token)) {
            return null;
        }

        $token = trim($token);

        return $token === '' ? null : $token;
    }

    private function header(): string
    {
        return (string) config('ai-kit.api_keys.header', 'X-Api-Key');
    }

    private function unauthorized(string $message): JsonResponse
    {
        return response()
            ->json(['message' => $message], 401)
            ->header('WWW-Authenticate', 'Bearer');
    }
}
