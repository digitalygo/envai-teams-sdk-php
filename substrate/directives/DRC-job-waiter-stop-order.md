---
type: logic
priority: high
area: streaming-waiter
---

# Job waiter stop-order precedence and deadline monotonicity

## Purpose & Context

Polling job waiters in the PHP SDK (`ChatsService::waitForIndependentJob` and `ChatsService::waitForDelegatedJob`) coordinate two independent local stop conditions across capability negotiation and polling: a monotonic wait deadline and a cooperative `CancellationToken`. Without an explicit precedence rule, an implementation or formal model can disagree on which local exception (`WaitTimeoutException` or `OperationCancelledException`) is raised when both conditions are active.

This directive codifies the polling-wait stop-order contract approved on 2026-12-14. Existing event-consuming helpers (`TaskAwait` and `DelegatedJobAwait`) do not own this polling deadline and are explicitly out of scope. The shared parity fixture (`tests/fixtures/parity/sdk-parity-accepted.json`) and existing parity acceptance criteria remain in force without waiver. Deduplication against existing repository documentation verified that no prior `DRC-*` directive, legacy intent, or `EXP-*` expectation defines this stop-order rule.

## Actors and Roles

- **SDK caller**: Supplies the wait deadline (or timeout budget) and an optional `CancellationToken`, and handles `WaitTimeoutException` or `OperationCancelledException`.
- **Polling job waiter**: `ChatsService::waitForIndependentJob` and `ChatsService::waitForDelegatedJob` execute capability negotiation and polling under a single monotonic deadline, evaluate local stop conditions at inspection checkpoints, and stop locally without altering remote job state.
- **Formal model and conformance suite**: Verifies the composed lifecycle (unchanged shared v3 base lifecycle plus the PHP-specific versioned checker, model, and report in `tools/waiter-model/`) and exercises executable PHP conformance against the contract across both modes and phases.

## Implementation Requirements

### Stop-order precedence

1. **First observed stop wins**: When either deadline expiry or caller cancellation is observed at an earlier inspection checkpoint than the other, the waiter must preserve and throw that first observed stop (`WaitTimeoutException` for timeout, `OperationCancelledException` for cancellation).
2. **Cancellation priority on same-checkpoint tie**: When both deadline expiry and caller cancellation are first perceived at the same inspection checkpoint and their actual chronological order is indistinguishable, cancellation wins and the waiter must throw `OperationCancelledException`.
3. **No timestamp inference from boolean token**: `CancellationToken` exposes only `isCancelled(): bool` and `throwIfCancelled(): void` without a cancellation timestamp. Waiters, docs, and formal mappings must never claim to reconstruct the true wall-clock order between cancellation and timeout from a boolean token.

### Deadline monotonicity and local-only stop

- **Single monotonic deadline**: One monotonic original deadline owns the entire wait from entry through capability negotiation and all subsequent polling steps. Capability negotiation must not reset, extend, or split the deadline budget.
- **Local-only stop semantics**: Stopping on timeout or cancellation is strictly local to the waiter. The waiter must not replay the job request or issue a remote cancellation request to the server; the remote outcome remains unknown unless a terminal `TaskSnapshot` was already observed before the stop.
- **Distinguish stop types**: Local waiter stops (`WaitTimeoutException` for local deadline expiry, `OperationCancelledException` for local caller cancellation) must remain distinct from remote terminal task states (such as a remote `cancelled` status reported in `TaskSnapshot`).

### Formal model and executable conformance

- **Composed formal verification**: Keep the shared v3 lifecycle (`tools/waiter-model/waiter-model.v3.json`, `tools/waiter-model/waiter_model_check_v3.py`, `tools/waiter-model/checker-report.v3.json`, and `tools/waiter-model/SHA256SUMS.v3`) unchanged as the base model. Layer the PHP-specific versioned model, checker, and report (`tools/waiter-model/waiter-model.php.v1.json`, `tools/waiter-model/waiter_model_check_php_v1.py`, `tools/waiter-model/checker-report.php.v1.json`, verified by `tools/waiter-model/SHA256SUMS.php.v1`, and documented in `tools/waiter-model/README.md`) on top of the imported v3 initial states and transitions to verify both observation orders (`timeout-first`, `cancel-first`), the same-checkpoint tie (`tie`), original deadline preservation, local-only stop outcomes, and negative controls.
- **Executable PHP conformance**: Maintain dedicated PHPUnit tests (`tests/Parity/SharedParityCorpusTest.php`, `tests/Client/IndependentJobWaitTest.php`, and `tests/Parity/WaiterModelDistributionTest.php`) covering timeout-first, cancellation-first, and same-checkpoint tie scenarios across both wait modes (independent and delegated) and both phases (capability negotiation and polling), while keeping the frozen shared fixture (`tests/fixtures/parity/sdk-parity-accepted.json`) intact and passing the independent quality gate.

