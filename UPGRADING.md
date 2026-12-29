# Upgrading

The ai-kit suite is released as independent packages on the `0.6.x` line:

| Package | Current | Requires |
|---|---|---|
| `freddymx/ai-kit-core` | `0.7.0` | PHP 8.5, Laravel 12/13 |
| `freddymx/ai-kit-ui-livewire` | `0.7.0` | `ai-kit-core:^0.7` |
| `freddymx/ai-kit-filament` | `0.7.0` | `ai-kit-core:^0.7`, `ai-kit-ui-livewire:^0.7`, Filament `^5.12.1` |

In 0.x the caret treats a minor as breaking, so all three stay on `^0.7`.
Patch releases are independent.

```bash
composer require freddymx/ai-kit-core:^0.7 freddymx/ai-kit-ui-livewire:^0.7 freddymx/ai-kit-filament:^0.7
php artisan migrate
php artisan config:clear        # if you cache config
composer audit
```

## 0.7.0 — 2026-12-29 (core; ui-livewire and filament 0.7.0 are lockstep)

**Added**
- **Deterministic prompt guard** on every chat message (no LLM, no network):
  `PromptGuard` intercepts the input in `ChatService::ask()` and `stream()` —
  so the Livewire UI, CLI, HTTP API and MCP server are all protected — and scans
  for the most common deceptive signatures (OWASP LLM01/LLM07): instruction
  overrides, system-prompt extraction, role hijacks/jailbreaks, delimiter and
  role-tag spoofing, secret exfiltration, indirect/RAG injection and authority
  impersonation, in English and Spanish.
- Obfuscation normalization before matching: Unicode/zero-width characters,
  leetspeak, letter spacing, URL/Base64/hex decoding.
- Retrieved context is sanitized in both RAG modes before reaching the model:
  `ContextInjector` (inject mode) and `SearchKnowledgeBase` output (tool mode),
  plus neutralization of `<context>`/`</context>` wrapper escapes.
- New config key `ai-kit.guard.*`: `enabled`, `action` (`sanitize` default or
  `block`), `replacement` (`[filtered]` default), `refusal` and `extra_patterns`
  for custom PCRE rules. Env vars: `AI_KIT_GUARD_ENABLED`,
  `AI_KIT_GUARD_ACTION`, `AI_KIT_GUARD_REPLACEMENT`, `AI_KIT_GUARD_REFUSAL`.

**Changed**
- `ChatService` constructor now takes `PromptGuard` (bound in
  `AiKitServiceProvider`; no action needed unless you instantiate it manually).
- `ContextInjector` and `SearchKnowledgeBase` take `PromptGuard` and clean
  titles/passages before delivery.

**Action**
- `composer require ...:^0.7` (all three packages together).
- The guard is **enabled by default** in `sanitize` mode: offending sentences are
  replaced with `[filtered]` and the request continues. To refuse without calling
  the model, set `AI_KIT_GUARD_ACTION=block`. To disable entirely, set
  `AI_KIT_GUARD_ENABLED=false`.
- Review `AI_KIT_GUARD_EXTRA_PATTERNS` / `config('ai-kit.guard.extra_patterns')`
  if you want deployment-specific rules (pattern-based detection covers known
  signatures; unknown paraphrases can slip through).
- No migration required.

## 0.6.1 — 2026-12-12 (filament)

**Added**
- A **Kit versions** table on the AI Settings page (collapsed section) and at
  the bottom of the Analytics dashboard, listing the installed `ai-kit-core`,
  `ai-kit-ui-livewire` and `ai-kit-filament` versions plus PHP, Laravel and
  Filament, read from Composer's runtime API. Path installs show `dev-main`
  with the short commit.

**Action**
- None; `composer update` picks it up within `^0.6`.

## 0.6.0 — 2026-12-12 (core; ui-livewire and filament 0.6.0 are lockstep)

**Added**
- MCP **skills**: one skill per knowledge base (`skill://kb-{slug}/SKILL.md`),
  built from the database when the MCP server starts, via the Skills extension
  (`laravel/mcp ^1.4`). Clients that support it can discover what each
  collection covers and how to query it.
- `list_collections` includes the skill name/URI only for clients that declare
  the Skills extension (`clientSupportsExtension`).
- `laravel/mcp` floor raised to `^1.4` (dev + suggest).

**Changed**
- MCP skill and collection listing is tenant-aware: with tenancy enabled and no
  active tenant, no collection or skill is exposed (fail closed); a configured
  `AI_KIT_MCP_COLLECTION` pin limits both the tools and the skill list.

**Action**
- `composer require ...:^0.6` (all three packages together).
- If you enable MCP, install `laravel/mcp:^1.4`.
- No changes for the HTTP API, the panel or the keys.

## 0.5.4 — 2026-12-11 (core)

**Changed**
- `ask` and `ask/stream` get their own per-key bucket (10/min by default,
  `AI_KIT_API_KEY_ASK_MAX_ATTEMPTS`) instead of sharing the general 60/min
  bucket with `search`.
- `GET /usage` is scoped to the authenticated user by default, using the same
  `AI_KIT_CONVERSATIONS_SCOPE` switch as conversations.
- Rotating a revoked key is refused (`InvalidArgumentException`; the CLI and
  the panel hide the action). It used to reactivate the key silently.

**Action**
- If an admin dashboard relied on global `/usage`, set
  `AI_KIT_CONVERSATIONS_SCOPE=all` on that guard.
- Tune `AI_KIT_API_KEY_ASK_MAX_ATTEMPTS` to your cost tolerance (`0` disables
  the extra bucket).

## 0.5.3 — 2026-12-11 (core), filament 0.5.3

