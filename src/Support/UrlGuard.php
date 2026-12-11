<?php

declare(strict_types=1);

namespace SolutionForest\AiKit\Support;

use RuntimeException;

/**
 * Guards outbound URL fetches against SSRF.
 *
 * Only http/https is allowed, and (unless explicitly relaxed) the host's
 * resolved addresses must be public: loopback, private, link-local and reserved
 * ranges are rejected. Redirects are followed by the caller one hop at a time
 * and every hop is re-validated here.
 *
 * Residual risk: DNS rebinding between this check and the actual request. Pin
 * the resolved address in the HTTP client if that matters for your deployment.
 */
final class UrlGuard
{
    public function __construct(
        private readonly bool $allowPrivate = false,
        private readonly int $maxRedirects = 3,
        private readonly int $maxBytes = 10_000_000,
    ) {
    }

    public static function fromConfig(): self
    {
        return new self(
            (bool) config('ai-kit.ingestion.url.allow_private', false),
            (int) config('ai-kit.ingestion.url.max_redirects', 3),
            (int) config('ai-kit.ingestion.url.max_bytes', 10_000_000),
        );
    }

    public function maxRedirects(): int
    {
        return max(0, $this->maxRedirects);
    }

    public function maxBytes(): int
    {
        return max(1, $this->maxBytes);
    }

    /**
     * @throws RuntimeException when the URL is not http(s), cannot be resolved,
     *                          or resolves to a non-public address.
     */
    public function assertAllowed(string $url): void
    {
        $parts = parse_url($url);

        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            throw new RuntimeException('The URL is not valid.');
        }

        if (! in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
            throw new RuntimeException('Only http and https URLs can be ingested.');
        }

        if ($this->allowPrivate) {
            return;
        }

        $host = trim($parts['host'], '[]');

        foreach ($this->resolve($host) as $ip) {
            if (! $this->isPublic($ip)) {
                throw new RuntimeException("The URL resolves to a private or reserved address [{$host}].");
            }
        }
    }

    /**
     * @return list<string>
     */
    private function resolve(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }

        $ips = gethostbynamel($host) ?: [];

        // gethostbynamel is IPv4-only; add AAAA records when available. Any
        // failure here just leaves the IPv4 list.
        foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $record) {
            if (isset($record['ipv6']) && is_string($record['ipv6'])) {
                $ips[] = $record['ipv6'];
            }
        }

        if ($ips === []) {
            throw new RuntimeException("The URL host [{$host}] could not be resolved.");
        }

        return array_values(array_unique($ips));
    }

    private function isPublic(string $ip): bool
    {
        return filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE,
        ) !== false;
    }
}
