<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Tests\Parity;

use Digitalygo\Envai\Client\EnvaiClient;
use Digitalygo\Envai\Configuration\EnvaiConfig;
use Digitalygo\Envai\Configuration\SensitiveString;
use Digitalygo\Envai\Contracts\CancellationToken;
use Digitalygo\Envai\Models\ApiKey\ApiKeyCreateRequest;
use Digitalygo\Envai\Models\Chat\ChatMessageRequest;
use Digitalygo\Envai\Models\Chat\DelegationAccepted;
use Digitalygo\Envai\Models\Chat\DelegationRequest;
use Digitalygo\Envai\Streaming\Atp\AtpEventDecoder;
use Digitalygo\Envai\Streaming\Events\AgentArtifactMutationEvent;
use Digitalygo\Envai\Streaming\Events\AgentTextDoneEvent;
use Digitalygo\Envai\Streaming\Events\AtpEvent;
use Digitalygo\Envai\Streaming\Events\ProtocolViolationEvent;
use Digitalygo\Envai\Streaming\Events\TaskEvent;
use Digitalygo\Envai\Streaming\Events\UnknownEvent;
use Digitalygo\Envai\Streaming\Sse\SseParser;
use Symfony\Component\Yaml\Yaml;

/**
 * Runs one case of the frozen shared parity corpus against a loopback server
 * through the real CurlTransport and returns what the SDK produced together
 * with every recorded outbound request and served response.
 */
final class ParityHarness
{
    /** @var list<array{id: string, method: string, pattern: string}>|null */
    private ?array $routes = null;

    private ?float $waitStartedAt = null;

    /** @var list<string> */
    private array $temporaryFiles = [];

    public function __construct(
        private readonly array $corpus,
        private readonly string $openApiPath,
    ) {}

    /**
     * @param  array<string, mixed>  $case
     * @return array{result: mixed, error: \Throwable|null, records: list<array<string, mixed>>, operation_ids: list<string>, base_url: string, wait_started_at: float|null}
     */
    public function run(array $case): array
    {
        $recordFile = tempnam(sys_get_temp_dir(), 'envai-parity-');
        if ($recordFile === false) {
            throw new \RuntimeException('Unable to create the parity record file.');
        }
        file_put_contents($recordFile, '');

        $server = new CorpusServer($case, $this->corpus, $recordFile);
        $baseUrl = $server->url();

        $pid = pcntl_fork();
        if ($pid === -1) {
            throw new \RuntimeException('pcntl_fork() failed.');
        }
        if ($pid === 0) {
            @fclose(STDOUT);
            @fclose(STDERR);
            $server->serve();
            exit(0);
        }

        $result = null;
        $error = null;
        try {
            try {
                $result = $this->invoke($case, $baseUrl, $recordFile);
            } catch (\Throwable $throwable) {
                $error = $throwable;
            }
        } finally {
            // The server defers SIGTERM during a gated terminal write.
            @posix_kill($pid, SIGTERM);
            pcntl_waitpid($pid, $status);
            $this->removeTemporaryFiles();
        }

        $records = $this->readRecords($recordFile);
        @unlink($recordFile);

        return [
            'result' => $result,
            'error' => $error,
            'records' => $records,
            'operation_ids' => array_map(fn (array $record): string => $this->operationId($record['request']), $records),
            'base_url' => $baseUrl,
            'wait_started_at' => $this->waitStartedAt,
        ];
    }

    /**
     * @param  array<string, mixed>  $case
     */
    private function invoke(array $case, string $baseUrl, string $recordFile): mixed
    {
        $client = $this->client($case, $baseUrl);
        $entry = $case['client']['entry'];
        $arguments = $this->arguments($case['client']['arguments'] ?? [], $case['client']['omit'] ?? []);
        $constants = $this->corpus['constants'];
        $harness = $case['harness'] ?? [];
        $timeoutSeconds = ((int) ($harness['timeout_ms'] ?? 5000)) / 1000;
        $pollMilliseconds = (int) ($harness['poll_interval_ms'] ?? 50);
        $token = isset($harness['cancel_after_task_reads'])
            ? new RecordedCancellationToken($recordFile, (int) $harness['cancel_after_task_reads'])
            : null;

        return match ($entry['kind']) {
            'operation' => $this->invokeOperation($client, (string) $entry['id'], $arguments, $constants),
            'stream' => $this->invokeStream($client, (string) $entry['id'], $arguments, $constants),
            'waiter' => $this->invokeWaiter($client, (string) $entry['mode'], $arguments, $constants, $timeoutSeconds, $pollMilliseconds, $token),
            default => throw new \LogicException('Unsupported corpus entry kind.'),
        };
    }

