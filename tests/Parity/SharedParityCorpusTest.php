<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Tests\Parity;

use Digitalygo\Envai\Exceptions\ApiException;
use Digitalygo\Envai\Exceptions\ContractCompatibilityException;
use Digitalygo\Envai\Exceptions\OperationCancelledException;
use Digitalygo\Envai\Exceptions\ProtocolVersionException;
use Digitalygo\Envai\Exceptions\ProtocolViolationException;
use Digitalygo\Envai\Exceptions\UnsupportedCapabilityException;
use Digitalygo\Envai\Exceptions\WaitTimeoutException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Runs the frozen shared parity corpus (53 named cases) against a loopback
 * harness through the real CurlTransport.
 *
 * Every case asserts the recorded outbound wire (request assertions, allowed
 * and forbidden operations, task read and request budgets, zero unintended
 * requests) and the decoded SDK outcome (matched values, present and absent
 * fields, decoded events and the error category with its fields).
 */
final class SharedParityCorpusTest extends TestCase
{
    private const CORPUS_PATH = __DIR__.'/../fixtures/parity/sdk-parity-accepted.json';

    private const CORPUS_SHA256 = 'fd3f1f8f276dea9e20c39db7bac8ddc645df4af627196083d9724f7b89043e02';

    private const OPENAPI_PATH = __DIR__.'/../../docs/openapi.yaml';

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function cases(): array
    {
        $corpus = self::corpus();
        $cases = [];
        foreach ($corpus['cases'] as $case) {
            $cases[$case['id']] = [$case];
        }

        return $cases;
    }

    /** @return array<string, mixed> */
    private static function corpus(): array
    {
        $decoded = json_decode((string) file_get_contents(self::CORPUS_PATH), true, 512, JSON_THROW_ON_ERROR);

        return $decoded;
    }

    public static function receiptSnapshots(): array
    {
        return [
            'empty origin' => ['', 'matching', false],
            'missing origin' => [null, 'matching', false],
            'nonempty origin' => ['cmpl_01j5abcdefghjkmnpqrstvwxyz', 'matching', true],
            'omitted target' => ['cmpl_01j5abcdefghjkmnpqrstvwxyz', 'omitted', true],
            'conflicting target' => ['cmpl_01j5abcdefghjkmnpqrstvwxyz', 'conflicting', false],
        ];
    }

    #[DataProvider('receiptSnapshots')]
    public function test_receipt_only_resume_with_both_capabilities(?string $origin, string $target, bool $valid): void
    {
        $corpus = self::corpus();
        $corpus['capability_documents']['isolated_delegated_only']['features'] = ['independent_jobs', 'delegated_job_lifecycle'];
        [$case] = self::cases()['delegated.poll.resume_without_request'];
        $snapshot = &$case['routes'][1]['responses'][0]['body'];
        if ($origin === null) {
            unset($snapshot['origin_turn_id']);
        } else {
            $snapshot['origin_turn_id'] = $origin;
        }
        if ($target === 'omitted') {
            unset($snapshot['target_chat_id']);
        } elseif ($target === 'conflicting') {
            $snapshot['target_chat_id'] = $corpus['constants']['chat_id'];
        }

        $run = (new ParityHarness($corpus, self::OPENAPI_PATH))->run($case);
        self::assertSame(['getCapabilities', 'getDetachedTask'], $run['operation_ids']);
        self::assertSame(['GET', 'GET'], array_column(array_column($run['records'], 'request'), 'method'));
        self::assertSame('/api/v1'.$case['request']['path'], $run['records'][1]['request']['target']);
        if ($valid) {
            self::assertNull($run['error']);
            self::assertSame('completed', $run['result']->status->value);
            self::assertSame($origin, $run['result']->originTurnId);
        } else {
            self::assertInstanceOf(ProtocolViolationException::class, $run['error']);
            self::assertNull($run['result']);
        }
    }

    public function test_frozen_corpus_is_byte_exact_and_complete(): void
    {
        self::assertSame(self::CORPUS_SHA256, hash_file('sha256', self::CORPUS_PATH));
        $corpus = self::corpus();
        self::assertSame('sdk-parity-accepted', $corpus['corpus_id']);
        self::assertSame('942e61b745914617d2c146ace2a4b311850729f7', $corpus['server_pin']);
        self::assertTrue($corpus['frozen']);
        self::assertCount(53, $corpus['cases']);
        self::assertSame(array_keys(self::cases()), array_map(static fn (array $case): string => $case['id'], $corpus['cases']));
    }

