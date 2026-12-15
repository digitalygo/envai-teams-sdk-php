# Independent jobs and finite choices

The canonical contract is pinned to Envai `942e61b745914617d2c146ace2a4b311850729f7`. Enable the existing native task option explicitly; its default remains false. The client sends and verifies `X-Envai-Extensions: native-tasks-v1`.

Independent jobs require `independent_jobs`. Start a job with workspace ID, stable request ID, prompt and optional strict model policy. The receipt turn ID identifies the initial coordinator only. Keep the execution chat event stream open for signed client tools until the task becomes terminal; read the full task output and final `result_turn_id`. Independent root tasks retain the required `origin_turn_id` field with an empty string. Task lookup rejects that representation unless the server advertises `independent_jobs`. Missing resident tasks after a restart do not prove that paid work did not run.

Finite choice classification requires `finite_choice_classification`. Supply a stable request ID, non-null JSON context, question and 2 to 32 unique labeled choices with descriptions. The response includes the exact selected label, model and invocation ID. The SDK rejects a label outside the submitted set or a mismatched request ID. Classification and job POSTs are never automatically retried, including ambiguous server failures. Classifier request IDs have durable duplicate rejection (HTTP 409), including after restart; independent job and delivery deduplication instead retains the same-ID receipt only while the resident chat state survives. A lost receipt or restart never authorizes a blind replay.

Deliveries with an omitted or empty origin require `originless_deliveries`. The delivery request supports optional `strict_model`; a referenced strict origin cannot be downgraded by false. Existing callers with an origin remain compatible. Exact capability checks occur before mutations. Strict resolution does not imply provider alias equality or attest to live model availability.

PHP entry points are `chats()->startJob`, `classifyChoice`, `getTask` and `deliver`, with typed request and response models. Existing `DeliveryRequest` positional arguments remain valid; use an empty origin string for an originless delivery and the optional final `strictModel` argument for explicit model policy.

## Waiting for a job outcome

`chats()->waitForIndependentJob($chatId, $taskId, $timeoutSeconds, $pollIntervalMilliseconds, $token)` and
`chats()->waitForDelegatedJob($chatId, $receipt, $request, $timeoutSeconds, $pollIntervalMilliseconds, $token)`
poll the task snapshot through a dedicated read that negotiates its own job capability:
`independent_jobs` for the independent waiter and `delegated_job_lifecycle` for the delegated waiter.
Neither requires `detached_background`, and neither opens a stream. `TaskAwait::terminal()` is not a
substitute: it consumes caller supplied events and cannot negotiate a capability or confirm identity.

- The independent waiter confirms the execution identity on every snapshot: the task id must match, the
  execution chat must be present and equal to the requested chat, and `origin_turn_id` must be present
  and empty. An omitted `origin_turn_id` is never an empty origin, and an omitted `target_chat_id`
  cannot confirm the execution chat.
- The delegated waiter treats the receipt as the authority for the target chat: a snapshot target that
  conflicts with the receipt is an identity failure, while a snapshot that omits `target_chat_id`
  cannot contradict the receipt and is accepted. Every delegated snapshot must include a nonempty
  `origin_turn_id`, even when resuming from the receipt alone. If the caller supplies the original
  `DelegationRequest`, the origin must also match it.
- Only the production terminal statuses (`completed`, `failed`, `cancelled`) are returned as an
  outcome. An unknown status is a `ProtocolViolationException`, never a terminal result.
- A deadline raises `WaitTimeoutException` and a caller cancellation raises
  `OperationCancelledException`. Both leave the outcome unknown: no terminal status is reported and no
  remote cancellation is ever sent. A waiter never resubmits a job.
- The first stop the waiter or its transport observes wins. If both signals first appear at the
  same check, cancellation wins. A boolean token cannot tell the waiter which happened earlier
  between checks. A remote `cancelled` snapshot received and validated before a local stop is
  still a terminal result, not a local cancellation.
- The timeout starts before capability negotiation. Negotiation, polling intervals and task reads share
  one absolute deadline. The waiter checks the caller token and deadline again after each read. A late
  advertisement cannot start polling, and a late terminal snapshot cannot become the result.

The existing delegated path (`ChatRuntime::delegateAndWait()` and `DelegatedJobAwait::terminal()`) is
unchanged and keeps consuming the target stream with the generic `detached_background` read.
