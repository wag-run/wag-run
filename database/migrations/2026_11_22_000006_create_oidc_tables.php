<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('oidc_providers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('issuer');
            $table->string('client_id');
            $table->text('client_secret');
            $table->string('scopes')->default('openid email profile');
            $table->boolean('enabled')->default(true);
            $table->boolean('allow_registration')->default(false);
            $table->boolean('trust_email')->default(false);
            $table->timestamps();
        });

        Schema::create('oidc_identities', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('oidc_provider_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->string('subject');
            $table->string('email')->nullable();
            $table->text('refresh_token')->nullable();
            $table->timestamp('last_signed_in_at')->nullable();
            $table->timestamps();

            $table->unique(['oidc_provider_id', 'subject']);
        });

        Schema::create('oidc_domains', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('oidc_provider_id')->constrained()->cascadeOnDelete();
            $table->string('domain');
            $table->string('verification_token', 40);
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('record_missing_since')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'domain']);
        });

        Schema::create('delegated_accesses', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('oidc_provider_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('description')->nullable();
            $table->string('method');
            $table->text('scopes')->nullable();
            $table->string('audience')->nullable();
            $table->string('resource')->nullable();
            $table->text('addresses')->nullable();
            $table->json('workspace_ids')->nullable();
            $table->timestamps();

            $table->unique(['oidc_provider_id', 'name']);
        });

        Schema::create('delegated_access_tokens', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('delegated_access_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->text('access_token');
            $table->text('scope')->nullable();
            $table->string('fingerprint', 32);
            $table->timestamp('expires_at');
            $table->timestamps();

            $table->unique(['delegated_access_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('delegated_access_tokens');
        Schema::dropIfExists('delegated_accesses');
        Schema::dropIfExists('oidc_domains');
        Schema::dropIfExists('oidc_identities');
        Schema::dropIfExists('oidc_providers');
    }
};