    /**
     * @param  array<string, mixed>  $case
     */
    #[DataProvider('cases')]
    public function test_case(array $case): void
    {
        $harness = new ParityHarness(self::corpus(), self::OPENAPI_PATH);
        $run = $harness->run($case);
        $records = $run['records'];

        foreach ($records as $record) {
            self::assertArrayNotHasKey('unscripted', $record['response'], $case['id'].': an unscripted request was sent to '.$record['request']['method'].' '.$record['request']['path']);
        }

        if ($case['id'] === 'independent.timeout.terminal_after_deadline') {
            self::assertSame(['getCapabilities', 'getDetachedTask', 'getDetachedTask'], $run['operation_ids']);
            self::assertSame('running', $records[1]['response']['task_status']);
            $terminal = $records[2]['response'];
            self::assertSame('completed', $terminal['task_status']);
            $budget = $case['harness']['timeout_ms'] / 1000;
            self::assertLessThan($run['wait_started_at'] + $budget, $terminal['received_at']);
            self::assertGreaterThanOrEqual($terminal['received_at'] + $budget, $terminal['write_attempt_at']);
            self::assertInstanceOf(WaitTimeoutException::class, $run['error']);
            self::assertNull($run['result']);
        }

        $this->assertWire($case, $run);
        $this->assertRequest($case, $records);

        if (($case['expect']['outcome'] ?? null) === 'error') {
            $this->assertError($case, $run);

            return;
        }

        self::assertNull($run['error'], $case['id'].': unexpected failure '.$run['error']?->getMessage());
        $normalized = $harness->normalize($run['result']);
        $this->assertOutcome($case, $normalized, $records);
    }

    /**
     * @param  array<string, mixed>  $case
     * @param  array<string, mixed>  $run
     */
    private function assertWire(array $case, array $run): void
    {
        $wire = $case['expect']['wire'] ?? null;
        if ($wire === null) {
            return;
        }
        $ids = $run['operation_ids'];

        if ($wire['zero_wire'] ?? false) {
            self::assertSame([], $ids, $case['id'].': the SDK must not send any request');
        }
        if (isset($wire['allowed_operations'])) {
            foreach ($ids as $id) {
                self::assertContains($id, $wire['allowed_operations'], $case['id'].': operation '.$id.' is not allowed');
            }
        }
        foreach ($wire['forbidden_operations'] ?? [] as $forbidden) {
            self::assertNotContains($forbidden, $ids, $case['id'].': forbidden operation '.$forbidden.' was sent');
        }
        if (isset($wire['max_task_reads'])) {
            $reads = count(array_filter($ids, static fn (string $id): bool => $id === 'getDetachedTask'));
            self::assertLessThanOrEqual((int) $wire['max_task_reads'], $reads, $case['id'].': task read budget exceeded');
        }
        if (isset($wire['max_requests'])) {
            self::assertLessThanOrEqual((int) $wire['max_requests'], count($ids), $case['id'].': request budget exceeded');
        }
    }

