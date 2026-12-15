# Changelog

## Unreleased

- Add typed managed Wiki file/directory projections, including source lifecycle and pending conversion metadata.
- Accept an optional validated seed dictionary on opted-in protected chat sends. Type restore context tool calls and protected completion metadata, and track dictionary recovery in the canonical SDK inventory.

## [1.7.0](https://github.com/digitalygo/envai-teams-sdk-php/releases/tag/v1.7.0)

- Add opt-in anonymized chat turns, typed protection events, and chat and turn dictionary recovery.

- Expose project skills, chat crons, chat rename, workspace and chat deletion returning `CleanupResult`, and project usage and log reports with pagination.
- Add typed `chat.title.updated`, `chat.cron.wakeup`, `billing.limit_reached` and `billing.credit_exhausted` events, and `PaymentRequiredException` for HTTP 402; HTTP 503 `provider_configuration_error` stays a `ServerException` with its code preserved.
- Support array log queries and exact empty-array log metadata in strict validation; pin the six contract snapshots (147 operations) to backend commit `83979ec1ce939f0313dffefcc586cac7d3426301`.
- Replace stale 0.2.x installation guidance with the stable 1.x baseline and add a project resources guide.

- Eagerly validate complete tool schemas against pinned offline metaschemas; guard nonproductive reference cycles and keep literal IDs inert.
- Preserve tool schema object/list shapes through definitions, sync snapshots, HTTP create/update and response hydration.

- Rename Composer identity to `digitalygo/envai-teams-sdk-php`, update repository references, and document release-first consumer migration. PHP namespaces and old release tags stay unchanged.

- Refresh OpenAPI and ATP v2 contracts to server commit `55275860c9a950eaad8e39e9d2b728149084779c`.
- Add `downloadGenerationArtifact()` for opaque generation/artifact IDs; deprecate the incompatible legacy path-based method.
- Expose image acceptance expiry, upstream model metadata, compaction telemetry and usage extensions without changing existing constructor positions.
- Prevent message submission before live confirmation, continue past historical terminal replay, and drain coalesced SSE frames before reads.
- Validate complete client-tool JSON Schemas before handlers; reject cross-chat execution, mismatched JWK algorithms, corrupt call-store files and nonfinite deadline margins.
- Normalize verified tool arguments to their signed canonical numeric semantics before effects.
- Add shared current-server conformance vectors and focused safety regressions. Preserve the existing MIT license.


## [0.2.0](https://github.com/digitalygo/envai-teams-sdk-php/compare/v0.1.0...v0.2.0) (2026-10-13)


### ⚠ BREAKING CHANGES

* align PHP SDK with current Envai contracts and rename package

### Features

