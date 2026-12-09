<?php

namespace App\Services\Declarations;

/**
 * Tamper-evidence for signed declarations: an HMAC-SHA256 over a canonical JSON form of the evidence.
 *
 * The key is DECLARATION_SEAL_KEY, falling back to APP_KEY. Rotating the key makes existing seals
 * report as invalid, so keep old keys if one is ever rotated.
 */
class DeclarationSeal
{
    /**
     * @param array<string, mixed> $payload
     */
    public function seal(array $payload): string
    {
        return hash_hmac('sha256', $this->canonicalise($payload), $this->key());
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function verify(array $payload, string $seal): bool
    {
        return hash_equals($this->seal($payload), $seal);
    }

    /**
     * Key order must not matter, but types must: "7" and 7 seal differently.
     *
     * @param array<string, mixed> $payload
     */
    private function canonicalise(array $payload): string
    {
        $sort = function (array $data) use (&$sort): array {
            ksort($data);
            foreach ($data as $key => $value) {
                if (is_array($value)) {
                    $data[$key] = $sort($value);
                }
            }

            return $data;
        };

        return json_encode($sort($payload), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private function key(): string
    {
        $key = config('speedi.system.declaration_seal_key') ?: config('app.key');

        if (! is_string($key) || $key === '') {
            throw new \RuntimeException('No key configured for sealing declarations (DECLARATION_SEAL_KEY or APP_KEY).');
        }

        return $key;
    }
}
