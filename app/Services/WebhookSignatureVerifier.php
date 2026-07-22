<?php

namespace App\Services;

class WebhookSignatureVerifier
{
    public function __construct(private readonly string $secret)
    {
    }

    /**
     * Verify that $signatureHeader matches HMAC-SHA256(rawBody, secret).
     *
     * Uses hash_equals() for a constant-time comparison to avoid leaking
     * timing information that could help an attacker brute-force a valid
     * signature byte-by-byte.
     */
    public function isValid(string $rawBody, ?string $signatureHeader): bool
    {
        if (! $signatureHeader) {
            return false;
        }

        $expected = hash_hmac('sha256', $rawBody, $this->secret);

        return hash_equals($expected, $signatureHeader);
    }
}
