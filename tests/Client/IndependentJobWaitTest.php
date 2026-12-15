<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Tests\Client;

use Digitalygo\Envai\Client\EnvaiClient;
use Digitalygo\Envai\Configuration\EnvaiConfig;
use Digitalygo\Envai\Configuration\SensitiveString;
use Digitalygo\Envai\Exceptions\ContractCompatibilityException;
use Digitalygo\Envai\Exceptions\EnvaiException;
use Digitalygo\Envai\Exceptions\NotFoundException;
use Digitalygo\Envai\Exceptions\OperationCancelledException;
use Digitalygo\Envai\Exceptions\ProtocolViolationException;
use Digitalygo\Envai\Exceptions\ServerException;
use Digitalygo\Envai\Exceptions\UnsupportedCapabilityException;
use Digitalygo\Envai\Exceptions\WaitTimeoutException;
use Digitalygo\Envai\Http\CancellationSource;
use Digitalygo\Envai\Http\HttpRequest;
use Digitalygo\Envai\Http\HttpResponse;
use Digitalygo\Envai\Models\Chat\DelegationAccepted;
use Digitalygo\Envai\Tests\Wiki\ContractTestTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * The deadline of a job waiter owns the outcome.
 *
 * A snapshot that arrives after the deadline never becomes a terminal
 * result, an in-flight read is bounded by the deadline and no remote
 * cancellation is ever sent. The scripted transport serves its responses
 * verbatim and ignores the cancellation token, so the deadline has to be
 * rechecked after the read; the loopback server of the in-flight case never
 * answers at all, so the transfer itself has to be bounded.
 *
 * The same single deadline and caller token own the capability negotiation
 * of the waiter: it is issued after the deadline exists, it is bounded by
 * what is left of it, and an answer that arrives late or after a
 * cancellation never starts a fresh polling budget.
 */
final class IndependentJobWaitTest extends TestCase
{
    private const CHAT = 'cht_01j5abcdefghjkmnpqrstvwxyz';

    private const TASK = 'cmpl_01j5abcdefghjkmnpqrstvwxy2';

    /** @var list<int> */
    private array $children = [];

    protected function tearDown(): void
    {
        foreach ($this->children as $pid) {
            @posix_kill($pid, SIGKILL);
            pcntl_waitpid($pid, $status);
        }
        $this->children = [];

        parent::tearDown();
    }

    private function capabilitiesResponse(bool $delegated = false): HttpResponse
    {
        return new HttpResponse(200, [
            'X-Envai-Contract-Version' => '3',
            'X-Envai-Extensions' => 'native-tasks-v1',
        ], (string) json_encode([
            'protocol_version' => 3,
            'contract_version' => 3,
            'supported_contract_versions' => [2, 3],
            'legacy_v2_mode' => 'historical_reads_replay_only',
            'families' => [],
            'event_types' => [],
            'tool_kinds' => [],
            'features' => [$delegated ? 'delegated_job_lifecycle' : 'independent_jobs'],
        ]));
    }

    private function snapshotResponse(string $status, bool $delegated = false): HttpResponse
    {
        return new HttpResponse(200, [
            'X-Envai-Contract-Version' => '3',
            'X-Envai-Extensions' => 'native-tasks-v1',
        ], (string) json_encode([
            'task_id' => self::TASK,
            'origin_turn_id' => $delegated ? 'cmpl_01j5abcdefghjkmnpqrstvwxyz' : '',
            'target_chat_id' => self::CHAT,
            'status' => $status,
        ]));
    }

    private function client(ContractTestTransport $transport): EnvaiClient
    {
        return new EnvaiClient(new EnvaiConfig(
            baseUrl: 'https://envai.example',
            apiKey: new SensitiveString('synthetic'),
            contractVersion: 3,
            nativeTasks: true,
        ), $transport);
    }

