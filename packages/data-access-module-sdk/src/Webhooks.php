<?php

declare(strict_types=1);

namespace HDRUK\DataAccessModule;

use JsonException;

/**
 * Checks webhook deliveries from the DAM:
 *   x-signature = base64(HMAC-SHA256(TIMESTAMP . "\n" . raw body, secret))
 * Deliveries can be retried, so de-duplicate on the event's `id`.
 */
final class Webhooks
{
    /**
     * @param  string  $rawBody  The body exactly as received
     * @param  string|null  $signature  The x-signature header
     * @param  string|null  $timestamp  The x-timestamp header
     * @return array{id: string, event: string, tenant: string, occurred_at: string, data: array<string, mixed>}
     *
     * @throws WebhookException
     */
    public static function verify(string $rawBody, ?string $signature, ?string $timestamp, string $secret, int $toleranceSeconds = 300, ?int $now = null): array
    {
        if (!$signature || !$timestamp || !ctype_digit($timestamp)) {
            throw new WebhookException('Missing or malformed x-signature / x-timestamp headers.');
        }

        if (abs(($now ?? time()) - (int) $timestamp) > $toleranceSeconds) {
            throw new WebhookException('Webhook timestamp is outside the allowed window.');
        }

        if (!hash_equals(Signer::hmacBase64($timestamp . "\n" . $rawBody, $secret), $signature)) {
            throw new WebhookException('Webhook signature does not match.');
        }

        try {
            $event = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new WebhookException('Webhook body is not JSON.');
        }

        if (!is_array($event)) {
            throw new WebhookException('Webhook body is not a JSON object.');
        }

        /** @var array{id: string, event: string, tenant: string, occurred_at: string, data: array<string, mixed>} $event */
        return $event;
    }
}
