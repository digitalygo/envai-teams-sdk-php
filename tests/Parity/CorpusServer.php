<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Tests\Parity;

/**
 * Loopback HTTP server for one shared parity case.
 *
 * The server runs in a forked child process while the test exercises the real
 * CurlTransport in the parent. It serves the scripted routes of one case in
 * order, records every outbound request (method, path, query, headers, body)
 * together with the response it served, and answers `Connection: close` so
 * every request is a distinct connection. A request that matches no route is
 * recorded as unscripted and answered with a 599 that can never be mistaken
 * for a scripted answer.
 *
 * Scripted headers, bodies and status codes are served verbatim: no
 * acknowledgment is added, mirrored or removed and no query is rewritten. A
 * response marked `after_deadline` is held back until the waiter deadline of
 * the case has elapsed on that same connection.
 */
final class CorpusServer
{
    /** @var resource|null */
    private $socket;

    /** @var array<string, int> */
    private array $served = [];

    public function __construct(
        private readonly array $case,
        private readonly array $corpus,
        private readonly string $recordFile,
    ) {
        $socket = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($socket === false) {
            throw new \RuntimeException(sprintf('Unable to bind the parity server: %s (%d)', $errstr, $errno));
        }
        $this->socket = $socket;
    }

    public function url(): string
    {
        return 'http://'.stream_socket_get_name($this->socket, false);
    }