    public function test_terminal_snapshot_arriving_after_the_deadline_is_not_an_outcome(): void
    {
        $transport = new ContractTestTransport;
        $transport->responses = [$this->capabilitiesResponse(), $this->snapshotResponse('completed')];
        // The terminal read only completes well after the 120 ms deadline.
        $transport->onSend = static function (HttpRequest $request): void {
            if (str_contains($request->uri, '/tasks/')) {
                usleep(400_000);
            }
        };

        try {
            $this->client($transport)->chats()->waitForIndependentJob(self::CHAT, self::TASK, 0.12, 10);
            self::fail('A terminal snapshot that arrived after the deadline became an outcome.');
        } catch (WaitTimeoutException $exception) {
            self::assertStringContainsString('remote outcome remains unknown', $exception->getMessage());
        }

        self::assertCount(2, $transport->requests);
        foreach ($transport->requests as $request) {
            self::assertStringNotContainsString('/cancel', $request->uri);
        }
    }

    #[TestWith([true, 'capabilities', false])]
    #[TestWith([true, 'capabilities', true])]
    #[TestWith([true, 'tasks', false])]
    #[TestWith([true, 'tasks', true])]
    #[TestWith([false, 'tasks', false])]
    #[TestWith([false, 'tasks', true])]
    public function test_negotiation_and_poll_share_one_stop_boundary(bool $delegated, string $phase, bool $cancel): void
    {
        $source = new CancellationSource;
        $transport = new ContractTestTransport;
        $transport->responses = [$this->capabilitiesResponse($delegated), $this->snapshotResponse('completed', $delegated)];
        $transport->onSend = static function (HttpRequest $request) use ($phase, $cancel, $source): void {
            if ($phase === 'tasks' && str_contains($request->uri, '/capabilities')) {
                usleep(150_000);

                return;
            }
            // A 150 ms poll fits a fresh 240 ms budget but not the remainder.
            if ($cancel) {
                $source->cancel();
            } else {
                usleep($phase === 'tasks' ? 150_000 : 300_000);
            }
        };

        $chats = $this->client($transport)->chats();
        try {
            if ($delegated) {
                $receipt = new DelegationAccepted(self::TASK, self::CHAT, self::TASK);
                $chats->waitForDelegatedJob(self::CHAT, $receipt, null, 0.24, 10, $source);
            } else {
                $chats->waitForIndependentJob(self::CHAT, self::TASK, 0.24, 10, $source);
            }
            self::fail('A late or cancelled response became an outcome.');
        } catch (WaitTimeoutException|OperationCancelledException $error) {
            self::assertInstanceOf($cancel ? OperationCancelledException::class : WaitTimeoutException::class, $error);
        }
        $paths = ['/api/v1/atp/v3/capabilities'];
        if ($phase === 'tasks') {
            $paths[] = '/api/v1/atp/v3/chats/'.self::CHAT.'/tasks/'.self::TASK;
        }
        self::assertSame($paths, array_map(static fn (HttpRequest $request) => parse_url($request->uri, PHP_URL_PATH), $transport->requests));
        self::assertSame(array_fill(0, count($paths), 'GET'), array_column($transport->requests, 'method'));
    }

    /** @return iterable<string, array{bool, string, string}> */
    public static function failingResponses(): iterable
    {
        foreach (['independent' => false, 'delegated' => true] as $mode => $delegated) {
            foreach (['capability protocol', 'capability payload', 'capability HTTP', 'capability refusal', 'poll protocol', 'poll HTTP', 'poll identity'] as $failure) {
                foreach (['deadline', 'cancel', 'timely'] as $stop) {
                    yield "$mode $failure $stop" => [$delegated, $failure, $stop];
                }
            }
        }
    }

