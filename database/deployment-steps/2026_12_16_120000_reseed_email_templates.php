<?php

use App\DeploymentSteps\DeploymentStep;
use Database\Seeders\EmailTemplatesSeeder;

// Re-runs the email templates seeder to update the colour of the buttons on Registry emails to match the new template colour. 
return new class () extends DeploymentStep {
    public function handle(): void
    {
        try {
            $this->call('db:seed', [
                '--class' => EmailTemplatesSeeder::class,
                '--force' => true,
            ]);

            $this->info("Seeded email templates");
        } catch (\Throwable $e) {
            $this->warn("Email templates could not be seeded: {$e->getMessage()}");
        };
    }
};
