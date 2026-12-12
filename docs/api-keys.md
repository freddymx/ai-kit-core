# API keys and the RAG HTTP API

`ai-kit-core` exposes an optional, **key-authenticated** HTTP surface for RAG
queries under `{api.prefix}/v1`. External clients (a website, a bot, a partner
integration) can ask questions or run raw retrieval against a chosen knowledge
base without a user account.

This guide covers enabling it, creating and scoping keys, the request/response
contract, error semantics, rate limits, tenancy, and the security model. The
sanctum-guarded JSON API (`/chat`, `/collections`, …) and the Filament panel are
separate surfaces; see the end of this document for how they are scoped.

## Requirements

- PHP 8.5, Laravel 12 or 13 (`illuminate/* ^12.0|^13.0`).
- `freddymx/ai-kit-core:^0.5` with migrations run (the `ai_kit_api_keys` table).
- The provider and embeddings configured as usual (`config/ai-kit.php`).

## Enable the API

```bash
composer require freddymx/ai-kit-core:^0.5
php artisan migrate
```

```dotenv
AI_KIT_API=true
```

- `features.api` publishes both the sanctum-guarded JSON API (`/api/ai-kit/...`)
  and the key-authenticated v1 surface (`/api/ai-kit/v1/...`).
- The routes use the standard `api` middleware group, so your application must
  keep it (Laravel ships it by default).
- If you cache config in production, run `php artisan config:clear` (or rebuild
  the cache) after changing any `AI_KIT_*` variable.

With `AI_KIT_API=false` the whole surface disappears; existing keys stay in the
database until you enable it again.

## Configuration

All values live in `config/ai-kit.php` and have an environment override.

### API surface

| Config | Env | Default | Notes |
|---|---|---|---|
| `features.api` | `AI_KIT_API` | `false` | Enables the JSON API and the v1 key surface |
| `api.prefix` | `AI_KIT_API_PREFIX` | `api/ai-kit` | v1 lives at `{prefix}/v1` |
| `api.middleware` | — | `['api', 'auth:sanctum']` | Guard for the non-v1 JSON API only |
| `api.conversations_scope` | `AI_KIT_CONVERSATIONS_SCOPE` | `user` | `user` = own conversations/usage; `all` = global (trusted guard) |

### Keys and limits

| Config | Env | Default | Notes |
|---|---|---|---|
| `api_keys.prefix` | `AI_KIT_API_KEY_PREFIX` | `aik_` | Prepended to generated tokens; the panel shows the first 12 characters as the key prefix |
| `api_keys.header` | `AI_KIT_API_KEY_HEADER` | `X-Api-Key` | Alternative to `Authorization: Bearer` |
| `api_keys.touch_interval` | `AI_KIT_API_KEY_TOUCH_INTERVAL` | `60` | Min seconds between `last_used_at` writes |
| `api_keys.throttle.max_attempts` | `AI_KIT_API_KEY_MAX_ATTEMPTS` | `60` | Requests per window per key (all v1 routes) |
| `api_keys.throttle.decay_minutes` | `AI_KIT_API_KEY_DECAY_MINUTES` | `1` | Window length |
| `api_keys.throttle.ask_max_attempts` | `AI_KIT_API_KEY_ASK_MAX_ATTEMPTS` | `10` | Extra per-key bucket for `ask`/`ask/stream`; `0` disables it |
| `api_keys.throttle.ask_decay_minutes` | `AI_KIT_API_KEY_ASK_DECAY_MINUTES` | `1` | Ask window length |
| `api_keys.throttle.auth_failures` | `AI_KIT_API_KEY_AUTH_FAILURES` | `30` | Failed auth attempts per IP before `429`; `0` disables |
| `api_keys.throttle.auth_decay_minutes` | `AI_KIT_API_KEY_AUTH_DECAY_MINUTES` | `1` | Failed-auth window |

### Related (not part of v1)

