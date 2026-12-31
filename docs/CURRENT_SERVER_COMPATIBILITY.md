# Compatibility and safety

This guide describes the bundled ATP v3 contract and optional native task
extension. ATP v2 remains an immutable historical-read contract. These source
snapshots do not establish compatibility of previously published SDK packages.

## Contract snapshots

[`openapi.yaml`](openapi.yaml) covers 151 selected HTTP operations; the original project-key inventory
tracks 94 of them (91 callable, because three API-key management methods are
human-session only and fail locally in that client). The additional explicitly
credential-scoped clients cover the full 151-operation selected union, without changing
the original project client. See the README for their authentication boundaries. [`events.json`](events.json)
and [`smidja-native.json`](smidja-native.json) describe ATP v3 and native task
semantics, including explicit `native-tasks-v1` negotiation. The exact server
revision, source paths, SHA-256 hashes, Git blob IDs and byte counts for all six
contract snapshots (151 selected operations, six source families) are recorded in
[`provenance.json`](../tests/fixtures/current-server/provenance.json) and pinned
to backend commit `3d0ea93c37c311d37311a352781117978d7c27b7`.
See [native background task usage](BACKGROUND_TASKS.md) for opt-in behavior.

The manifest separately records locally generated fixtures. Their events and
signatures are deterministic test data, not captured customer traffic or
server-issued credentials. Offline tests verify every retained source and
fixture; they establish integrity, not freshness against a newer deployment.

## Model catalog defaults

`GET /api/v1/models` always returns a `defaults` object with both
`orchestrator` and `subagent` properties. A role without a configured platform
model is returned as `null` by the server, including when both are unset.
`ModelDefaults` therefore preserves explicit `null` alongside configured string
model ids. Missing properties, malformed non-null values and invalid catalog
entries remain errors. The model catalog remains required for remote definitions
planning and synchronization; unset defaults do not mean the catalog is empty.
The pinned OpenAPI contract snapshots currently declare the role values as
strings; their provenance and contents are retained unchanged. Strict HTTP
validation applies the same narrow required-but-nullable compatibility rule in
memory without relaxing any other catalog schema.

## Image generation status

Call `$client->images()->getGeneration($record, requireEncryption: true)` to
require an encrypted generation with a valid key. The SDK sends
`require_encryption=1`; a 404 is surfaced as `NotFoundException` without retrying
the read without the flag. Omitting the option preserves the previous request.
Image-generation summaries and history require the separate human-session
client.

## Release baseline and unreleased source

`v1.7.0` is the published SDK baseline. The project resource methods and
billing events summarized below are available at that tag. An SDK release does
not establish which optional capabilities a backend deployment enables.

Boundaries that matter when adopting them:

- Project skills are shared project resources. They are not files of the workspace
  filesystem, whose own `/skills` directory is protected and separate.
- Chat crons have no public create operation and no operation that cancels an
  already admitted turn. Deleting a cron only fences occurrences not yet admitted.
- Native background tasks remain opt-in (`EnvaiConfig(nativeTasks: true)`).
- The original project client remains bearer/project-key only. Human-session
  administration (API keys, companies, invitations) is available exclusively
  through the separately authenticated human client.
- A 409 on message submission is surfaced as `ConflictException`. The SDK never
  stops the active turn and retries.
- A rejected message (402 included) is never resent automatically.
- A deletion returns HTTP 200 with a `CleanupResult`. Pending cleanup intents are
  not a physical purge; check each intent status.
- Usage totals are exact decimal strings per currency. Unknown costs and unknown
  currencies are counted separately, never converted to zero. Reports expose
  metadata only.

## Upgrading from 0.1

