<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Records which Custodian uploaded a file, like registry_has_files and organisation_has_files.
 * Without it, any Custodian admin could publish another Custodian's declaration PDF by its id.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::create('custodian_has_files', function (Blueprint $table) {
            $table->foreignId('custodian_id')->constrained('custodians')->cascadeOnDelete();
            $table->foreignId('file_id')->unique()->constrained('files')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('custodian_has_files');
    }
};
