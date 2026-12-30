<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Contract;

/** @internal Fixed credential origin; only internal callers may opt in to a trusted private HTTP service. */
final readonly class ScopedOrigin
{
    public string $origin;

    public string $host;

    public bool $secure;

    public function __construct(#[\SensitiveParameter] string $url, bool $trustedPrivateHttp = false)
    {
        $parts = parse_url($url);
        if ($parts === false || ! isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['pass']) || array_key_exists('query', $parts) || array_key_exists('fragment', $parts) || ! in_array($parts['path'] ?? '', ['', '/'], true) || preg_match('/[\x00-\x20\\\\]/', $url) === 1) {
            throw new \InvalidArgumentException('A fixed HTTP(S) origin without path or credentials is required.');
        }
        $scheme = strtolower($parts['scheme']);
        $host = strtolower($parts['host']);
        $bareHost = trim($host, '[]');
        if (filter_var($bareHost, FILTER_VALIDATE_IP) === false && preg_match('/\A[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?\z/D', $host) !== 1) {
            throw new \InvalidArgumentException('Invalid origin host.');
        }
        $loopback = in_array($bareHost, ['localhost', '127.0.0.1', '::1'], true);
        $private = preg_match('/\A[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\z/D', $host) === 1 && ! ctype_digit($host);
        if (filter_var($bareHost, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $parts4 = explode('.', $bareHost);
            $private = $parts4[0] === '10' || ($parts4[0] === '172' && (int) $parts4[1] >= 16 && (int) $parts4[1] <= 31) || ($parts4[0] === '192' && $parts4[1] === '168');
        }
        if ($scheme !== 'https' && ! ($scheme === 'http' && ($loopback || ($trustedPrivateHttp && $private)))) {
            throw new \InvalidArgumentException('HTTPS or an explicitly authorized local service origin is required.');
        }
        $this->secure = $scheme === 'https';
        $this->host = $host;
        $this->origin = $scheme.'://'.$host.(isset($parts['port']) ? ':'.$parts['port'] : '');
    }
}