## Inputs & Outputs

### Inputs

| Parameter | Type | Required | Description |
| --- | --- | --- | --- |
| deadline | monotonic timestamp / budget | Yes | Single original monotonic deadline governing capability negotiation and polling |
| token | `CancellationToken` or null | No | Cooperative boolean cancellation signal (`isCancelled()`, `throwIfCancelled()`) |
| checkpoint | waiter state | Yes | Inspection point before or after capability negotiation or polling lookup |

### Outputs

| Outcome | Type | Condition |
| --- | --- | --- |
| Terminal snapshot | `TaskSnapshot` | Remote terminal state observed before any local stop triggers |
| Local cancellation | `OperationCancelledException` | Cancellation observed first, or both cancellation and timeout first perceived at the same checkpoint |
| Local timeout | `WaitTimeoutException` | Monotonic deadline expiry observed at a checkpoint before cancellation is observed |

## Edge / Failure Cases

| Scenario | Condition | Expected result |
| --- | --- | --- |
| Timeout before cancellation | Deadline expires at checkpoint N; token becomes cancelled at checkpoint N+1 | Waiter throws `WaitTimeoutException` at checkpoint N |
| Cancellation before timeout | Token is cancelled at checkpoint N; deadline expires at checkpoint N+1 | Waiter throws `OperationCancelledException` at checkpoint N |
| Simultaneous perception at checkpoint | Both deadline expiry and token cancellation are first perceived at checkpoint N | Waiter throws `OperationCancelledException` without claiming to know true wall-clock order |
| Deadline spent during capability | Original deadline expires during capability negotiation | Waiter stops locally with `WaitTimeoutException` (unless cancelled at or before that checkpoint) without starting polling |
| Remote terminal cancelled | Server returns `TaskSnapshot` with terminal `cancelled` status before local stop | Waiter returns the `TaskSnapshot` rather than throwing `OperationCancelledException` |

## Acceptance Criteria

- [ ] When timeout is observed at an earlier checkpoint than cancellation, the waiter throws `WaitTimeoutException`.
- [ ] When cancellation is observed at an earlier checkpoint than timeout, the waiter throws `OperationCancelledException`.
- [ ] When both timeout and cancellation are first perceived at the same checkpoint, the waiter throws `OperationCancelledException` and does not infer chronological order from `CancellationToken`.
- [ ] A single monotonic original deadline governs both capability negotiation and polling without reset or extension.
- [ ] Local timeout and cancellation stops do not replay the job or send remote cancel requests, and remain distinct from remote terminal `TaskSnapshot` states.
- [ ] Composed formal verification (unchanged shared v3 base lifecycle plus the PHP-specific versioned checker, model, report, and mapping) and dedicated executable PHP conformance tests cover timeout-first, cancellation-first, and the same-checkpoint tie across both modes (independent and delegated) and both phases (capability negotiation and polling), keep the shared parity fixture intact, and pass the quality gate.

## Constraints / Non-goals

- Existing event-consuming helpers (`TaskAwait` and `DelegatedJobAwait`) do not own this polling deadline and are explicitly out of scope of this stop-order contract.
- No public PHP SDK API changes (including `CancellationToken`, `ChatsService`, `TaskAwait`, or `DelegatedJobAwait` signatures).
- No modifications to the shared v3 base model/checker (`waiter-model.v3.json`, `waiter_model_check_v3.py`, `checker-report.v3.json`) or the frozen shared parity fixture (`tests/fixtures/parity/sdk-parity-accepted.json`), and no waiver of quality-gate or parity acceptance criteria.
- No upstream server policy changes or modifications to pinned server behavior.
- No remote job cancellation or request replay on local waiter stop.