| Config | Env | Default | Notes |
|---|---|---|---|
| `ingestion.url.allow_private` | `AI_KIT_URL_ALLOW_PRIVATE` | `false` | Allow URL ingestion of private/loopback hosts |
| `ingestion.url.max_redirects` | `AI_KIT_URL_MAX_REDIRECTS` | `3` | Redirect hops, each one re-validated |
| `ingestion.url.max_bytes` | `AI_KIT_URL_MAX_BYTES` | `10000000` | Reject larger URL responses (after download) |
| `mcp.default_collection` | `AI_KIT_MCP_COLLECTION` | `null` | When set, **pins** MCP tools to that collection |

## Managing keys

A key is `aik_` + 48 random alphanumeric characters. Only the SHA-256 hash is
stored, so the plaintext is shown **once** — when it is created or rotated — and
cannot be recovered.

### CLI

```bash
php artisan ai-kit:key list [--json]

# --collection repeats; omit it to allow every knowledge base.
php artisan ai-kit:key new "Acme website" --collection=handbook --collection=faq --expires=90
php artisan ai-kit:key new "Internal bot" --tenant=acme --expires=2027-06-30

php artisan ai-kit:key show 3 [--json]
php artisan ai-kit:key rotate 3
php artisan ai-kit:key revoke 3
php artisan ai-kit:key delete 3
```

- `--expires` accepts a number of days (`90`) or a date (`2027-06-30`). A past
  date or `0` is rejected.
- Mutating commands ask for confirmation; add `--no-interaction` for scripts.
- `rotate` refuses revoked keys (create a new key instead).
- `--json` prints a machine-readable payload; `new`/`rotate` include the token.

### Filament panel

With `freddymx/ai-kit-filament:^0.5` and `AI_KIT_API=true`, the panel shows
**AI Kit → API Keys**. The form has a name, an *Allow every knowledge base*
toggle (off = pick specific collections) and an optional expiry. The token is
shown once in a persistent notification. Rotate is offered on active keys;
Delete only on revoked keys, so the revocation stays in the history.

Key management can be restricted with an optional gate:

```php
// AuthServiceProvider::boot()
Gate::define('manage-ai-kit-api-keys', fn (User $user): bool => $user->isAdmin());
```

Without the gate, panel access is the boundary (consistent with the other
resources). Model policies for `SolutionForest\AiKit\Models\ApiKey` keep working
on top.

## Calling the API

Send the token as `Authorization: Bearer <token>` or in `X-Api-Key`. Requests
are JSON.

### Ask

```bash
curl -X POST https://your-app.test/api/ai-kit/v1/ask \
  -H "Authorization: Bearer aik_xxx" \
  -H "Content-Type: application/json" \
  -d '{"message":"What is the refund window?","collection":"handbook"}'
```

```json
{
  "collection": "handbook",
  "answer": "Refunds are issued within fourteen days. (source: Refunds)",
  "citations": [
    {
      "document_id": 1,
      "document_title": "Refunds",
      "chunk_index": 0,
      "score": 0.8712,
      "chunk_id": 12,
      "content": "Refunds are issued to the original payment method…"
    }
  ],
  "conversation_id": null,
  "usage": { "in": 1230, "out": 84, "total": 1314 }
}
```

`conversation_id` is always `null`: the v1 surface is stateless and does not
persist conversations. `usage` is the token usage reported by the provider.

### Search (no LLM)

```bash
curl -X POST https://your-app.test/api/ai-kit/v1/search \
  -H "X-Api-Key: aik_xxx" \
  -H "Content-Type: application/json" \
  -d '{"query":"refunds","top":5}'
```

```json
{
  "collection": "handbook",
  "results": [
    {
      "document_id": 1,
      "document_title": "Refunds",
      "chunk_index": 0,
      "score": 0.8712,
      "chunk_id": 12,
      "content": "Refunds are issued to the original payment method…"
    }
  ]
}
```

`top` is optional (1–50). `search` does not call an LLM, so it is much cheaper
than `ask`.

### Stream (SSE)