    #[DataProvider('failingResponses')]
    public function test_stop_precedes_response_errors(bool $delegated, string $failure, string $stop): void
    {
        $capabilities = $this->capabilitiesResponse($delegated);
        $headers = $capabilities->headers;
        [$response, $expected] = match ($failure) {
            'capability protocol' => [new HttpResponse(200, $headers, '{}'), ContractCompatibilityException::class],
            'capability payload' => [new HttpResponse(200, $headers, '{"protocol_version":3,"contract_version":3,"supported_contract_versions":[3],"features":false}'), \InvalidArgumentException::class],
            'capability HTTP' => [new HttpResponse(503, $headers, '{}'), ServerException::class],
            'capability refusal' => [$this->capabilitiesResponse(! $delegated), UnsupportedCapabilityException::class],
            'poll protocol' => [$this->snapshotResponse('blocked', $delegated), ProtocolViolationException::class],
            'poll HTTP' => [new HttpResponse(404, $headers, '{"error":{"type":"not_found","code":"task_unknown","message":"Missing"}}'), NotFoundException::class],
            'poll identity' => [$this->snapshotResponse('completed', ! $delegated), ProtocolViolationException::class],
        };
        $source = new CancellationSource;
        $transport = new ContractTestTransport;
        $poll = str_starts_with($failure, 'poll');
        $transport->responses = $poll ? [$capabilities, $response] : [$response];
        $transport->onSend = static function (HttpRequest $request) use ($source, $stop, $poll): void {
            if ($poll && str_contains($request->uri, '/capabilities')) {
                return;
            }
            if ($stop === 'cancel') {
                $source->cancel();
            } elseif ($stop === 'deadline') {
                usleep(150_000);
            }
        };

        $chats = $this->client($transport)->chats();
        $timeout = $stop === 'deadline' ? 0.1 : 5.0;
        try {
            if ($delegated) {
                $receipt = new DelegationAccepted(self::TASK, self::CHAT, self::TASK);
                $chats->waitForDelegatedJob(self::CHAT, $receipt, null, $timeout, 10, $source);
            } else {
                $chats->waitForIndependentJob(self::CHAT, self::TASK, $timeout, 10, $source);
            }
            self::fail('A failed response returned a snapshot.');
        } catch (EnvaiException|\InvalidArgumentException $error) {
            self::assertSame(match ($stop) {
                'cancel' => OperationCancelledException::class,
                'deadline' => WaitTimeoutException::class,
                'timely' => $expected,
            }, $error::class);
            if ($stop !== 'timely') {
                self::assertNull($error->getPrevious());
            } elseif ($error instanceof NotFoundException) {
                self::assertSame(404, $error->httpStatus);
                self::assertSame('task_unknown', $error->apiError?->code);
            } elseif ($error instanceof ServerException) {
                self::assertSame(503, $error->httpStatus);
            } elseif ($failure === 'poll identity') {
                self::assertStringContainsString('identity', $error->getMessage());
            }
        }
        self::assertSame($poll ? ['GET', 'GET'] : ['GET'], array_column($transport->requests, 'method'));
        self::assertStringEndsWith('/capabilities', $transport->requests[0]->uri);
        if ($poll) {
            self::assertStringEndsWith('/tasks/'.self::TASK, $transport->requests[1]->uri);
        }
    }

    /** @return iterable<string, array{bool, string, string, string}> */
    public static function stopOrders(): iterable
    {
        foreach (['independent' => false, 'delegated' => true] as $mode => $delegated) {
            foreach (['capability', 'poll'] as $phase) {
                foreach (['timeout-first', 'cancel-first', 'tie'] as $order) {
                    foreach (['success', 'failure', 'exception', 'error'] as $delivery) {
                        yield "$mode $phase $order $delivery" => [$delegated, $phase, $order, $delivery];
                    }
                }
            }
        }
    }

