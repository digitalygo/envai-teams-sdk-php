---
status: completed
created_at: 2026-12-01
files_edited:
  - src/Client/ChatsService.php
  - src/Client/Internal/TypedRequester.php
  - src/Streaming/Atp/AtpEventDecoder.php
  - src/Streaming/Atp/Payload.php
  - tests/Client/AnonymizationRecoveryTest.php
  - tests/Streaming/Events/AnonymizationEventDecoderTest.php
rationale:
  - Validate the protected ATP acknowledgment and dictionary wire shape without changing legacy sends or public dictionary return types.
supporting_docs:
  - https://github.com/digitalygo/envai-teams-sdk-php/pull/20#issuecomment-7316121594
  - https://github.com/digitalygo/envai-teams-sdk-php/actions/runs/46679785793
  - https://github.com/digitalygo/envai-teams/pull/50
  - ../../../../20-2-1-budgetmind-be/substrate/traces/plans/2026-12-01-budgetmind-anonymization-flux.md
---

# Protected ATP SDK review follow-up

## Summary of changes

Commit `e7c551e` updates [SDK PR #20](https://github.com/digitalygo/envai-teams-sdk-php/pull/20) in
place. The protected send path requires HTTP 202, `anonymize: true`, `status: accepted` and a valid
ATP v3 turn ID. HTTP dictionary recovery and SSE require JSON objects for dictionary fields;
`{}` still becomes an empty PHP array and wire `[]` is rejected.

## Technical reasoning

The shared send check prevents stream and wait operations from following a malformed
acknowledgment. Checking dictionaries on the original JSON tree avoids collapsing empty objects
and arrays before validation. Failures remain redacted and the opt-out path is unchanged.

## Impact assessment

No new routes are introduced. The change covers the SDK consumer of the existing ATP v3 send,
dictionary recovery and event stream. No Laravel Action, Form Request, Resource, Eloquent model,
migration, environment configuration or dependency is affected. For rollback before merge,
request changes on the feature PR; do not activate the consumer in the absence of these checks.
Consumer testing with the compatible Teams gateway remains open before activation.

## Validation steps

PHPUnit reported 2,691 cases, 15,484 assertions and 180 local environment-dependent skips. The
follow-up covered 55/61 executable lines. Pint, PHPStan, Composer validate and audit, npm audit,
actionlint and Trivy preflight passed. The remote PHP/Laravel matrix and all 11 applicable checks
[passed](https://github.com/digitalygo/envai-teams-sdk-php/actions/runs/46679785793). Reviewers can
rerun the focused `AnonymizationRecoveryTest` and `AnonymizationEventDecoderTest` suites for
legacy send compatibility, bad protected acknowledgments and raw HTTP/SSE dictionary shapes.

## Pull request checklist evidence

The BudgetMind backend template does not apply to the SDK PR. Backend-only items would remain
unchecked in any copied checklist; no BudgetMind backend action is required for this PR.

| Template item | Status | Evidence or scope |
| --- | --- | --- |
| `./sail artisan test --parallel --coverage` | Not applicable | This repository uses its own PHPUnit suite. |
| Other tests executed | Complete | `vendor/bin/phpunit`, PCOV follow-up coverage and remote matrix passed. |
| Gitflow branch and target | Not applicable | SDK uses `feature/anonymization-flux` into `main`. |
| Action-first workflow | Not applicable | No BudgetMind Laravel files changed. |
| Coverage for Actions, Form Requests and Resources | Not applicable | No files of these kinds changed; SDK follow-up coverage was 90.16%. |
| All tests pass | Complete | No failures in PHPUnit, with local skips noted above; all applicable CI jobs passed. |
| Documentation updated as needed | Complete | The PR follow-up and this record describe the protected behavior and compatibility boundary. |
| No secrets or proprietary data added | Complete | Reviewed the code and synthetic regression fixtures. |
| Pint passes | Complete | `vendor/bin/pint --test` passed. |
| `.env.example` updated for new variables | Not applicable | No variables were added. |
