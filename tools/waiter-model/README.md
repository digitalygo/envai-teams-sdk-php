# Waiter lifecycle model

Version 1.3.0 separates sending a request from receiving the response. Both
capability negotiation and task reads can be in flight when the caller cancels
or the deadline expires. The [shared model notes](README.v3.md) describe the
initial states, transitions, witnesses, bounds and limitations. The checker,
model and recorded report match `SHA256SUMS.v3`. Changes require a new version
and digest. `SHA256SUMS` preserves the earlier 1.1.0 and 1.2.0 artifacts.
The 53 cases in `tests/fixtures/parity/sdk-parity-accepted.json` remain frozen.

## Reproduction

Run from the PHP repository root with Python 3 (standard library only) and the
installed PHP development dependencies:

```bash
(cd tools/waiter-model && sha256sum -c SHA256SUMS.v3 && sha256sum -c SHA256SUMS)
python3 tools/waiter-model/waiter_model_check_v3.py --model tools/waiter-model/waiter-model.v3.json --check --negative
(cd tools/waiter-model && sha256sum -c SHA256SUMS.php.v1)
python3 -B tools/waiter-model/waiter_model_check_php_v1.py | diff -u tools/waiter-model/checker-report.php.v1.json -
vendor/bin/phpunit tests/Parity/SharedParityCorpusTest.php tests/Client/IndependentJobWaitTest.php
vendor/bin/phpunit tests/Parity/WaiterModelDistributionTest.php
```

The 1.3.0 checker explores 992 canonical states and 1,048 edges to depth 10,
replays 24 witnesses and detects all 18 mutants across 20 properties. Bounds
are 60,000 states, depth 16 and three task reads. The model checks finite
safety, not transport latency, liveness or the PHP implementation itself.

## PHP stop-order refinement

[DRC-job-waiter-stop-order](../../substrate/directives/DRC-job-waiter-stop-order.md)
applies to the two polling waits. `waiter-model.php.v1.json` pins the shared
inputs and declares observations, outcomes and negative controls. The PHP
checker imports the v3 initial states and transitions without changing their
files. Run both checks: v3 covers the underlying lifecycle, while the PHP
extension checks the original deadline, first stop and local-only outcome.

Each live state admits `both` in addition to `expire` and `caller_cancel`.
The latter two now mean a first observation of just one signal. During unwind
the other signal may appear before or after a late response. A cancelled wait
can therefore reach elapsed time 2 without becoming a timeout. Repeated
identical samples collapse to one. No check infers when the caller changed a
boolean between samples. These are inspection sequences, not a model of thread
scheduling or a guarantee that a custom transport will return promptly.

With the same bounds, version `php-stop-order/1.0.0` visits 1,616 states and
2,236 edges to depth 10. Its 12 witnesses cover both modes, capability and
poll, and all three orders followed by a late delivery. Five controls must
produce exactly their declared failures: overwrite with either signal, lose
the tie, replace a stop with a late result, or reset the negotiation budget.

## PHP mapping

| Model phase | Production behavior and conformance |
| --- | --- |
| Entry and `start_capability` | `src/Client/ChatsService.php`: `waitForIndependentJob()` and `waitForDelegatedJob()` call `pollJob()`, which creates one `JobWaitToken` with a monotonic deadline before `requireJobCapability()`. No task read precedes authorization. |
| `authorize` or `deny` | `requireJobCapability()` checks contract 3 and the mode's feature (`independent_jobs` or `delegated_job_lifecycle`). The `independent.capability.*` and `delegated.capability.*` cases exercise isolated advertisements and refusal. |
| `ready` and `start_poll` | `pollJob()` checks the token and time left before `readJob()`. `src/Http/Client/ContractTransport.php` uses `JobReadMode` for the dedicated GET without requiring `detached_background`. Running returns to a bounded sleep. Neither waiter submits, resubmits or cancels remote work. |
| `receive` | `jobSnapshot()` requires an origin field and known status. The independent identity closure requires matching task and execution chat and an empty origin. The delegated closure requires the receipt task, rejects conflicting targets, accepts omitted targets and requires a nonempty origin. Only a retained request supplies the expected origin value. `pollJob()` returns only completed, failed or cancelled. Identity failures and `task_unknown` stop reads. |
| `expire`, `caller_cancel`, `both` | `src/Http/JobWaitToken.php` latches the first stop in `inspect()`. Expiry alone gives `WaitTimeoutException`. Cancellation alone or first seen together with expiry gives `OperationCancelledException`. `CurlTransport` uses the same token for the transfer limit, progress callback and completion. |
| `late` | `ContractTransport::dispatch()` checks the token around custom sends. `requireJobCapability()` and `pollJob()` check again after validation or exceptions. Both use `withoutRetries()`. No response replaces a local stop. |

## Conformance beyond the frozen cases

`tests/Parity/SharedParityCorpusTest.php` replays the receipt-only case with both
features advertised and checks one task GET for empty, absent and nonempty
origins and omitted or conflicting targets. The late-terminal loopback case
checks that the second GET followed running and began before the deadline.
`CorpusServer` holds that connection for the full timeout and records the
completed write attempt even if curl already disconnected. The test requires
exactly those two task reads, a timeout and no remote action.

`tests/Client/IndependentJobWaitTest.php` also uses a transport that ignores
cancellation so the SDK actually receives a late terminal response. Existing
independent cases cover late, stalled and cancelled negotiation, cancellation
before lookup, stalled reads and timely completion after slow negotiation.
`test_negotiation_and_poll_share_one_stop_boundary` adds delegated negotiation
stops and checks both modes when negotiation consumes part of the budget and
the task response arrives after expiry or caller cancellation. These checks
assert the exact GET sequence separately from the model witnesses.

`test_first_observed_stop_survives_delivery` uses the witness names as data
set prefixes. A custom transport samples the request token in flight and then
returns success, HTTP 503 or an exception. The test checks the transport and
waiter exceptions and the exact GET count. `test_running_poll_reuses_the_original_wait_and_remote_cancellation_is_a_result`
checks the same token across negotiation and two polls in each mode. The
stream helpers do not own these polling budgets: `TaskAwait` consumes events
and `DelegatedJobAwait` consumes a caller-supplied token and lookup.