* align PHP SDK with current Envai contracts and rename package ([4a5e809](https://github.com/digitalygo/envai-teams-sdk-php/commit/4a5e8091fd4818f0707ac9f1209a901a7d1677ff))


### Bug Fixes

* eagerly validate offline tool schemas and preserve wire shapes ([b253e52](https://github.com/digitalygo/envai-teams-sdk-php/commit/b253e52f8d3f5eeb4b77331c99ebdef279c58a26))
* execute canonical verified tool arguments ([2531e67](https://github.com/digitalygo/envai-teams-sdk-php/commit/2531e670869ca2b68ef3c7ab2a2289c7811b4b05))
* preserve JSON Schema shapes and verify all contract provenance ([ad79b6a](https://github.com/digitalygo/envai-teams-sdk-php/commit/ad79b6a2a0255a520bda82da02a09f0fd90c1829))
* reject corrupted client tool call records before replay ([f93e6a6](https://github.com/digitalygo/envai-teams-sdk-php/commit/f93e6a6a60605008eaa698851e2a9a685fbd9a66))

## 0.1.0 (2026-08-31)


### Features

* add state store drivers, client wiring and core CLI ([512c9f9](https://github.com/digitalygo/envai-teams-sdk-php/commit/512c9f916e859a89f938811330792593a820d89c))
* **atp:** add SSE parser, typed events and turn runtime ([8e8444b](https://github.com/digitalygo/envai-teams-sdk-php/commit/8e8444ba3adb573684b46a369362b46adb26b61b))
* bootstrap package with shared contracts and config ([0dc96bb](https://github.com/digitalygo/envai-teams-sdk-php/commit/0dc96bb38144fb54e9239105223c54bb23f095f1))
* **client:** add 11 services covering all 52 contract operations ([1446316](https://github.com/digitalygo/envai-teams-sdk-php/commit/1446316a1eda3e796a373b1f569f6712ca2b0f03))
* **definitions:** add markdown agents, tool registry, teams and manifest hashing ([132c758](https://github.com/digitalygo/envai-teams-sdk-php/commit/132c758cc4f741b60f5660edaa161e622f414c10))
* **http:** add curl transport with SSE stream connections ([8abf3c5](https://github.com/digitalygo/envai-teams-sdk-php/commit/8abf3c5f3bdb46dba0a687403bfa837bde3a08ac))
* **http:** add request executor, error mapping and codec ([71ab834](https://github.com/digitalygo/envai-teams-sdk-php/commit/71ab83443f591268a5de271fd638b2ed846c017b))
* **laravel:** add optional service provider, state store and lazy sync ([3396845](https://github.com/digitalygo/envai-teams-sdk-php/commit/3396845a660b662fd3c8565d391fa36e1f31c2ac))
* **models:** add typed DTOs for all 52 contract operations ([eda3175](https://github.com/digitalygo/envai-teams-sdk-php/commit/eda3175983f6b555e96afb4f7fb24ea2a105ca8f))
* **sync:** add three-way planner, reconciler and readiness gate ([ed529b8](https://github.com/digitalygo/envai-teams-sdk-php/commit/ed529b8e1e6495d01ea4482901caf88676f51f37))
* **tools:** add verified client tool runtime with call store ([6cb8ca7](https://github.com/digitalygo/envai-teams-sdk-php/commit/6cb8ca7510a870b0b1cfa8a7f169ee67acd9950f))
* **webhooks:** add contract-neutral core pipeline ([3139997](https://github.com/digitalygo/envai-teams-sdk-php/commit/31399979062b865189c73260579862488474007b))
* **webhooks:** add dormant laravel endpoint registration ([0dd04a9](https://github.com/digitalygo/envai-teams-sdk-php/commit/0dd04a9612ce5f3f2c438f6a6a9eb6b779acdc40))
* **webhooks:** add laravel action, event and dispatch adapters ([8924003](https://github.com/digitalygo/envai-teams-sdk-php/commit/892400367d6f53b08632a24c0965196bf6501412))
* **webhooks:** add laravel idempotency store ([d28f88b](https://github.com/digitalygo/envai-teams-sdk-php/commit/d28f88b74cc334ec063653e79dea341e049e7eaa))
* **webhooks:** add webhook receipts migration ([8f9d675](https://github.com/digitalygo/envai-teams-sdk-php/commit/8f9d67550a4bbfcefb8551d4f43fd81fe6516fc2))
* **webhooks:** retain verified receipt metadata ([0891d60](https://github.com/digitalygo/envai-teams-sdk-php/commit/0891d6040ead3e2f5345ab93b1509b8a7a0e4921))


### Bug Fixes

* **compat:** restore php 8.2-8.4 hydration and stub compatibility ([89d78cb](https://github.com/digitalygo/envai-teams-sdk-php/commit/89d78cbbb6e7e917103cd812f78b98c4e83a92c9))
* **images:** accept decimal model setting ranges ([16986f6](https://github.com/digitalygo/envai-teams-sdk-php/commit/16986f6b0269c6c7b11925837fb08cc014615002))
* **security:** redact URIs, sanitize handler errors, harden sync locks ([980a7b0](https://github.com/digitalygo/envai-teams-sdk-php/commit/980a7b01807cbe5e65f662a6791fd1f5ea542f5d))
* **sync:** match platform prompt trimming and member enrichment ([c8497df](https://github.com/digitalygo/envai-teams-sdk-php/commit/c8497dfd1bc33ebaf54a2ee4598f727b0acf6aca))
* **tools:** narrow native argument conversion ([e4831fe](https://github.com/digitalygo/envai-teams-sdk-php/commit/e4831fe547661c020a0e0f57212413526d1984bc))
* **tools:** preserve JSON object semantics in tool request args ([90e4139](https://github.com/digitalygo/envai-teams-sdk-php/commit/90e4139a5d3ddc5bd37b909c8613c68e90494672))
* **tools:** unwrap verified nested arguments ([a5a44d3](https://github.com/digitalygo/envai-teams-sdk-php/commit/a5a44d3860575a9b2f29554f1f25f6b4cc8d0e3a))


### Miscellaneous Chores

* ignore debug app and expose Laravel auto-discovery ([f89a8e8](https://github.com/digitalygo/envai-teams-sdk-php/commit/f89a8e8adbdda5d0cf6b85e399e55fd353aa9f50))
* register sync test suite ([9a25307](https://github.com/digitalygo/envai-teams-sdk-php/commit/9a25307a9eeecedcda377e2969b2122e3f47b702))
* register wave 1 test suites and ignore IDE dirs ([2dfca25](https://github.com/digitalygo/envai-teams-sdk-php/commit/2dfca253e074c01b00c62502e0b31f69e09e5aea))
* register wave 2 test suites ([b3095ef](https://github.com/digitalygo/envai-teams-sdk-php/commit/b3095ef0dd429d8063cc4f6ac4ef724920cb7d19))