```bash
curl -N -X POST https://your-app.test/api/ai-kit/v1/ask/stream \
  -H "Authorization: Bearer aik_xxx" \
  -H "Content-Type: application/json" \
  -d '{"message":"What is the refund window?","collection":"handbook"}'
```

```
event: delta
data: {"delta":"Refunds"}

event: done
data: {"content":"Refunds are issued within fourteen days…","collection":"handbook"}
```

If generation fails mid-stream the server emits `event: error` with a generic
message and then `done`. The same per-key and ask rate limits apply.

### Errors

| Status | When | Body |
|---|---|---|
| `401` | Missing token, or unknown/revoked/expired key (one uniform message) | `{"message": "The API key is invalid, revoked, or expired."}` |
| `403` | The key cannot use the requested collection, or the key has no tenant while tenancy is enabled | `{"message": "…"}` |
| `422` | Invalid payload, or the key allows several collections and the request omits `collection` | `{"message": "…", "errors": {…}}` |
| `429` | Per-key window exceeded, the ask bucket, or too many failed auth attempts from the IP | `{"message": "…"}` + `Retry-After` |
| `500` | The LLM/provider failed during a non-streamed `ask` | Laravel's JSON error |

A search against a collection that does not exist is **not** an error: it
returns `200` with an empty `results` array.

## Collection scoping

A key either allows every knowledge base (`collections = null`) or a list of
slugs. The controller resolves the effective collection like this:

| Request | Key scope | Result |
|---|---|---|
| `collection: "faq"` | contains `faq` | Use `faq` |
| `collection: "faq"` | does not contain `faq` | `403` |
| omitted | exactly one allowed | Use that one |
| omitted | several allowed | `422` — the client must choose |
| omitted | unrestricted | `config('ai-kit.default_collection')` |

The retrieval tool is constructed with the resolved collection and its schema
only accepts a `query`, so a prompt injection cannot pivot to another
collection.

## Tenancy

With `ai-kit.tenancy.enabled`, a key **must** belong to a tenant:

- creating a key without an active tenant and without `--tenant` throws;
- a key stored with `tenant_id = null` is rejected with `403` while tenancy is
  enabled (it would otherwise resolve collections across tenants).

The key's tenant becomes the active tenant for the request and is restored
afterwards (`finally`), so long-lived workers do not leak scope. Create keys
with `--tenant=acme` (CLI) or from a panel request with an active tenant.

## Rate limits

Three independent buckets:

1. **Per key** (`max_attempts`, 60/min): every v1 request.
2. **Per key, ask only** (`ask_max_attempts`, 10/min): `ask` and `ask/stream`
   consume this in addition to bucket 1, because each answer spends LLM tokens.
   Set it to `0` to disable the extra bucket.
3. **Per IP, failures only** (`auth_failures`, 30/min): only failed
   authentications, so brute force and lookup floods are bounded without
   affecting legitimate clients behind a NAT.

Limits use the application's cache store. With `file` or `array` and multiple
servers, each node counts separately; use a shared store (Redis, database) for
a cluster-wide limit.

## Security model

- **Hash only.** `sha256(token)` in `ai_kit_api_keys.key_hash` (unique), hidden
  from serialization and excluded from mass assignment. Tokens are high-entropy,
  so an unsalted hash is appropriate for lookup.
- **Scope in the database.** Collection and tenant scope are enforced
  server-side; nothing in the request can widen them.
- **Stateless.** No conversation is persisted by v1, so a key cannot read
  another client's history.
- **Cache headers.** RAG (JSON) and conversation responses are sent with
  `Cache-Control: no-store, private`; the SSE stream uses `no-store,
  no-transform`.
- **Panel.** Key management can be gated (`manage-ai-kit-api-keys`); tokens are
  displayed once and never re-read.
- **URL ingestion.** Separate from v1, but reachable from the panel and the
  sanctum API: only http(s), private/loopback/link-local/reserved targets are
  rejected, redirects are re-validated per hop, and bodies over
  `AI_KIT_URL_MAX_BYTES` are rejected. See `SECURITY.md` for the residual risks.