    #[DataProvider('stopOrders')]
    public function test_first_observed_stop_survives_delivery(bool $delegated, string $phase, string $order, string $delivery): void
    {
        $source = new CancellationSource;
        $transport = new ContractTestTransport;
        $poll = $phase === 'poll';
        $capability = $this->capabilitiesResponse($delegated);
        $response = match ($delivery) {
            'failure' => new HttpResponse(503, $capability->headers, '{}'),
            'exception' => new \RuntimeException('Custom transport failed.'),
            'error' => new \Error('Custom transport failed.'),
            'success' => $poll ? $this->snapshotResponse('completed', $delegated) : $capability,
        };
        $transport->responses = $poll ? [$capability, $response] : [$response];
        $expected = $order === 'timeout-first' ? WaitTimeoutException::class : OperationCancelledException::class;
        $observations = [];
        $transport->onSend = static function (HttpRequest $request) use ($poll, $order, $source, &$observations): void {
            if ($poll && str_ends_with($request->uri, '/capabilities')) {
                return;
            }
            $token = $request->cancellationToken;
            self::assertNotNull($token);
            $observations[] = $token->isCancelled();
            // A transfer can sample a stop before it unwinds. In the tie case
            // neither signal is inspected until both are present.
            if ($order === 'cancel-first') {
                $source->cancel();
                $observations[] = $token->isCancelled();
            }
            usleep(150_000);
            if ($order === 'timeout-first') {
                $observations[] = $token->isCancelled();
            }
            $source->cancel();
            $observations[] = $token->isCancelled();
            try {
                $token->throwIfCancelled();
            } catch (EnvaiException $stop) {
                $observations[] = $stop::class;
            }
            // Even a transport that ignores the stop cannot replace it.
        };

        $chats = $this->client($transport)->chats();
        try {
            if ($delegated) {
                $receipt = new DelegationAccepted(self::TASK, self::CHAT, self::TASK);
                $chats->waitForDelegatedJob(self::CHAT, $receipt, null, 0.1, 10, $source);
            } else {
                $chats->waitForIndependentJob(self::CHAT, self::TASK, 0.1, 10, $source);
            }
            self::fail('A local stop returned a snapshot.');
        } catch (WaitTimeoutException|OperationCancelledException $stop) {
            self::assertSame($expected, $stop::class);
            self::assertNull($stop->getPrevious());
        }
        self::assertSame($order === 'tie' ? [false, true, $expected] : [false, true, true, $expected], $observations);
        self::assertSame($poll ? ['GET', 'GET'] : ['GET'], array_column($transport->requests, 'method'));
        self::assertStringEndsWith('/capabilities', $transport->requests[0]->uri);
        if ($poll) {
            self::assertSame($transport->requests[0]->cancellationToken, $transport->requests[1]->cancellationToken);
            self::assertStringEndsWith('/tasks/'.self::TASK, $transport->requests[1]->uri);
        }
    }

