<?php

declare(strict_types=1);

namespace HDRUK\DataAccessModule;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Psr7\Uri;
use InvalidArgumentException;

/**
 * Signed client for a tenant's back end (HMAC client credentials). Each
 * request is signed over the exact bytes sent. Responses are unwrapped from
 * the API's `{message, data}` envelope and decoded as associative arrays.
 */
final class DamClient
{
    private readonly string $basePath;

    private readonly Uri $baseUri;

    private readonly ClientInterface $http;

    /**
     * @param  string  $baseUrl  The API's base URL, e.g. https://api.dam.example (the /api/v1 prefix is added)
     */
    public function __construct(
        string $baseUrl,
        private readonly string $clientId,
        #[\SensitiveParameter] private readonly string $secret,
        ?ClientInterface $http = null,
        float $timeoutSeconds = 15.0,
    ) {
        if ($clientId === '' || $secret === '') {
            throw new InvalidArgumentException('DamClient needs a client id and secret.');
        }

        $uri = new Uri($baseUrl);
        $this->basePath = rtrim($uri->getPath(), '/') . '/api/v1/';
        $this->baseUri = $uri->withPath('')->withQuery('')->withFragment('');
        $this->http = $http ?? new Client(['timeout' => $timeoutSeconds, 'allow_redirects' => false, 'http_errors' => false]);
    }

    /**
     * Any API call. `$path` is relative to /api/v1, e.g. "tenant".
     *
     * @param  array<string, scalar|array<int, scalar>|null>  $query  (a list is sent as key[]=…)
     *
     * @throws DamApiException
     */
    public function request(string $method, string $path, mixed $body = null, array $query = []): mixed
    {
        $query = array_filter($query, fn ($v) => $v !== null);
        $requestUri = $this->basePath . ltrim($path, '/') . ($query !== [] ? '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986) : '');
        $raw = $body === null ? '' : json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $headers = ['accept' => 'application/json'] + Signer::headers($this->clientId, $this->secret, $method, $requestUri, $raw);
        if ($raw !== '') {
            $headers['content-type'] = 'application/json';
        }

        $response = $this->http->request(strtoupper($method), (string) $this->baseUri . $requestUri, [
            'headers' => $headers,
            'body' => $raw === '' ? null : $raw,
            'http_errors' => false,
            'allow_redirects' => false,
        ]);

        $text = (string) $response->getBody();
        $decoded = $text === '' ? null : json_decode($text, true);
        $status = $response->getStatusCode();

        if ($status < 200 || $status >= 300) {
            $message = is_array($decoded) && isset($decoded['message']) ? (string) $decoded['message'] : "DAM API returned HTTP {$status}.";
            throw new DamApiException($status, $message, is_array($decoded) ? ($decoded['errors'] ?? null) : null, $decoded ?? $text);
        }

        return is_array($decoded) && array_key_exists('data', $decoded) ? $decoded['data'] : $decoded;
    }

    /** @return array<string, mixed> The tenant these credentials belong to, with its theme */
    public function tenant(): array
    {
        return (array) $this->request('GET', 'tenant');
    }

    /**
     * Vouch for one of your users. Returns `token` (for embedded components)
     * and a single-use `handoff_code` (for the standalone web app; see
     * handoffUrl()).
     *
     * @param  array{external_entity_id: string, external_entity_type?: string, name?: string, email?: string, organisation?: string}  $user
     * @param  array<string, mixed>|null  $rolePerms  {summary?, teams?: {id: {roles, perms}}, extra?}
     * @return array{token: string, token_type: string, expires_at: string, handoff_code: string, handoff_expires_at: string}
     */
    public function createSession(array $user, ?array $rolePerms = null, ?int $ttlSeconds = null): array
    {
        /** @var array{token: string, token_type: string, expires_at: string, handoff_code: string, handoff_expires_at: string} */
        return $this->request('POST', 'auth/sessions', array_filter(['user' => $user, 'role_perms' => $rolePerms, 'ttl' => $ttlSeconds], fn ($v) => $v !== null));
    }

    /**
     * Add or update teams, datasets and users the DAM shows by name (max 500).
     *
     * @param  array<int, array{external_entity_type: string, external_entity_id: string, label?: string|null, metadata?: array<string, mixed>|null}>  $entities
     */
    public function upsertExternalEntities(array $entities): mixed
    {
        return $this->request('PUT', 'external-entities', ['entities' => $entities]);
    }

    /**
     * @param  array<string, scalar|array<int, scalar>|null>  $query  (a list is sent as key[]=…)
     * @return array<string, mixed> A page of entities
     */
    public function listExternalEntities(string $type, array $query = []): array
    {
        return (array) $this->request('GET', 'external-entities', null, ['external_entity_type' => $type] + $query);
    }

    /**
     * Send one of the tenant's custom templates (custom.*).
     *
     * @param  array<int, array{email: string, name?: string}>  $recipients
     * @param  array<string, string>  $tokens
     * @return array<int, array{uuid: string, recipient: string, status: string}>
     */
    public function sendMail(string $template, array $recipients, array $tokens = []): array
    {
        return (array) $this->request('POST', 'mail/send', ['template' => $template, 'recipients' => $recipients, 'tokens' => (object) $tokens]);
    }

    /** @return array<int, array<string, mixed>> */
    public function listWebhooks(): array
    {
        return (array) $this->request('GET', 'webhooks');
    }

    /**
     * The response includes the endpoint's `secret`, shown only this once.
     *
     * @param  array{url: string, events: array<int, string>, description?: string, team_id?: string, enabled?: bool}  $endpoint
     * @return array<string, mixed>
     */
    public function createWebhook(array $endpoint): array
    {
        return (array) $this->request('POST', 'webhooks', $endpoint);
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    public function updateWebhook(string $uuid, array $changes): array
    {
        return (array) $this->request('PATCH', 'webhooks/' . rawurlencode($uuid), $changes);
    }

    public function deleteWebhook(string $uuid): mixed
    {
        return $this->request('DELETE', 'webhooks/' . rawurlencode($uuid));
    }

    /** @return array<string, mixed> With a new `secret`; the old one stops working immediately */
    public function rotateWebhookSecret(string $uuid): array
    {
        return (array) $this->request('POST', 'webhooks/' . rawurlencode($uuid) . '/rotate');
    }

    public function pingWebhook(string $uuid): mixed
    {
        return $this->request('POST', 'webhooks/' . rawurlencode($uuid) . '/ping');
    }

    /**
     * Where to send a user with a session's `handoff_code`. `$webUrl` may
     * contain `{tenant}`. `$next` is a DAM web page to open after signing in
     * (an /en/account/… path; anything else goes to the account home).
     */
    public static function handoffUrl(string $webUrl, string $tenantSlug, string $code, ?string $next = null): string
    {
        return rtrim(str_replace('{tenant}', $tenantSlug, $webUrl), '/') . '/auth/handoff?code=' . rawurlencode($code)
            . ($next !== null ? '&next=' . rawurlencode($next) : '');
    }
}