    /**
     * @param  array<string, mixed>  $case
     */
    private function client(array $case, string $baseUrl): EnvaiClient
    {
        $entry = $case['client']['entry'];
        $legacy = in_array($entry['id'] ?? null, ['getCapabilitiesLegacy', 'streamChatEventsLegacy'], true);
        $headers = $case['request']['headers'] ?? [];
        $native = false;
        foreach ($headers as $name => $value) {
            if (strtolower((string) $name) === 'x-envai-extensions' && $value === 'native-tasks-v1') {
                $native = true;
            }
        }

        return new EnvaiClient(new EnvaiConfig(
            baseUrl: $baseUrl,
            apiKey: new SensitiveString('envai_sk_synthetic_parity_key'),
            connectTimeoutSeconds: 5,
            requestTimeoutSeconds: 5,
            streamTimeoutSeconds: 5,
            contractVersion: $legacy ? 2 : 3,
            nativeTasks: $native && ! $legacy,
        ));
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @param  list<string>  $omit
     * @return array<string, mixed>
     */
    private function arguments(array $arguments, array $omit): array
    {
        $resolved = [];
        foreach ($arguments as $name => $value) {
            if (in_array($name, $omit, true)) {
                continue;
            }
            $resolved[$name] = $this->resolveConstants($value);
        }

        return $resolved;
    }

    private function resolveConstants(mixed $value): mixed
    {
        if (is_string($value) && str_starts_with($value, '$constants.')) {
            $name = substr($value, strlen('$constants.'));

            return $this->corpus['constants'][$name] ?? $value;
        }
        if (is_array($value)) {
            $resolved = [];
            foreach ($value as $key => $item) {
                $resolved[$key] = $this->resolveConstants($item);
            }

            return $resolved;
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @param  array<string, string>  $constants
     */
    private function invokeOperation(EnvaiClient $client, string $id, array $arguments, array $constants): mixed
    {
        return match ($id) {
            'createApiKey' => $client->apiKeys()->create(new ApiKeyCreateRequest((string) $arguments['name'])),
            'listApiKeys' => $client->apiKeys()->list(),
            'deleteApiKey' => $client->apiKeys()->delete((string) $arguments['api_key_id']),
            'uploadChatAttachment' => $client->attachments()->upload(
                (string) $arguments['workspace_id'],
                (string) $arguments['chat_id'],
                $this->file($arguments['file']),
                (string) $arguments['idempotency_key'],
                (string) ($arguments['file']['content_type'] ?? 'application/octet-stream'),
                isset($arguments['mode']) ? (string) $arguments['mode'] : null,
            ),
            'sendChatMessage' => $client->chats()->sendMessage(
                (string) $arguments['chat_id'],
                new ChatMessageRequest(
                    (string) $arguments['message'],
                    array_map('strval', $arguments['attachment_ids'] ?? []),
                    anonymize: array_key_exists('anonymize', $arguments) ? (bool) $arguments['anonymize'] : null,
                    dictionary: isset($arguments['dictionary']) ? $arguments['dictionary'] : null,
                ),
                isset($arguments['idempotency_key']) ? (string) $arguments['idempotency_key'] : null,
            ),
            'recoverChatDictionary' => $client->chats()->recoverDictionary(
                (string) $arguments['chat_id'],
                isset($arguments['turn_id']) ? (string) $arguments['turn_id'] : null,
            ),
            'getCapabilities' => $client->capabilities()->getCapabilities(),
            'getCapabilitiesLegacy' => $client->capabilities()->getCapabilitiesLegacy(),
            'listWorkspaces' => $client->workspaces()->list(isset($arguments['project_id']) ? (string) $arguments['project_id'] : null),
            default => throw new \LogicException('Unsupported corpus operation '.$id),
        };
    }

    /**
     * Opens the public stream operation and decodes every delivered frame.
     *
     * The corpus models the wire and the decode of one scripted stream
     * answer, so the connection is opened through the operation wrapper and
     * decoded with the public ATP decoder. The replay policy of
     * ChatEventStream (which reopens the stream on a sequence gap) is a
     * separate behaviour and would issue an extra request the corpus does
     * not script.
     *
     * @param  array<string, mixed>  $arguments
     * @param  array<string, string>  $constants
     * @return list<AtpEvent>
     */
    private function invokeStream(EnvaiClient $client, string $id, array $arguments, array $constants): array
    {
        $chatId = (string) $arguments['chat_id'];
        $after = (int) ($arguments['after'] ?? 0);
        $legacy = $id === 'streamChatEventsLegacy';

        $connection = $legacy
            ? $client->chats()->openLegacyEventStream($chatId, $after)
            : $client->chats()->openEventStream($chatId, $after);

        $parser = new SseParser;
        $decoder = new AtpEventDecoder($legacy ? 2 : 3);
        $events = [];
        try {
            while (($chunk = $connection->read()) !== null) {
                $parser->feed($chunk);
                while (($frame = $parser->nextFrame()) !== null) {
                    $events[] = $decoder->decode($frame->data);
                }
            }
            $parser->finishInput();
            while (($frame = $parser->nextFrame()) !== null) {
                $events[] = $decoder->decode($frame->data);
            }
        } finally {
            $connection->close();
        }

        return $events;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @param  array<string, string>  $constants
     */
    private function invokeWaiter(EnvaiClient $client, string $mode, array $arguments, array $constants, float $timeoutSeconds, int $pollMilliseconds, ?CancellationToken $token): mixed
    {
        $this->waitStartedAt = hrtime(true) / 1e9;
        if ($mode === 'independent') {
            return $client->chats()->waitForIndependentJob(
                (string) $arguments['chat_id'],
                (string) $arguments['task_id'],
                $timeoutSeconds,
                $pollMilliseconds,
                $token,
            );
        }

        $receipt = $arguments['receipt'];
        $request = $arguments['request'] ?? null;
        $delegation = $request === null ? null : new DelegationRequest(
            $constants['workspace_id'],
            'evt_'.$constants['origin_turn_id'],
            (string) $request['origin_turn_id'],
            (string) $receipt['target_chat_id'],
            'parity delegated prompt',
        );

        return $client->chats()->waitForDelegatedJob(
            (string) $arguments['chat_id'],
            new DelegationAccepted((string) $receipt['task_id'], (string) $receipt['target_chat_id'], (string) $receipt['turn_id']),
            $delegation,
            $timeoutSeconds,
            $pollMilliseconds,
            $token,
        );
    }

    /**
     * Creates the upload file of a case. The file is removed when the case
     * finished; no process wide shutdown hook is registered, so a forked test
     * server worker never inherits one.
     *
     * @param  array<string, mixed>  $file
     */
    private function file(array $file): string
    {
        $directory = sys_get_temp_dir().'/envai-parity-files-'.bin2hex(random_bytes(6));
        if (! mkdir($directory, 0o700) && ! is_dir($directory)) {
            throw new \RuntimeException('Unable to create the parity upload directory.');
        }
        $path = $directory.'/'.basename((string) $file['filename']);
        file_put_contents($path, str_repeat('a', (int) $file['bytes']));
        $this->temporaryFiles[] = $path;

        return $path;
    }

    private function removeTemporaryFiles(): void
    {
        foreach ($this->temporaryFiles as $path) {
            @unlink($path);
            @rmdir(dirname($path));
        }
        $this->temporaryFiles = [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function readRecords(string $recordFile): array
    {
        $records = [];
        foreach (explode("\n", (string) file_get_contents($recordFile)) as $line) {
            if (trim($line) === '') {
                continue;
            }
            $decoded = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            if (is_array($decoded)) {
                $records[] = $decoded;
            }
        }

        return $records;
    }

    /**
     * Maps a recorded request to the operation id of the pinned OpenAPI
     * document.
     *
     * @param  array<string, mixed>  $request
     */
    public function operationId(array $request): string
    {
        $path = (string) $request['path'];
        $path = str_starts_with($path, '/api/v1') ? substr($path, strlen('/api/v1')) : $path;
        $method = strtoupper((string) $request['method']);
        foreach ($this->routes() as $route) {
            if ($route['method'] === $method && preg_match($route['pattern'], $path) === 1) {
                return $route['id'];
            }
        }

        return 'unknown';
    }

    /**
     * @return list<array{id: string, method: string, pattern: string}>
     */
    private function routes(): array
    {
        if ($this->routes !== null) {
            return $this->routes;
        }
        $spec = Yaml::parseFile($this->openApiPath);
        $routes = [];
        foreach ($spec['paths'] ?? [] as $path => $methods) {
            foreach ($methods as $method => $operation) {
                if (! is_array($operation) || ! isset($operation['operationId'])) {
                    continue;
                }
                // preg_quote escapes the braces, so the placeholder pattern has
                // to consume the escaping backslashes as well.
                $pattern = preg_replace('/\\\\\{(.+?)\\\\\}/', '([^/]+)', preg_quote((string) $path, '~'));
                $routes[] = ['id' => (string) $operation['operationId'], 'method' => strtoupper((string) $method), 'pattern' => '~^'.$pattern.'$~D'];
            }
        }
        $this->routes = $routes;

        return $routes;
    }

    /**
     * Normalizes a decoded SDK result into the language neutral shape the
     * corpus asserts on.
     *
     * @return array<string, mixed>|list<array<string, mixed>>
     */
    public function normalize(mixed $result): array
    {
        if (is_array($result)) {
            return array_map(fn (mixed $event): array => $this->normalizeEvent($event), $result);
        }
        if ($result instanceof AtpEvent) {
            return $this->normalizeEvent($result);
        }
        if (is_object($result) && method_exists($result, 'toArray')) {
            /** @var array<string, mixed> $array */
            $array = $result->toArray();

            return $array;
        }

        return ['value' => $result];
    }

    /**
     * @return array<string, mixed>
     */
    public function normalizeEvent(mixed $event): array
    {
        if (! $event instanceof AtpEvent) {
            return ['value' => $event];
        }
        $envelope = $event->envelope;
        $agent = $envelope->agent;

        return [
            'type' => $envelope->type,
            'v' => $envelope->v,
            'id' => $envelope->id,
            'seq' => $envelope->seq,
            'ts' => $envelope->ts,
            'chat_id' => $envelope->chatId,
            'turn_id' => $envelope->turnId,
            'agent' => $agent === null ? null : [
                'instance_id' => $agent->instanceId,
                'name' => $agent->name,
                'role' => $agent->role,
                'parent_id' => $agent->parentId,
            ],
            'data' => $this->eventData($event),
            'typed' => ! $event instanceof UnknownEvent && ! $event instanceof ProtocolViolationEvent,
            'inner_typed_event' => $event instanceof TaskEvent ? $event->innerEvent?->envelope->type : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function eventData(AtpEvent $event): array
    {
        if ($event instanceof AgentArtifactMutationEvent) {
            return ['artifact_id' => $event->artifactId, 'path' => $event->path, 'operation' => $event->operation] + $event->extra;
        }
        if ($event instanceof TaskEvent) {
            $inner = $event->innerEvent !== null ? $this->eventData($event->innerEvent) : $event->eventPayload->toArray();

            return [
                'task_id' => $event->taskId,
                'origin_turn_id' => $event->originTurnId,
                'event_type' => $event->eventType,
                'event_payload' => $inner,
            ] + $event->extra;
        }
        if ($event instanceof AgentTextDoneEvent) {
            return ['text' => $event->text] + $event->extra;
        }
        if ($event instanceof UnknownEvent) {
            return $event->data->toArray();
        }

        $raw = $event->raw()['data'] ?? [];

        return is_array($raw) ? $raw : [];
    }
}