    /**
     * Accepts and serves connections until the parent stops the process.
     */
    public function serve(): void
    {
        while (true) {
            $connection = @stream_socket_accept($this->socket, 0.2);
            if ($connection === false) {
                continue; // idle tick; the parent terminates this process
            }
            stream_set_timeout($connection, 10);
            try {
                $request = $this->readRequest($connection);
                if ($request !== null) {
                    $this->handle($connection, $request);
                }
            } finally {
                @fclose($connection);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $request
     */
    private function handle($connection, array $request): void
    {
        $path = $this->stripPrefix((string) $request['path']);
        $method = strtoupper((string) $request['method']);
        $route = null;
        foreach ($this->case['routes'] ?? [] as $candidate) {
            if (strtoupper((string) $candidate['method']) === $method && (string) $candidate['path'] === $path) {
                $route = $candidate;
                break;
            }
        }

        if ($route === null) {
            $this->record($request, ['status' => 599, 'headers' => [], 'unscripted' => true]);
            $this->write($connection, 599, ['Content-Type' => 'application/json'], json_encode(['error' => ['type' => 'unscripted_request', 'message' => 'no route matched '.$method.' '.$path]]));

            return;
        }

        $key = $method.' '.$path;
        $receivedAt = hrtime(true) / 1e9;
        $index = $this->served[$key] ?? 0;
        $responses = $route['responses'];
        if ($index >= count($responses)) {
            if (! ($route['repeat_last'] ?? false)) {
                $this->record($request, ['status' => 599, 'headers' => [], 'unscripted' => true]);
                $this->write($connection, 599, ['Content-Type' => 'application/json'], json_encode(['error' => ['type' => 'unscripted_request', 'message' => 'route exhausted for '.$key]]));

                return;
            }
            $index = count($responses) - 1;
        } else {
            $this->served[$key] = $index + 1;
        }
        $response = $responses[$index];

        $status = (int) $response['status'];
        $headers = [];
        foreach ($response['headers'] ?? [] as $name => $value) {
            $headers[(string) $name] = (string) $value;
        }

        if (isset($response['sse'])) {
            $frames = '';
            foreach ($response['sse']['frames'] as $frame) {
                $frames .= $frame;
            }
            $this->record($request, ['status' => $status, 'headers' => $headers, 'sse' => true]);
            $this->writeStream($connection, $status, $headers, $frames);

            return;
        }

        $body = null;
        if (array_key_exists('body', $response)) {
            $body = json_encode($response['body'], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } elseif (array_key_exists('body_ref', $response)) {
            $body = json_encode($this->resolve($response['body_ref']), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        }
        $record = ['status' => $status, 'headers' => $headers, 'task_status' => $response['body']['status'] ?? null];
        if ($response['after_deadline'] ?? false) {
            // The request arrived after the SDK started its clock. Holding it
            // for a full budget guarantees expiry even if curl closes first.
            pcntl_sigprocmask(SIG_BLOCK, [SIGTERM], $previous);
            try {
                usleep($this->case['harness']['timeout_ms'] * 1000);
                $attempt = hrtime(true) / 1e9;
                $this->write($connection, $status, $headers, $body ?? '');
                $this->record($request, $record + ['received_at' => $receivedAt, 'write_attempt_at' => $attempt]);
            } finally {
                pcntl_sigprocmask(SIG_SETMASK, $previous);
            }

            return;
        }
        $this->record($request, $record);
        $this->write($connection, $status, $headers, $body ?? '');
    }

    private function resolve(string $pointer): mixed
    {
        $node = $this->corpus;
        foreach (explode('/', $pointer) as $segment) {
            if (! is_array($node) || ! array_key_exists($segment, $node)) {
                throw new \RuntimeException('Unresolvable body_ref '.$pointer);
            }
            $node = $node[$segment];
        }

        return $node;
    }

    private function stripPrefix(string $path): string
    {
        return str_starts_with($path, '/api/v1') ? substr($path, strlen('/api/v1')) : $path;
    }

    /**
     * @param  array<string, mixed>  $request
     * @param  array<string, mixed>  $response
     */
    private function record(array $request, array $response): void
    {
        $line = json_encode(['request' => $request, 'response' => $response], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        file_put_contents($this->recordFile, $line."\n", FILE_APPEND | LOCK_EX);
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function write($connection, int $status, array $headers, string $body): void
    {
        $headers['Content-Length'] = (string) strlen($body);
        $headers['Connection'] = 'close';
        $head = 'HTTP/1.1 '.$status.' '.$this->reason($status)."\r\n";
        foreach ($headers as $name => $value) {
            $head .= $name.': '.$value."\r\n";
        }
        @fwrite($connection, $head."\r\n".$body);
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function writeStream($connection, int $status, array $headers, string $frames): void
    {
        $headers['Connection'] = 'close';
        $head = 'HTTP/1.1 '.$status.' '.$this->reason($status)."\r\n";
        foreach ($headers as $name => $value) {
            $head .= $name.': '.$value."\r\n";
        }
        @fwrite($connection, $head."\r\n".$frames);
    }

    private function reason(int $status): string
    {
        return match ($status) {
            200 => 'OK',
            202 => 'Accepted',
            204 => 'No Content',
            400 => 'Bad Request',
            403 => 'Forbidden',
            404 => 'Not Found',
            422 => 'Unprocessable Entity',
            426 => 'Upgrade Required',
            599 => 'Unscripted',
            default => 'Status',
        };
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readRequest($connection): ?array
    {
        $raw = '';
        while (! str_contains($raw, "\r\n\r\n")) {
            $chunk = fread($connection, 8192);
            if ($chunk === false || $chunk === '') {
                return null;
            }
            $raw .= $chunk;
            if (strlen($raw) > 16 * 1024 * 1024) {
                return null;
            }
        }
        $headerEnd = strpos($raw, "\r\n\r\n") + 4;
        $head = substr($raw, 0, $headerEnd);
        $body = substr($raw, $headerEnd);

        $lines = explode("\r\n", trim($head));
        $requestLine = array_shift($lines) ?? '';
        $parts = explode(' ', $requestLine);
        $method = $parts[0] ?? '';
        $target = $parts[1] ?? '';

        $headers = [];
        foreach ($lines as $line) {
            if (! str_contains($line, ':')) {
                continue;
            }
            [$name, $value] = explode(':', $line, 2);
            $headers[strtolower(trim($name))][] = trim($value);
        }

        $length = isset($headers['content-length'][0]) ? (int) $headers['content-length'][0] : null;
        if ($length !== null) {
            while (strlen($body) < $length) {
                $chunk = fread($connection, 8192);
                if ($chunk === false || $chunk === '') {
                    break;
                }
                $body .= $chunk;
            }
            $body = substr($body, 0, $length);
        } elseif (in_array('chunked', array_map('strtolower', $headers['transfer-encoding'] ?? []), true)) {
            $body = $this->readChunked($connection, $body);
        }

        $path = $target;
        $query = [];
        if (str_contains($target, '?')) {
            [$path, $rawQuery] = explode('?', $target, 2);
            parse_str($rawQuery, $query);
        }

        return [
            'method' => $method,
            'path' => $path,
            'target' => $target,
            'query' => $query,
            'headers' => $headers,
            'body' => $body,
        ];
    }

    private function readChunked($connection, string $buffer): string
    {
        $body = '';
        while (true) {
            while (! str_contains($buffer, "\r\n")) {
                $chunk = fread($connection, 8192);
                if ($chunk === false || $chunk === '') {
                    return $body;
                }
                $buffer .= $chunk;
            }
            [$sizeLine, $rest] = explode("\r\n", $buffer, 2);
            $size = hexdec(trim($sizeLine));
            if ($size === 0) {
                return $body;
            }
            while (strlen($rest) < $size + 2) {
                $chunk = fread($connection, 8192);
                if ($chunk === false || $chunk === '') {
                    return $body.substr($rest, 0, $size);
                }
                $rest .= $chunk;
            }
            $body .= substr($rest, 0, $size);
            $buffer = substr($rest, $size + 2);
        }
    }
}
