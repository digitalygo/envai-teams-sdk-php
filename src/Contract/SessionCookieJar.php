<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Contract;

use Digitalygo\Envai\Configuration\SensitiveString;

/** @internal In-memory fixed-origin cookie jar. Never forwards cookies to another origin. */
final class SessionCookieJar
{
    /** @var array<string, array{name:string,value:SensitiveString,path:string,secure:bool,expiry:?int}> */
    private array $cookies = [];

    public function __construct(private readonly ScopedOrigin $origin) {}

    /** @param list<string> $setCookies */
    public function absorb(array $setCookies, string $requestPath): void
    {
        $now = time();
        foreach ($setCookies as $line) {
            if (strlen($line) > 4096 || preg_match('/[\x00-\x1f\x7f]/', $line) === 1) {
                continue;
            }
            $parts = explode(';', $line);
            $pair = array_shift($parts);
            [$name, $value] = array_pad(explode('=', $pair, 2), 2, null);
            $name = is_string($name) ? trim($name) : '';
            if (! is_string($value) || preg_match('/\A[a-zA-Z0-9!#$%&\x27*+.^_`|~-]+\z/D', $name) !== 1 || preg_match('/\A[\x21\x23-\x2b\x2d-\x3a\x3c-\x5b\x5d-\x7e]*\z/D', $value) !== 1) {
                continue;
            }
            $path = str_contains(substr($requestPath, 1), '/') ? substr($requestPath, 0, (int) strrpos($requestPath, '/')) : '/';
            $secure = false;
            $expire = null;
            $maxAge = null;
            $valid = true;
            foreach ($parts as $attribute) {
                [$key, $data] = array_pad(explode('=', trim($attribute), 2), 2, '');
                $key = strtolower(trim($key));
                if ($key === 'domain' && strtolower(ltrim(trim($data), '.')) !== trim($this->origin->host, '[]')) {
                    $valid = false;
                } elseif ($key === 'path') {
                    if (str_starts_with($data, '/') && ! str_contains($data, '\\')) {
                        $path = $data;
                    } else {
                        $valid = false;
                    }
                } elseif ($key === 'secure') {
                    $secure = true;
                } elseif ($key === 'max-age' && preg_match('/\A-?[0-9]+\z/D', $data) === 1) {
                    $age = filter_var($data, FILTER_VALIDATE_INT);
                    if (is_int($age)) {
                        $maxAge = $age <= 0 ? $now - 1 : $now + min($age, 31_536_000);
                    }
                } elseif ($key === 'expires') {
                    $parsed = strtotime($data);
                    $expire = $parsed === false ? null : $parsed;
                }
            }
            if (! $valid || ($secure && ! $this->origin->secure) || (str_starts_with($name, '__Secure-') && ! $secure) || (str_starts_with($name, '__Host-') && (! $secure || $path !== '/' || preg_match('/;\s*domain=/i', $line) === 1))) {
                continue;
            }
            $expiry = $maxAge ?? $expire;
            $key = $name.'|'.$path;
            if ($expiry !== null && $expiry <= $now) {
                unset($this->cookies[$key]);

                continue;
            }
            if (! isset($this->cookies[$key]) && count($this->cookies) >= 32) {
                continue;
            }
            $this->cookies[$key] = ['name' => $name, 'value' => new SensitiveString($value), 'path' => $path, 'secure' => $secure, 'expiry' => $expiry];
        }
    }

    public function header(string $requestPath): string
    {
        $now = time();
        $matching = [];
        foreach ($this->cookies as $key => $cookie) {
            if ($cookie['expiry'] !== null && $cookie['expiry'] <= $now) {
                unset($this->cookies[$key]);

                continue;
            }
            if ($cookie['secure'] && ! $this->origin->secure) {
                continue;
            }
            $path = $cookie['path'];
            if ($requestPath === $path || (str_starts_with($requestPath, $path) && (str_ends_with($path, '/') || substr($requestPath, strlen($path), 1) === '/'))) {
                $matching[] = $cookie;
            }
        }
        usort($matching, static fn (array $a, array $b): int => strlen($b['path']) <=> strlen($a['path']));
        $pairs = array_map(static fn (array $cookie): string => $cookie['name'].'='.$cookie['value']->reveal(), $matching);
        $header = implode('; ', $pairs);
        if (strlen($header) > 8192) {
            throw new \LogicException('Scoped session cookie header exceeds its safe bound.');
        }

        return $header;
    }

    public function clear(): void
    {
        $this->cookies = [];
    }
}