## Related surfaces

### Sanctum JSON API

`config('ai-kit.api.middleware')` defaults to `['api', 'auth:sanctum']` and
guards `/chat`, `/search`, `/collections`, `/documents`, `/conversations` and
`/usage`.

- `GET /conversations` and `/usage` are **user-scoped** by default (own threads
  and token totals; `404` for someone else's conversation). Set
  `AI_KIT_CONVERSATIONS_SCOPE=all` only behind an operator-only guard.
- URL ingestion (`POST /collections/{slug}/documents` with `url`) is SSRF-guarded
  as described above.

### MCP

Requires `laravel/mcp:^1.4` and `AI_KIT_MCP=true`. The server exposes
`search_knowledge_base`, `ask_knowledge_base`, `list_collections` and
`ingest_url`, plus **one skill per knowledge base** (`skill://kb-{slug}/SKILL.md`)
through the Skills extension, so clients can discover each collection and how to
query it. Skills and `list_collections` are tenant-aware: with tenancy enabled
and no active tenant nothing is listed, and `AI_KIT_MCP_COLLECTION` pins both the
tools and the skill list. `list_collections` only adds the skill URIs for clients
that declare the extension (`clientSupportsExtension`).

Without a pin, clients may name any collection, so do not expose the HTTP
transport to untrusted users.

## Integration checklist

```bash
# 1. Install / upgrade
composer require freddymx/ai-kit-core:^0.5
# Optional panel:
composer require freddymx/ai-kit-filament:^0.5

# 2. Schema
php artisan migrate

# 3. Enable (in .env), then rebuild config cache if you use it
#    AI_KIT_API=true
php artisan config:clear

# 4. Create the first key (copy the token now)
php artisan ai-kit:key new "First client" --collection=handbook

# 5. Smoke test
curl -X POST https://your-app.test/api/ai-kit/v1/search \
  -H "Authorization: Bearer <token>" -H "Content-Type: application/json" \
  -d '{"query":"hello"}'
```

- [ ] `AI_KIT_API=true` and the `api` middleware group exists.
- [ ] Migrations ran (`ai_kit_api_keys`).
- [ ] A key exists with the intended collection scope (and tenant, if enabled).
- [ ] The token is stored in the client's secret manager, not in a repo.
- [ ] Rate limits match your cost tolerance (`AI_KIT_API_KEY_ASK_MAX_ATTEMPTS`).
- [ ] `/conversations` and `/usage` are only reachable by trusted guards.
- [ ] Panel access or the `manage-ai-kit-api-keys` gate is configured.
- [ ] If you ingest URLs, internal hosts are allowed explicitly or not at all.

## Troubleshooting

| Symptom | Likely cause |
|---|---|
| `404` on `/v1/...` | `AI_KIT_API` is false, or the config cache is stale |
| `401` with a key that worked | Revoked/expired key, wrong header, or trailing characters |
| `403` mentioning the tenant | Tenancy enabled and the key has `tenant_id = null` |
| `422` "can access several collections" | Send `collection` explicitly |
| `429` sooner than expected | Ask bucket (10/min) or failed-auth bucket |
| Empty `results` | Collection empty/not indexed, or `min_score` too high |
| Token lost | It cannot be recovered; `ai-kit:key rotate <id>` |

## Rolling back

| Want | Set |
|---|---|
| Disable the whole surface | `AI_KIT_API=false` |
| Old global conversations/usage view | `AI_KIT_CONVERSATIONS_SCOPE=all` (trusted guard only) |
| No extra ask bucket | `AI_KIT_API_KEY_ASK_MAX_ATTEMPTS=0` |
| Ingest internal hosts again | `AI_KIT_URL_ALLOW_PRIVATE=true` |
| Let MCP clients choose collections | Unset `AI_KIT_MCP_COLLECTION` |