    #[TestWith([false, false])]
    #[TestWith([false, true])]
    #[TestWith([true, false])]
    #[TestWith([true, true])]
    public function test_timely_transport_error_is_rethrown_unchanged(bool $delegated, bool $poll): void
    {
        $error = new \Error('Custom transport failed.');
        $transport = new ContractTestTransport;
        $transport->responses = $poll ? [$this->capabilitiesResponse($delegated), $error] : [$error];
        $chats = $this->client($transport)->chats();
        try {
            if ($delegated) {
                $receipt = new DelegationAccepted(self::TASK, self::CHAT, self::TASK);
                $chats->waitForDelegatedJob(self::CHAT, $receipt, null, 5, 10);
            } else {
                $chats->waitForIndependentJob(self::CHAT, self::TASK, 5, 10);
            }
            self::fail('A transport error returned a snapshot.');
        } catch (\Error $caught) {
            self::assertSame($error, $caught);
        }
        self::assertSame($poll ? ['GET', 'GET'] : ['GET'], array_column($transport->requests, 'method'));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_running_poll_reuses_the_original_wait_and_remote_cancellation_is_a_result(bool $delegated): void
    {
        $transport = new ContractTestTransport;
        $transport->responses = [
            $this->capabilitiesResponse($delegated),
            $this->snapshotResponse('running', $delegated),
            $this->snapshotResponse('cancelled', $delegated),
        ];
        $chats = $this->client($transport)->chats();
        $snapshot = $delegated
            ? $chats->waitForDelegatedJob(self::CHAT, new DelegationAccepted(self::TASK, self::CHAT, self::TASK), null, 5, 1)
            : $chats->waitForIndependentJob(self::CHAT, self::TASK, 5, 1);
        self::assertSame('cancelled', $snapshot->status->value);
        self::assertSame(['GET', 'GET', 'GET'], array_column($transport->requests, 'method'));
        $wait = $transport->requests[0]->cancellationToken;
        self::assertNotNull($wait);
        self::assertSame($wait, $transport->requests[1]->cancellationToken);
        self::assertSame($wait, $transport->requests[2]->cancellationToken);
    }

    public function test_in_flight_read_is_bounded_by_the_deadline(): void
    {
        $socket = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        self::assertIsResource($socket, 'Unable to bind the loopback server: '.$errstr);
        $baseUrl = 'http://'.stream_socket_get_name($socket, false);

        $pid = pcntl_fork();
        self::assertNotSame(-1, $pid, 'pcntl_fork() failed.');
        if ($pid === 0) {
            // The child serves the capability advertisement and then accepts
            // the task read without ever answering it.
            while (true) {
                $connection = @stream_socket_accept($socket, 0.2);
                if ($connection === false) {
                    continue;
                }
                $raw = '';
                while (! str_contains($raw, "\r\n\r\n")) {
                    $chunk = fread($connection, 8192);
                    if ($chunk === false || $chunk === '') {
                        break;
                    }
                    $raw .= $chunk;
                }
                if (str_contains(strtok($raw, "\r\n") ?: '', '/capabilities')) {
                    $body = (string) $this->capabilitiesResponse()->body;
                    $head = "HTTP/1.1 200 OK\r\n"
                        ."Content-Type: application/json\r\n"
                        ."X-Envai-Contract-Version: 3\r\n"
                        ."X-Envai-Extensions: native-tasks-v1\r\n"
                        .'Content-Length: '.strlen($body)."\r\n"
                        ."Connection: close\r\n\r\n";
                    @fwrite($connection, $head.$body);
                    @fclose($connection);

                    continue;
                }
                sleep(30);
            }
        }
        $this->children[] = $pid;

        $client = new EnvaiClient(new EnvaiConfig(
            baseUrl: $baseUrl,
            apiKey: new SensitiveString('synthetic'),
            contractVersion: 3,
            nativeTasks: true,
            connectTimeoutSeconds: 10,
            requestTimeoutSeconds: 10,
        ));

        $started = hrtime(true);
        try {
            $client->chats()->waitForIndependentJob(self::CHAT, self::TASK, 0.2, 10);
            self::fail('A stalled read was awaited past the deadline.');
        } catch (WaitTimeoutException) {
            $elapsed = (hrtime(true) - $started) / 1e9;
            // The configured request timeout is 10 seconds: only the waiter
            // deadline can end the read this early.
            self::assertLessThan(3.0, $elapsed, 'The in-flight read outlived the waiter deadline.');
        }
    }

    /**
     * Forks a loopback server that answers every accepted connection with
     * the handler and returns the base URL of that server.
     *
     * @param  \Closure(resource, string): void  $handler
     */
    private function serveLoopback(\Closure $handler): string
    {
        $socket = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        self::assertIsResource($socket, 'Unable to bind the loopback server: '.$errstr);
        $baseUrl = 'http://'.stream_socket_get_name($socket, false);

        $pid = pcntl_fork();
        self::assertNotSame(-1, $pid, 'pcntl_fork() failed.');
        if ($pid === 0) {
            while (true) {
                $connection = @stream_socket_accept($socket, 0.2);
                if ($connection === false) {
                    continue;
                }
                $raw = '';
                while (! str_contains($raw, "\r\n\r\n")) {
                    $chunk = fread($connection, 8192);
                    if ($chunk === false || $chunk === '') {
                        break;
                    }
                    $raw .= $chunk;
                }
                $handler($connection, $raw);
                @fclose($connection);
            }
        }
        $this->children[] = $pid;

        return $baseUrl;
    }

    /** Writes one JSON answer with the pinned acknowledgments. */
    private function answer($connection, HttpResponse $response): void
    {
        $body = (string) $response->body;
        $head = 'HTTP/1.1 '.$response->status." OK\r\n"
            ."Content-Type: application/json\r\n"
            ."X-Envai-Contract-Version: 3\r\n"
            ."X-Envai-Extensions: native-tasks-v1\r\n"
            .'Content-Length: '.strlen($body)."\r\n"
            ."Connection: close\r\n\r\n";
        @fwrite($connection, $head.$body);
    }

    public function test_a_capability_answer_after_the_deadline_never_starts_a_polling_budget(): void
    {
        $transport = new ContractTestTransport;
        $transport->responses = [$this->capabilitiesResponse(), $this->snapshotResponse('completed')];
        // The capability advertisement only completes after the 120 ms
        // deadline of the waiter.
        $transport->onSend = static function (HttpRequest $request): void {
            if (str_contains($request->uri, '/capabilities')) {
                usleep(400_000);
            }
        };

        try {
            $this->client($transport)->chats()->waitForIndependentJob(self::CHAT, self::TASK, 0.12, 10);
            self::fail('A late capability answer started a fresh polling budget.');
        } catch (WaitTimeoutException $exception) {
            self::assertStringContainsString('remote outcome remains unknown', $exception->getMessage());
        }

        // Only the advertisement: no task read and no remote cancellation.
        self::assertCount(1, $transport->requests);
        self::assertStringContainsString('/capabilities', $transport->requests[0]->uri);
    }

    public function test_a_capability_answer_after_caller_cancellation_never_starts_a_polling_budget(): void
    {
        $transport = new ContractTestTransport;
        $transport->responses = [$this->capabilitiesResponse(), $this->snapshotResponse('completed')];
        $source = new CancellationSource;
        $transport->onSend = static function (HttpRequest $request) use ($source): void {
            if (str_contains($request->uri, '/capabilities')) {
                $source->cancel();
            }
        };

        try {
            $this->client($transport)->chats()->waitForIndependentJob(self::CHAT, self::TASK, 5.0, 10, $source);
            self::fail('A cancelled capability answer started a fresh polling budget.');
        } catch (OperationCancelledException) {
            self::assertCount(1, $transport->requests);
            self::assertStringContainsString('/capabilities', $transport->requests[0]->uri);
        }
    }

    public function test_a_cancelled_caller_token_stops_the_waiter_before_the_capability_lookup(): void
    {
        $transport = new ContractTestTransport;
        $transport->responses = [$this->capabilitiesResponse()];
        $source = new CancellationSource;
        $source->cancel();

        try {
            $this->client($transport)->chats()->waitForIndependentJob(self::CHAT, self::TASK, 5.0, 10, $source);
            self::fail('A cancelled waiter issued a capability lookup.');
        } catch (OperationCancelledException) {
            self::assertSame([], $transport->requests);
        }
    }

    public function test_a_stalled_capability_answer_is_bounded_by_the_deadline(): void
    {
        $baseUrl = $this->serveLoopback(function ($connection, string $raw): void {
            if (str_contains(strtok($raw, "\r\n") ?: '', '/capabilities')) {
                sleep(30); // the advertisement never arrives

                return;
            }
            $this->answer($connection, $this->snapshotResponse('completed'));
        });

        $client = new EnvaiClient(new EnvaiConfig(
            baseUrl: $baseUrl,
            apiKey: new SensitiveString('synthetic'),
            contractVersion: 3,
            nativeTasks: true,
            connectTimeoutSeconds: 10,
            requestTimeoutSeconds: 10,
        ));

        $started = hrtime(true);
        try {
            $client->chats()->waitForIndependentJob(self::CHAT, self::TASK, 0.2, 10);
            self::fail('A stalled capability lookup was awaited past the deadline.');
        } catch (WaitTimeoutException) {
            $elapsed = (hrtime(true) - $started) / 1e9;
            // The configured request timeout is 10 seconds: only the waiter
            // deadline can end the lookup this early.
            self::assertLessThan(3.0, $elapsed, 'The capability lookup outlived the waiter deadline.');
        }
    }

    public function test_a_delayed_capability_answer_within_the_deadline_still_polls(): void
    {
        $baseUrl = $this->serveLoopback(function ($connection, string $raw): void {
            if (str_contains(strtok($raw, "\r\n") ?: '', '/capabilities')) {
                usleep(150_000); // a slow but in-time advertisement
                $this->answer($connection, $this->capabilitiesResponse());

                return;
            }
            $this->answer($connection, $this->snapshotResponse('completed'));
        });

        $client = new EnvaiClient(new EnvaiConfig(
            baseUrl: $baseUrl,
            apiKey: new SensitiveString('synthetic'),
            contractVersion: 3,
            nativeTasks: true,
            connectTimeoutSeconds: 10,
            requestTimeoutSeconds: 10,
        ));

        $snapshot = $client->chats()->waitForIndependentJob(self::CHAT, self::TASK, 5.0, 10);

        self::assertSame('completed', $snapshot->status->value);
    }
}
