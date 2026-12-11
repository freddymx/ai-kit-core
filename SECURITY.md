# Security

## Reporting a vulnerability

Please report vulnerabilities privately through GitHub's
[security advisories](https://github.com/freddymx/ai-kit-core/security/advisories/new)
instead of opening a public issue. Include the affected version, the surface
(CLI, HTTP API, MCP, Filament) and a reproduction. We will acknowledge the
report and coordinate a fix and disclosure date.

## The key-authenticated RAG API

When `features.api` is enabled, ai-kit exposes `{api.prefix}/v1` (`ask`,
`ask/stream`, `search`). Its model is:

- **Opaque tokens.** A key is `aik_` + 48 random alphanumeric characters. Only
  `sha256(token)` is stored, in `ai_kit_api_keys.key_hash` (unique, indexed).
  The plaintext is returned once by `ApiKeyService::create()`/`rotate()` and
  cannot be recovered. Tokens are high-entropy, so an unsalted hash is
  appropriate for lookup.
- **Collection scope.** A key may be restricted to a set of collection slugs.
  Requests for a collection outside the set are rejected with `403`;
  unrestricted keys fall back to `default_collection`. The retrieval tool is
  constructed with the resolved collection and its schema only accepts a
  `query`, so **prompt injection cannot switch collections**.
- **Tenant scope.** With `tenancy.enabled`, the key's `tenant_id` becomes the
  active tenant for the request (restored afterwards, safe for workers) and
  every collection/chunk query is scoped to it.
- **Statelessness.** The v1 surface does not persist conversations, so a key
  cannot read another client's history through the API.
- **Rate limiting.** Authenticated requests are throttled per key id
  (`api_keys.throttle`, 60 requests/minute by default). Failed
  authentications are counted per client IP and return `429` after
  `auth_failures` (30) in `auth_decay_minutes` (1), so unauthenticated traffic
  cannot force an unbounded stream of key lookups.
- **Revocation.** `revoke` sets `revoked_at`; `rotate` issues a new token and
  reactivates a revoked key. Deleting a key removes the audit trail, so prefer
  revoking.

`ApiKeyService` and `ai-kit:key` never log a token; only `new`/`rotate` print it
once to standard output.

## Hardening checklist for deployers

- **Keep dependencies patched.** The packages are libraries: your application's
  `composer.lock` decides the versions of `laravel/framework`, `symfony/*`,
  `guzzlehttp/guzzle`, `nesbot/carbon`, `smalot/pdfparser` and
  `league/commonmark`. Run `composer update` and `composer audit` regularly.
- **Protect the panel.** Anyone who can open *AI Kit → API Keys* can mint a key
  for the knowledge bases they can see. Gate the panel and the resources with
  your own policies/roles.
- **Do not create global keys with tenancy enabled.** A key with `tenant_id =
  null` while tenancy is on operates without a tenant scope, so it can resolve
  collections across tenants. Pass `--tenant` (CLI) or create the key from a
  panel request with an active tenant.
- **URL ingestion is SSRF-capable.** `POST /collections/{slug}/documents` with
  `url` (and the panel's *Add from URL*) fetches arbitrary http(s) URLs from the
  server, including internal addresses. Do not expose that endpoint to
  untrusted clients; restrict egress at the network level if it is reachable.
- **The JSON API's conversation endpoints are user-scoped by default.**
  `GET /conversations` and `/conversations/{id}` only return the authenticated
  user's own threads (404 for anyone else's id). Setting
  `AI_KIT_CONVERSATIONS_SCOPE=all` restores the whole-log view — only do that
  behind a trusted operator guard.
- **MCP.** The HTTP transport is guarded by your configured middleware
  (`ai-kit.mcp.web_middleware`). Set `ai-kit.mcp.default_collection` to pin the
  knowledge base; otherwise clients may name any collection.
- **Settings.** Provider keys edited in the Filament settings page are stored
  encrypted with `APP_KEY` and masked by `AiProviderResolver::effective()`.
  Rotating `APP_KEY` makes stored keys unreadable (re-enter them).

## Supported versions

Security fixes land on the latest `0.5.x` line and are released as patch
versions. Version `0.5.0` pinned `smalot/pdfparser` and `league/commonmark`
below their advisory fixes and allowed Filament `< 5.12.1`; `0.5.1` raised those
floors. `0.5.2` scopes the JSON API conversations to the authenticated user,
fails closed on keys without a tenant when tenancy is enabled, and rate limits
failed key authentication per IP.
