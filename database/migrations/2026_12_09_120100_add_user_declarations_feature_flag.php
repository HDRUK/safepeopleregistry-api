<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Feature flag for User declarations. On in local/dev so the feature can be exercised,
 * off everywhere else until release. Existing databases are covered by the matching deployment step.
 */
return new class () extends Migration {
    public function up(): void
    {
        DB::table('features')->updateOrInsert(
            ['name' => 'UserDeclarationsEnabled', 'scope' => '__laravel_null'],
            [
                'value' => app()->environment(['local', 'dev', 'development']) ? 'true' : 'false',
                'description' => 'Custodian User declarations: configuration, signing and validation check.',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        );
    }

    public function down(): void
    {
        DB::table('features')->where('name', 'UserDeclarationsEnabled')->delete();
    }
};
