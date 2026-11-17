<?php

declare(strict_types=1);

namespace HDRUK\DataAccessModule;

/**
 * Request signing for the DAM API (docs/SIGNING.md):
 *
 *   canonical   = METHOD \n REQUEST_URI \n TIMESTAMP \n NONCE \n hex(sha256(raw body))
 *   x-signature = base64(HMAC-SHA256(canonical, secret))
 *
 * REQUEST_URI is the path and query exactly as sent; the body hash is over
 * the exact bytes sent.
 */
final class Signer
{
    public static function canonical(string $method, string $requestUri, string $timestamp, string $nonce, string $body = ''): string
    {
        return implode("\n", [strtoupper($method), $requestUri, $timestamp, $nonce, hash('sha256', $body)]);
    }

    public static function hmacBase64(string $payload, string $secret): string
    {
        return base64_encode(hash_hmac('sha256', $payload, $secret, true));
    }

    /**
     * The four headers a signed request needs.
     *
     * @return array{x-client-id: string, x-timestamp: string, x-nonce: string, x-signature: string}
     */
    public static function headers(
        string $clientId,
        string $secret,
        string $method,
        string $requestUri,
        string $body = '',
        ?int $timestamp = null,
        ?string $nonce = null,
    ): array {
        $timestamp = (string) ($timestamp ?? time());
        $nonce ??= bin2hex(random_bytes(16));

        return [
            'x-client-id' => $clientId,
            'x-timestamp' => $timestamp,
            'x-nonce' => $nonce,
            'x-signature' => self::hmacBase64(self::canonical($method, $requestUri, $timestamp, $nonce, $body), $secret),
        ];
    }
}
