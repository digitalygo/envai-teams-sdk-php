<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Contract;

use Digitalygo\Envai\Configuration\SensitiveString;

/** Dedicated server-to-server HMAC secret, never a project token or bearer. */
final readonly class BillingSigningSecret
{
    public function __construct(private SensitiveString $secret)
    {
        $value = $secret->reveal();
        if (strlen($value) < 32 || trim($value) === '' || preg_match('/[^\x20-\x7e]/', $value) === 1 || str_starts_with(strtolower($value), 'envai_sk_')) {
            throw new \InvalidArgumentException('Invalid billing signing secret.');
        }
    }

    /** @return array<string, string> */
    public function sign(string $path, #[\SensitiveParameter] string $body): array
    {
        if (preg_match('~\A/internal/v1/billing/(?:admissions/check|reservations(?:/bres_[0-9A-HJKMNP-TV-Z]{26}/(?:settle|release))?)\z~D', $path) !== 1 || strlen($body) > 131072) {
            throw new \InvalidArgumentException('Invalid canonical billing signing inputs.');
        }
        $timestamp = (string) time();
        $nonce = bin2hex(random_bytes(16));
        $canonical = implode("\n", ['envai-billing', $timestamp, $nonce, 'POST', $path, hash('sha256', $body)]);

        return [
            'x-envai-billing-audience' => 'envai-billing',
            'x-envai-billing-timestamp' => $timestamp,
            'x-envai-billing-nonce' => $nonce,
            'x-envai-billing-signature' => hash_hmac('sha256', $canonical, $this->secret->reveal()),
        ];
    }
}
