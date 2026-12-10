<?php

use App\DeploymentSteps\DeploymentStep;
use Illuminate\Support\Facades\DB;

return new class () extends DeploymentStep {
    public function handle(): void
    {
        try {
            // insertOrIgnore: never flip a value an environment has already chosen.
            DB::table('features')->insertOrIgnore([
                'name' => 'UserDeclarationsEnabled',
                'scope' => '__laravel_null',
                'value' => 'false',
                'description' => 'Custodian User declarations: configuration, signing and validation check.',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->info('Added new feature flag UserDeclarationsEnabled');
        } catch (\Throwable $e) {
            $this->warn("New UserDeclarationsEnabled feature flag could not be added: {$e->getMessage()}");
        }
    }
};