    /**
     * @param  array<string, mixed>  $case
     * @param  list<array<string, mixed>>  $records
     */
    private function assertRequest(array $case, array $records): void
    {
        $request = $case['request'] ?? null;
        if ($request === null || ($request['assertions'] ?? []) === []) {
            return;
        }
        $recorded = $this->findRecord($request, $records);
        self::assertNotNull($recorded, $case['id'].': the expected request was not sent');

        foreach ($request['assertions'] as $assertion) {
            $kind = $assertion['kind'];
            $name = $assertion['name'] ?? $assertion['pointer'] ?? '';
            switch ($kind) {
                case 'header_present':
                    self::assertArrayHasKey(strtolower((string) $name), $recorded['request']['headers'], $case['id']);
                    break;
                case 'header_absent':
                    self::assertArrayNotHasKey(strtolower((string) $name), $recorded['request']['headers'], $case['id']);
                    break;
                case 'header_equals':
                    self::assertSame((string) $assertion['value'], $recorded['request']['headers'][strtolower((string) $name)][0] ?? null, $case['id'].' header '.$name);
                    break;
                case 'query_present':
                    self::assertArrayHasKey((string) $name, $recorded['request']['query'], $case['id']);
                    break;
                case 'query_absent':
                    self::assertArrayNotHasKey((string) $name, $recorded['request']['query'], $case['id']);
                    break;
                case 'query_equals':
                    self::assertSame((string) $assertion['value'], (string) ($recorded['request']['query'][$name] ?? ''), $case['id'].' query '.$name);
                    break;
                case 'multipart_part_present':
                    self::assertArrayHasKey((string) $name, $this->multipart($recorded['request']), $case['id'].' multipart '.$name);
                    break;
                case 'multipart_part_absent':
                    self::assertArrayNotHasKey((string) $name, $this->multipart($recorded['request']), $case['id'].' multipart '.$name);
                    break;
                case 'multipart_part_equals':
                    self::assertSame((string) $assertion['value'], $this->multipart($recorded['request'])[$name]['value'] ?? null, $case['id'].' multipart '.$name);
                    break;
                case 'json_field_present':
                    self::assertTrue($this->pointerExists($recorded['request']['body'], (string) $assertion['pointer']), $case['id'].' pointer '.$assertion['pointer']);
                    break;
                case 'json_field_absent':
                    self::assertFalse($this->pointerExists($recorded['request']['body'], (string) $assertion['pointer']), $case['id'].' pointer '.$assertion['pointer']);
                    break;
                case 'json_field_equals':
                    self::assertSame($assertion['value'], $this->pointerValue($recorded['request']['body'], (string) $assertion['pointer']), $case['id'].' pointer '.$assertion['pointer']);
                    break;
                default:
                    self::fail($case['id'].': unsupported assertion kind '.$kind);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $case
     * @param  array<string, mixed>  $run
     */
    private function assertError(array $case, array $run): void
    {
        $expected = $case['expect']['error'];
        $error = $run['error'];
        self::assertInstanceOf(\Throwable::class, $error, $case['id'].': expected an error outcome');
        self::assertSame($expected['category'], $this->category($error), $case['id'].': '.$error::class.' '.$error->getMessage());

        if ($expected['must_not_send_request'] ?? false) {
            self::assertSame([], $run['operation_ids'], $case['id'].': a locally refused operation must not reach the wire');
        }
        if (isset($expected['http_status'])) {
            self::assertInstanceOf(ApiException::class, $error, $case['id']);
            self::assertSame((int) $expected['http_status'], $error->httpStatus, $case['id']);
        }
        if (isset($expected['error_type'])) {
            self::assertInstanceOf(ApiException::class, $error, $case['id']);
            self::assertSame($expected['error_type'], $error->apiError?->type, $case['id']);
        }
        if (isset($expected['error_code'])) {
            self::assertInstanceOf(ApiException::class, $error, $case['id']);
            self::assertSame($expected['error_code'], $error->apiError?->code, $case['id']);
        }
        if (isset($expected['reason'])) {
            self::assertStringContainsString($this->normalizeReason($expected['reason']), $this->normalizeReason($error->getMessage()), $case['id']);
        }
        if ($expected['outcome_unknown'] ?? false) {
            self::assertNull($run['result'], $case['id'].': an unknown outcome must not report a terminal snapshot');
            self::assertNotContains('cancelDetachedTask', $run['operation_ids'], $case['id'].': no remote cancellation may be sent');
        }
        if (isset($expected['classification'])) {
            self::assertInstanceOf(ApiException::class, $error, $case['id']);
            self::assertSame($expected['classification'], $error->apiError?->type, $case['id'].': classification');
        }
        foreach ($expected['must_not_surface'] ?? [] as $field) {
            $this->assertNotSurfaced($case, $error, (string) $field);
        }
    }

    /**
     * A field listed in must_not_surface must never reach the caller: it is
     * absent from the surfaced error and its raw scripted value appears
     * neither in the message, nor in the exception context, nor in a
     * previous chain.
     *
     * @param  array<string, mixed>  $case
     */
    private function assertNotSurfaced(array $case, \Throwable $error, string $field): void
    {
        $raw = $this->scriptedErrorValue($case, $field);
        $apiError = $error instanceof ApiException ? $error->apiError : null;
        $surfaced = match ($field) {
            'error.code' => $apiError?->code,
            'error.message' => $apiError?->message,
            'error.details' => $apiError?->details,
            default => self::fail($case['id'].': unsupported must_not_surface field '.$field),
        };

        if ($raw === null) {
            // The scripted envelope carries no such field: the SDK must not
            // invent one either.
            self::assertNull($surfaced, $case['id'].': '.$field.' must not be surfaced');

            return;
        }

        // The response field itself never reaches the caller; an SDK owned
        // static message or classification may still be present.
        self::assertNotSame($raw, $surfaced, $case['id'].': raw '.$field.' was surfaced');
        if (! is_string($raw) || $raw === '') {
            return;
        }
        self::assertStringNotContainsString($raw, (string) (is_scalar($surfaced) ? $surfaced : json_encode($surfaced)), $case['id'].': raw '.$field.' leaked into the surfaced error');
        self::assertStringNotContainsString($raw, $error->getMessage(), $case['id'].': raw '.$field.' leaked into the message');
        self::assertStringNotContainsString($raw, (string) json_encode($error->context()), $case['id'].': raw '.$field.' leaked into the context');
        self::assertNull($error->getPrevious(), $case['id'].': a sanitized error must not chain the untrusted failure');
    }

    /**
     * Reads error.<field> from the scripted error envelope of the case.
     *
     * @param  array<string, mixed>  $case
     */
    private function scriptedErrorValue(array $case, string $field): mixed
    {
        $name = substr($field, strlen('error.'));
        foreach ($case['routes'] ?? [] as $route) {
            foreach ($route['responses'] ?? [] as $response) {
                $body = $response['body'] ?? null;
                if (is_array($body) && is_array($body['error'] ?? null) && array_key_exists($name, $body['error'])) {
                    return $body['error'][$name];
                }
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $case
     * @param  array<string, mixed>|list<array<string, mixed>>  $normalized
     * @param  list<array<string, mixed>>  $records
     */
    private function assertOutcome(array $case, array $normalized, array $records): void
    {
        $expect = $case['expect'];

        foreach ($expect['match'] ?? [] as $match) {
            self::assertSame($match['equals'], $this->path($normalized, (string) $match['path']), $case['id'].' match '.$match['path']);
        }
        foreach ($expect['present'] ?? [] as $path) {
            self::assertTrue($this->pathExists($normalized, (string) $path), $case['id'].' present '.$path);
        }
        foreach ($expect['absent'] ?? [] as $path) {
            self::assertFalse($this->pathExists($normalized, (string) $path), $case['id'].' absent '.$path);
        }

        if (isset($expect['events'])) {
            self::assertIsArray($normalized);
            foreach ($expect['events'] as $expectedEvent) {
                $event = $normalized[$expectedEvent['index']] ?? null;
                self::assertIsArray($event, $case['id'].': missing decoded event '.$expectedEvent['index']);
                self::assertSame($expectedEvent['typed'], $event['typed'], $case['id'].': typed flag of event '.$expectedEvent['index']);
                if (array_key_exists('inner_typed_event', $expectedEvent)) {
                    self::assertSame($expectedEvent['inner_typed_event'], $event['inner_typed_event'], $case['id'].': inner typed event');
                }
                foreach ($expectedEvent['match'] ?? [] as $match) {
                    self::assertSame($match['equals'], $this->path($event, (string) $match['path']), $case['id'].' event match '.$match['path']);
                }
            }
        }

        foreach ($expect['response_headers'] ?? [] as $header) {
            $recorded = $this->findRecord($case['request'], $records);
            self::assertNotNull($recorded, $case['id'].': the expected request was not sent');
            $name = strtolower((string) $header['name']);
            $values = [];
            foreach ($recorded['response']['headers'] as $key => $value) {
                if (strtolower((string) $key) === $name) {
                    $values[] = (string) $value;
                }
            }
            self::assertSame([(string) $header['equals']], $values, $case['id'].' response header '.$header['name']);
        }
    }

    private function category(\Throwable $error): string
    {
        return match (true) {
            $error instanceof \LogicException => 'local_unsupported',
            $error instanceof WaitTimeoutException => 'timeout',
            $error instanceof OperationCancelledException => 'cancelled',
            $error instanceof ApiException => 'api',
            $error instanceof ContractCompatibilityException => 'compatibility',
            $error instanceof UnsupportedCapabilityException => 'compatibility',
            $error instanceof ProtocolVersionException => 'compatibility',
            $error instanceof ProtocolViolationException => 'protocol',
            default => 'other',
        };
    }

    private function normalizeReason(string $reason): string
    {
        return strtolower(trim(rtrim($reason, '.')));
    }

    /**
     * @param  array<string, mixed>  $request
     * @param  list<array<string, mixed>>  $records
     * @return array<string, mixed>|null
     */
    private function findRecord(array $request, array $records): ?array
    {
        $path = (string) $request['path'];
        foreach ($records as $record) {
            $recordedPath = (string) $record['request']['path'];
            $recordedPath = str_starts_with($recordedPath, '/api/v1') ? substr($recordedPath, strlen('/api/v1')) : $recordedPath;
            if (strtoupper((string) $record['request']['method']) === strtoupper((string) $request['method']) && $recordedPath === $path) {
                return $record;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $request
     * @return array<string, array{value: string|null, filename: string|null, content_type: string|null}>
     */
    private function multipart(array $request): array
    {
        $contentType = $request['headers']['content-type'][0] ?? '';
        if (! preg_match('/boundary=(.+)$/', (string) $contentType, $match)) {
            return [];
        }
        $boundary = '--'.trim($match[1]);
        $parts = [];
        foreach (explode($boundary, (string) $request['body']) as $chunk) {
            $chunk = ltrim($chunk, "\r\n");
            if ($chunk === '' || str_starts_with($chunk, '--')) {
                continue;
            }
            [$head, $value] = array_pad(explode("\r\n\r\n", $chunk, 2), 2, '');
            $name = null;
            $filename = null;
            $type = null;
            foreach (explode("\r\n", $head) as $line) {
                if (stripos($line, 'content-disposition:') === 0) {
                    if (preg_match('/name="([^"]+)"/', $line, $found)) {
                        $name = $found[1];
                    }
                    if (preg_match('/filename="([^"]+)"/', $line, $found)) {
                        $filename = $found[1];
                    }
                }
                if (stripos($line, 'content-type:') === 0) {
                    $type = trim(substr($line, strlen('content-type:')));
                }
            }
            if ($name !== null) {
                $parts[$name] = ['value' => rtrim($value, "\r\n"), 'filename' => $filename, 'content_type' => $type];
            }
        }

        return $parts;
    }

    private function pointerExists(string $body, string $pointer): bool
    {
        $decoded = json_decode($body, true);
        $node = $decoded;
        foreach (array_filter(explode('/', $pointer), static fn (string $segment): bool => $segment !== '') as $segment) {
            if (! is_array($node) || ! array_key_exists($segment, $node)) {
                return false;
            }
            $node = $node[$segment];
        }

        return true;
    }

    private function pointerValue(string $body, string $pointer): mixed
    {
        $node = json_decode($body, true);
        foreach (array_filter(explode('/', $pointer), static fn (string $segment): bool => $segment !== '') as $segment) {
            if (! is_array($node) || ! array_key_exists($segment, $node)) {
                return null;
            }
            $node = $node[$segment];
        }

        return $node;
    }

    /**
     * @param  array<string, mixed>|list<array<string, mixed>>  $node
     */
    private function pathExists(array $node, string $path): bool
    {
        foreach ($this->segments($path) as $segment) {
            if (! is_array($node) || ! $this->hasSegment($node, $segment)) {
                return false;
            }
            $node = $this->segment($node, $segment);
        }

        return true;
    }

    /**
     * @param  array<string, mixed>|list<array<string, mixed>>  $node
     */
    private function path(array $node, string $path): mixed
    {
        foreach ($this->segments($path) as $segment) {
            if (! is_array($node) || ! $this->hasSegment($node, $segment)) {
                return null;
            }
            $node = $this->segment($node, $segment);
        }

        return $node;
    }

    /**
     * A segment is matched verbatim first (dictionary placeholders such as
     * `[FULLNAME_1]` keep their brackets) and without brackets second.
     *
     * @param  array<string, mixed>|list<array<string, mixed>>  $node
     */
    private function hasSegment(array $node, string $segment): bool
    {
        return array_key_exists($segment, $node) || array_key_exists(trim($segment, '[]'), $node);
    }

    /**
     * @param  array<string, mixed>|list<array<string, mixed>>  $node
     */
    private function segment(array $node, string $segment): mixed
    {
        return array_key_exists($segment, $node) ? $node[$segment] : $node[trim($segment, '[]')];
    }

    /** @return list<string> */
    private function segments(string $path): array
    {
        return explode('.', $path);
    }
}