**Core**
- URL ingestion is SSRF-guarded: http(s) only, resolved addresses must be
  public, redirects are re-validated per hop, bodies over `AI_KIT_URL_MAX_BYTES`
  are rejected. New env vars: `AI_KIT_URL_ALLOW_PRIVATE`,
  `AI_KIT_URL_MAX_REDIRECTS`, `AI_KIT_URL_MAX_BYTES`.
- `AI_KIT_MCP_COLLECTION` is now a **pin**: MCP tools ignore the client's
  collection argument when it is set.

**Filament**
- The collections multi-select is behind an explicit *Allow every knowledge
  base* toggle (on by default); with it off at least one collection is
  required.
- Rotate is only offered on active keys and Delete only on revoked keys.

**Action**
- Ingesting internal hosts now requires `AI_KIT_URL_ALLOW_PRIVATE=true`.
- If MCP clients used `collection` while `AI_KIT_MCP_COLLECTION` was set, they
  will now be pinned to the configured collection.
- No action for the panel; existing key scopes are preserved.

## 0.5.2 — 2026-12-11 (core), filament 0.5.2

**Core**
- `GET /conversations` and `/conversations/{id}` are user-scoped (404 for a
  foreign id) instead of returning the whole log.
- With tenancy enabled, a key without a tenant is refused: creation throws and
  the middleware answers `403` instead of running without tenant scope.
- Failed key authentications are counted per client IP (30/min, then `429`).
- Unknown, revoked and expired tokens share one `401` message.
- RAG and conversation responses send `Cache-Control: no-store`.

**Filament**
- API key management can be gated with `manage-ai-kit-api-keys`; without the
  gate, panel access remains the boundary.

**Action**
- If the API conversation endpoints were used as a global log, set
  `AI_KIT_CONVERSATIONS_SCOPE=all` on an operator-only guard.
- Re-issue keys that have `tenant_id = null` if you run tenancy (they now get
  `403`).
- Define the panel gate if not every panel user should mint keys.

## 0.5.1 — 2026-12-11 (core, ui, filament)

Security patch; no runtime API changes.

- `ai-kit-core`: `smalot/pdfparser:^2.15` (two DoS advisories in ≤2.14.0).
- `ai-kit-ui-livewire`: `league/commonmark:^2.10.9` (ReDoS advisory).
- `ai-kit-filament`: `filament/filament:^5.12.1` (twelve advisories, including
  mounted-action authorization bypass and RichEditor JavaScript execution).
- `ai-kit-core`: new `SECURITY.md` (private reporting, threat model, hardening
  checklist).

**Action**
- `composer update` if your lock still resolves the old versions.

## 0.5.0 — 2026-12-10 (core), filament 0.5.0, ui 0.5.0

Feature release: the key-authenticated RAG API and the panel resource.

**Core**
- `ai_kit_api_keys` table and `ApiKey` model (SHA-256 hash only, collection
  allow-list, expiry, revocation, tenant).
- `ApiKeyService` and `ai-kit:key` (`list`, `new`, `show`, `rotate`, `revoke`,
  `delete`).
- `ai-kit.api-key` middleware and the `{api.prefix}/v1` routes
  (`ask`, `ask/stream`, `search`), enabled by `AI_KIT_API`.
- Per-key rate limiting.

**Filament**
- **AI Kit → API Keys** resource (create/edit, rotate/revoke, token shown once).

**Action**
- `php artisan migrate` (new table) and set `AI_KIT_API=true` to expose the v1
  surface.

## Behavior changes at a glance

| Change | Since | Default | Opt-out |
|---|---|---|---|
| Conversations user-scoped | core 0.5.2 | `user` | `AI_KIT_CONVERSATIONS_SCOPE=all` |
| Usage user-scoped | core 0.5.4 | `user` | `AI_KIT_CONVERSATIONS_SCOPE=all` |
| Keys require a tenant | core 0.5.2 | enforced | create with a tenant |
| Failed auth limited per IP | core 0.5.2 | 30/min | `AI_KIT_API_KEY_AUTH_FAILURES=0` |
| URL ingestion blocks private hosts | core 0.5.3 | enforced | `AI_KIT_URL_ALLOW_PRIVATE=true` |
| MCP collection pinned when configured | core 0.5.3 | pin | unset `AI_KIT_MCP_COLLECTION` |
| Ask bucket | core 0.5.4 | 10/min | `AI_KIT_API_KEY_ASK_MAX_ATTEMPTS=0` |
| MCP skills per collection | core 0.6.0 | enabled with MCP | disable MCP, set the pin or a tenant |
| MCP listing tenant-scoped | core 0.6.0 | enforced | run with an active tenant |
| Rotate refuses revoked keys | core 0.5.4 | enforced | none |
| Panel: explicit scope toggle | filament 0.5.3 | all bases | toggle off + pick collections |
| Panel: delete only revoked keys | filament 0.5.3 | enforced | none |

## Migration notes

- The `ai_kit_api_keys` migration ships in the package and is published by
  `ai-kit:install`; existing apps just need `php artisan migrate`.
- `api_keys.collections` stores a JSON list; `null` means “every knowledge
  base”. A legacy empty list (`[]`) is treated as unrestricted by the panel and
  the API.
- Keys are hashed with SHA-256 and cannot be recovered. If a token is lost,
  rotate the key (active keys only) or create a new one.

## Verifying an upgrade

```bash
composer audit
php artisan migrate --pretend   # nothing pending
php artisan ai-kit:key list
curl -s -o /dev/null -w "%{http_code}\n" \
  -X POST https://your-app.test/api/ai-kit/v1/search \
  -H "Authorization: Bearer <token>" -H "Content-Type: application/json" \
  -d '{"query":"hello"}'
```

Expected: `200` with a key, `401` without one. In the panel, **AI Kit → API
Keys** is visible only when `AI_KIT_API=true`.
