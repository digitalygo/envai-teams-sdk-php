<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Tests\Http\Curl;

use Digitalygo\Envai\Contract\PublicCallbackClient;
use Digitalygo\Envai\Exceptions\ProtocolViolationException;

final class ScopedCurlTransportTest extends CurlFunctionalTestCase
{
    public function test_default_scoped_transport_ignores_proxy_environment_and_refuses_redirect(): void
    {
        $previous = [];
        foreach (['http_proxy', 'HTTP_PROXY', 'ALL_PROXY', 'all_proxy', 'NO_PROXY', 'no_proxy'] as $name) {
            $previous[$name] = getenv($name);
            putenv($name.'='.(strtolower($name) === 'no_proxy' ? '' : 'http://127.0.0.1:1'));
        }
        try {
            $summary = $this->withServer(
                static function (string $request, TestHttpServer $server): array {
                    $server->respond("HTTP/1.1 302 Found\r\nLocation: http://127.0.0.1:1/forbidden\r\nContent-Length: 0\r\n\r\n");

                    return ['line' => explode("\r\n", $request)[0], 'credential' => stripos($request, 'Authorization:') !== false || stripos($request, 'Cookie:') !== false];
                },
                static function (string $origin): void {
                    try {
                        (new PublicCallbackClient($origin))->healthCheck();
                        self::fail('Redirect was accepted.');
                    } catch (ProtocolViolationException) {
                        self::assertTrue(true);
                    }
                },
            );
            self::assertSame('GET /api/v1/up HTTP/1.1', $summary['line']);
            self::assertFalse($summary['credential']);
        } finally {
            foreach ($previous as $name => $value) {
                putenv($value === false ? $name : $name.'='.$value);
            }
        }
    }
}
