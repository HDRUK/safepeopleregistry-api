<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * User declarations: Custodians publish a declaration (embedded text or a PDF) that Users sign.
 *
 * Versions are immutable so every signature points at exactly what the User agreed to.
 * See docs/ARCHITECTURE/user-declarations.md.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::create('custodian_declarations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('custodian_id')->unique()->constrained('custodians')->cascadeOnDelete();
            $table->unsignedSmallInteger('validity_months')->nullable()->comment('null = indefinite');
            $table->boolean('requires_manual_check')->default(false);
            $table->foreignId('validation_check_id')->nullable()->constrained('validation_checks')->nullOnDelete();
            $table->unsignedBigInteger('current_version_id')->nullable();
            $table->timestamps();
        });

        Schema::create('custodian_declaration_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('custodian_declaration_id')->constrained('custodian_declarations')->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->string('type', 16)->comment('embedded | pdf');
            $table->longText('body')->nullable();
            $table->foreignId('file_id')->nullable()->constrained('files')->nullOnDelete();
            $table->char('content_hash', 64);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            // Explicit names: MySQL identifiers are limited to 64 characters.
            $table->unique(['custodian_declaration_id', 'version'], 'cdv_declaration_version_unique');
        });

        Schema::table('custodian_declarations', function (Blueprint $table) {
            $table->foreign('current_version_id')->references('id')->on('custodian_declaration_versions')->nullOnDelete();
        });

        Schema::create('user_declaration_signatures', function (Blueprint $table) {
            $table->id();
            $table->foreignId('custodian_declaration_version_id')
                ->constrained('custodian_declaration_versions', 'id', 'uds_declaration_version_foreign')
                ->restrictOnDelete();
            $table->foreignId('custodian_id')->constrained('custodians')->cascadeOnDelete();
            $table->foreignId('registry_id')->constrained('registries')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('method', 16)->comment('typed | upload');
            $table->string('signed_name')->nullable();
            $table->foreignId('file_id')->nullable()->constrained('files')->nullOnDelete();
            $table->foreignId('certificate_file_id')->nullable()->constrained('files')->nullOnDelete();
            $table->timestamp('signed_at');
            $table->timestamp('expires_at')->nullable();
            $table->char('content_hash', 64);
            $table->char('seal', 64);
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 512)->nullable();
            $table->timestamp('expiry_warning_sent_at')->nullable();
            $table->timestamp('expired_notified_at')->nullable();
            $table->timestamps();

            $table->index(['registry_id', 'custodian_id', 'signed_at'], 'uds_registry_custodian_signed_at_index');
            $table->index('expires_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_declaration_signatures');
        Schema::table('custodian_declarations', function (Blueprint $table) {
            $table->dropForeign(['current_version_id']);
        });
        Schema::dropIfExists('custodian_declaration_versions');
        Schema::dropIfExists('custodian_declarations');
    }
};
