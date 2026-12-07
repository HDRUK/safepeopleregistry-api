<?php

declare(strict_types=1);

namespace HDRUK\DataAccessModule\Laravel;

use HDRUK\DataAccessModule\DamClient;
use Illuminate\Support\ServiceProvider;

/**
 * Optional Laravel wiring (auto-discovered). Configure in config/services.php:
 *
 *   'dam' => [
 *       'url' => env('DAM_API_URL'),
 *       'client_id' => env('DAM_CLIENT_ID'),
 *       'secret' => env('DAM_CLIENT_SECRET'),
 *   ],
 *
 * then type-hint DamClient anywhere.
 */
final class DamServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(DamClient::class, function ($app) {
            $config = $app['config']->get('services.dam', []);

            return new DamClient((string) ($config['url'] ?? ''), (string) ($config['client_id'] ?? ''), (string) ($config['secret'] ?? ''));
        });
    }
}