The 0.2 release line used Composer package
`digitalygo/envai-teams-sdk-php` instead of `digitalygo/atp-php-sdk`. PHP
namespaces and Laravel provider class names are unchanged. Replace the old
Composer requirement with the stable 1.x constraint
`digitalygo/envai-teams-sdk-php:^1.4`, update the lockfile, and run application
checks before deploying; do not target the superseded 0.2 line. Confirm the
version is available on Packagist first. Follow the
[installation guide](../README.md#installation); no custom VCS repository entry
is required. Remove any SDK-specific entry retained from a direct-GitHub
installation while keeping repositories needed by other dependencies.

Also update any Laravel `dont-discover` entry and hard-coded vendor path that
uses the old Composer name. Existing lockfile installs and fresh dependency
resolution are different: test both when migrating. Keep the old lockfile
available for application rollback; do not hand-edit its source references.

The artifact-download method requires the explicit call-site migration below.
No existing release tag needs to be changed to migrate an application.

## Capability discovery

Use `$envai->capabilities()->getCapabilities()` for the server's advertised
protocol version, event types and optional features. The event list is positive
discovery, not an allowlist for the parser: valid unknown or additive event data
must remain consumable. A method or event class in the SDK does not prove that
its feature is enabled on the server.

For the bundled snapshot, approval can return `409`, steering acceptance does
not guarantee that the guidance changes model execution, and restore acceptance
is not a durable-persistence acknowledgement. Handle these outcomes explicitly.

## Artifact download migration

The current server no longer accepts a storage `path`. It returns opaque
`generation` (`igr_...`) and `artifact` (`art_...`) IDs in each file's signed
`download_url`. Use the new method:

```php
$result = $envai->images()->downloadGenerationArtifact(
    generation: $generationId,
    artifact: $artifactId,
    signature: $signature,
    expires: $expires,
    sink: $sink,
);
```

Copy these values from the server-issued URL. Never invent a signature or
recompute expiry. The helper reproduces Laravel's sorted signed query order and
adds the signature last. It sends no bearer token and does not retry a download.
The legacy `downloadArtifact(path, signature, expires, sink)` signature remains
available for older servers, is deprecated, and is incompatible with this
current server. Switch call sites explicitly; passing a path to the old method
cannot be made compatible automatically.

Generation acceptance now exposes `expiresAt`. A current generation expires two
hours after creation. Image uploads are staged for two hours and bind to exactly
one generation. Do not reuse an upload for another generation. Status `files`
remain `JsonObject` values for source compatibility; current entries carry
`artifact_id`, `mime_type`, `size`, and `download_url`, not storage disk/path or
public URL. Expired artifacts and unknown generations can return generic 404s.

## Per-turn model selection

The current source snapshot adds an optional, exact `model` to ordinary chat
message submissions. It is the appended final argument of
`ChatRuntime::sendMessage()`, `sendAndStream()` and `sendAndWait()`, and the
fourth `ChatMessageRequest` argument. `null` omits the wire field.

- The value is case-sensitive and transmitted exactly. There is no client trim,
  alias or provider rewrite, catalog lookup, mandatory membership list or
  default mutation. The optional strict HTTP transport applies the canonical
  schema before sending.
- `strict_model: true` without `model` asks the server for its configured root
  policy and remains valid. An explicit model pins the root regardless of an
  omitted, `false` or `true` strict flag; `strict_model: false` is still sent
  explicitly when supplied.
- Ordinary message posts do not need the native task extension or an
  advertised `strict_model` capability. Deliveries, delegations and other
  native routes and fields keep their existing capability and acknowledgment
  gates, and the native extension remains opt-in.
- The selection applies to one root turn and is not retained for the next send.
  Ordered attachments and the stable idempotency key retain their existing
  behavior; a changed or omitted model on replay answers `409`.
- Model rejection is explicit and never automatically resubmitted: `422`
  `invalid_model`, `unknown_model`, `model_unavailable`, `model_incompatible`,
  `strict_model_unavailable`; `409` idempotency conflict; and `503`
  `model_catalog_unavailable`.
- `LlmModelEntry::$selectable` is optional technical guidance. `false` and
  absence remain distinct, and it never filters the catalog or blocks a send.

## Additive model and event data

- `LlmModelEntry` now exposes the upstream display name, description, canonical
  slug, Hugging Face ID, context/completion limits, architecture, supported/default
  parameters, reasoning, knowledge cutoff, upstream expiration, alias target,
  moderation flag, sync time and optional `selectable`. Pricing is an
  informational `JsonObject`: decimal strings and nested overrides are
  preserved without float conversion. Billing remains based on server usage,
  not model catalog prices. `selectable` is guidance only and is never a
  permission or client allowlist.
- `AgentArtifactEvent` exposes optional `path`, `generationId` and `expiresAt`
  strings after its existing `extra` argument. Generic registered outputs and
  generation-scoped media remain data-only: the SDK does not download, store,
  resolve URLs, fetch or render them. Unknown fields remain in `extra`, and a
  malformed known metadata value produces a protocol violation instead of a
  crash.
- Managed workspace directory responses preserve `wiki_sources` and `wiki`
  through the existing `extra` map, including on child entries. The source
  contract does not add `read_only`; the SDK invents no new DTO field and keeps
  the generic managed-wiki write barriers unchanged.
- Compaction events expose optional turn, reason, context/window/threshold
  telemetry. Missing telemetry remains valid.
- Usage exposes optional `spriteRamGbMs` and `toolCalls`.
- Unknown event types and additive fields remain accessible. Known replayable
  event types require a non-null envelope `turn_id`, except `task.*` and
  `chat.delivery.*` events and, in the unreleased source,
  `billing.limit_reached` and `billing.credit_exhausted`, which may carry a null
  `turn_id`. The legacy decoder treats identifier strings as opaque rather than
  enforcing the complete ULID lexical grammar; it is a typed compatibility
  decoder, not a complete JSON Schema validator for every envelope field.
- HTTP 503 `gateway_draining` is surfaced through `ServerException`, with the
  server error code retained. Message submission is not automatically retried.
- In the unreleased source, HTTP 402 is surfaced as `PaymentRequiredException`
  and HTTP 503 `provider_configuration_error` remains a `ServerException` with
  its code preserved. Neither triggers an automatic resend.
- The four additional events decode to `ChatTitleUpdatedEvent`,
  `ChatCronWakeupEvent`, `BillingLimitReachedEvent` and
  `BillingCreditExhaustedEvent`. They are informational and never terminate a turn.

Existing constructor positions and namespaces remain unchanged. New optional
DTO fields follow the existing `extra` argument. Older accepted-generation
responses without expiry still hydrate; current-server responses provide it.

## Parity alignment at the pinned commit

The six contract snapshots are synchronized byte for byte with
`packages/contracts/` of backend commit
`3d0ea93c37c311d37311a352781117978d7c27b7`, including the runtime mirrors in
`resources/http/openapi.yaml` and `src/resources/atp/events-v2.json`. The
provenance manifest records the exact bytes, SHA-256 and Git blob of every
snapshot.

- **Attachment upload mode.** `ChatAttachmentsService::upload()` takes an
  optional final `$mode` (`native` or the deprecated `protected_text`). An
  omitted mode sends no `mode` part at all, which is the contract default.
  `ChatAttachment` exposes the optional response `mode` as a typed field; a
  native response never carries it.
- **Anonymize choice.** `ChatMessageRequest` and the `ChatRuntime` send
  helpers leave `anonymize` off the wire when the caller does not choose it,
  which is the contract default of `false`. An explicit `true` or `false` is
  always sent. A non-empty seed dictionary requires `anonymize=true`: the
  request is refused locally, before any wire, so no dictionary value is ever
  transmitted when the caller did not affirm anonymize.
- **Protected turn with attachments.** An opted-in send that carries
  attachment ids additionally requires `pii_anonymization`, the
  `chat_attachments` surface and any one advertised protected attachment
  resolver (`chat_attachment_protected_text`, `chat_attachment_ocr_pii` or
  `chat_attachment_direct_text_pii`), all verified on the same capability
  advertisement. The answer must be exactly HTTP 202 with the anonymize and
  attachment acknowledgments, and a missing feature refuses the send
  instead of downgrading it to an unprotected one.
- **Private status errors.** A failed dictionary recovery or protected send is
  sanitized: the classification is derived from the HTTP status alone and no
  returned code, message or details reach the caller, neither in the
  exception message, nor in its context, nor through a previous chain.
- **Typed artifact mutations.** `agent.artifact.mutation` decodes to
  `AgentArtifactMutationEvent` (`artifact_id`, `path`, `operation`). Inside a
  `task.event` the typed inner event is exposed through
  `TaskEvent::$innerEvent` while the outer `taskId` and `originTurnId` are
  preserved; an unknown inner type keeps its payload verbatim and leaves the
  inner typed event null. Unknown envelope types stay additive.
- **Provider webhook signatures.** `ImagesService::submitProviderWebhook()`
  forwards the eight optional provider signature headers of the contract
  (`webhook-id`, `webhook-timestamp`, `webhook-signature`, the four
  `X-Fal-Webhook-*` headers and `X-BFL-Signature`). They are never
  synthesized, the endpoint stays unauthenticated and no other header or
  credential is forwarded.
- **Project header.** `WorkspacesService::list()` accepts the optional
  `X-Envai-Project-Id` header of the contract; a project api key normally
  presents no header.
- **Negotiation scope.** The `native-tasks-v1` acknowledgment is mandatory on
  every opted-in successful answer of an ATP or capabilities route, reads
  included, and on the capability preflight. The exact contract
  acknowledgment of the selected version is mandatory on every successful
  answer of a negotiated route, chat attachments included: the pinned control
  plane echoes the negotiated version on every successful response. A `426`
  that carries an explicit product code (for example
  `chat_attachments_unavailable`) surfaces as an API error; a `426` without a
  readable error envelope stays the upgrade-required signal. A stream
  handshake that answers HTTP 404 with the pinned `not_found` or
  `task_unknown` identity surfaces as a sanitized API error
  (`Chat not found.`), and a pinned `chat_attachments_unavailable` answer
  on HTTP 426 likewise; every other 400, 404 or 426 stream answer is the
  static contract rejection. Returned error bodies and header values are
  used only locally to classify those pinned cases and never reach the
  caller, neither in the exception, its context or a previous chain.

## Runtime safeguards

Turn helpers do not send after EOF or timeout without a live-confirmation ping.
Historical terminal events are consumed as replay while waiting for that ping.
Already buffered frames are drained before another blocking read, including
when the ping and turn events arrive in one network chunk.

Client tools verify the Ed25519 signature and JWK algorithm, require the supplied
chat to match the event chat, claim the call in the store, and validate the full
local JSON Schema before invoking a handler. The schema itself is eagerly
validated against bundled official draft metaschemas, even for unused optional
properties, definitions, combinators and conditional branches. Recognized local
references are resolved before execution, including referenced targets stored
under extension keys; unresolved external references fail closed. Ordinary
unknown extensions and literal `const`/`default` values remain data. Verified arguments are copied from
their canonical JSON representation before schema validation or execution, so
handlers receive the exact binary64 numeric semantics covered by the signature,
including when PHP could represent a larger integer exactly. Encode identifiers
or precision-sensitive integers/decimals as strings when exact precision is
required. The validator supports JSON Schema
Draft 6, 7, 2019-09 and 2020-12 through `opis/json-schema`; absent `$schema`
defaults to 2020-12. Each document must use one dialect: mixed-dialect embedded
resources and custom dialects are currently unsupported and fail closed. The official
metaschema snapshots and their source hashes/licenses are in
`resources/json-schema`. Unsupported custom dialects, malformed non-JSON values
and invalid schemas fail closed. It preserves `{}` versus `[]` until validation,
then passes native arrays to handlers as before. External
schema references are not fetched, and custom filters/mappers/default mutation
are disabled. Invalid or unresolved schemas fail closed.
Only schema locations contribute resource IDs and anchors; IDs inside inert
literal/extension data cannot satisfy references. JSON Pointers may explicitly
promote such values to schemas, at which point they are fully checked. Finite
productive recursion is supported. If evaluation revisits the same schema and
instance location without descending, the entire validation fails closed with
`invalid_arguments`, avoiding an unbounded reference loop. This conservative
rule also applies when an `anyOf` alternative has already matched but the
validator evaluates another cyclic branch for annotation bookkeeping.

PHP schema/map positions (including `dependentRequired`, `dependentSchemas`,
and Draft 6/7 `dependencies`) accept associative arrays; empty schema/map arrays
are objects. Dependency property-name lists and schema lists stay lists.
Literal values under `const`, `enum`, `default` and `examples` are normalized
recursively without treating their member names as schema keywords. In literal
positions, `[]` means an empty JSON array. Use `new \stdClass`, explicit nested
`JsonObject`/`JsonArray` values, or `json_decode($json, false)` to preserve empty
objects or numeric-key objects unambiguously. `JsonObject::fromJson()` retains
its historical associative decoding and is not a shape-preserving constructor
for nested empty objects. A nonempty PHP list cannot stand in for a schema;
malformed shapes still fail closed before handler effects.

The same normalization is now used for definition compilation and outbound tool
create/update schemas. Valid schemas using native PHP maps, nested `stdClass`
values (`json_decode(..., false)`) or explicit JSON wrappers survive manifest
hashing, sync planning, file/PDO snapshot roundtrips, HTTP requests and `UserTool`
responses without changing empty/numeric-key objects into arrays. Invalid local
schemas produce a `tool.invalid_schema` compilation violation. The public root
`parameters` property remains an array for compatibility; nested ambiguous
objects use `JsonObject`. `JsonObject` now serializes as a JSON object even when
empty or numerically keyed. Legacy sync snapshots that already lost shape cannot
be repaired by inference; recompile/resynchronize their definitions.

The gateway rejects an empty tool output string even though the OpenAPI string
schema has no `minLength`. The runner converts an empty handler result to a
controlled `empty_output` error; low-level tool-output submission keeps server
validation authoritative.

Existing empty, whitespace-only or invalid JSON state files fail closed; they
are not silently treated as new stores. Every persisted call row is checked
before an operation reads or rewrites the snapshot, including unrelated rows.
A null row, invalid identity/status/metadata or mismatched deduplication key
raises `FileException` without rewriting the file or re-executing a handler.
Missing optional fields in legacy format-1 records remain supported. Keep a separate persistent client-tool
store for every server/account identity. Do not discard it while replay can
occur. The signature covers call ID, tool name and canonical arguments; it does
not authenticate envelope chat/turn/timestamp or prove freshness. Only process
events from the trusted authenticated stream for the intended chat. Do not use a signature alone to authorize a different chat, account or action.

PHP handlers are synchronous. The timeout check is cooperative after the
handler returns; it cannot interrupt a blocked handler or roll back side effects.
Configure application I/O deadlines and idempotency for effectful tools. The
stream handshake timeout is also observed between transport reads. Replay is a
resident-memory window, not durable replay; a clean EOF ends stream iteration.
The automated suite uses fakes and local fixtures; production API calls are not needed.

## Recovery checklist

- On an ambiguous mutation, inspect the remote state before deciding whether to retry.
- On `ReplayGapException` or a reset replay window, reconcile application state; do not assume missed events can be recovered. A clean EOF ends iteration and does not imply a completed turn.
- Preserve call-store records across restarts and across retries. A call marked ambiguous needs reconciliation, not automatic re-execution.
- Keep effectful handlers idempotent with a domain-level operation key. A crash between the external effect and its durable acknowledgement remains ambiguous.
- Keep file stores outside a public web root and restrict filesystem access. Use shared atomic storage when multiple hosts can process the same calls.
- Avoid logging API keys, signed download URLs, tool arguments or sensitive outputs. The SDK cannot sanitize arbitrary logs written by application code.

The package uses the MIT license. Bundled JSON Schema metaschemas retain their
upstream attribution and licenses in `resources/json-schema`.
