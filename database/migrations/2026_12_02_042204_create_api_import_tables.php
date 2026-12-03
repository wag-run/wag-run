<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('api_imports', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('slug', 80)->unique();
            $table->string('base_url', 2048);
            $table->json('auth')->nullable();
            $table->timestamps();
        });

        Schema::create('api_actions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('api_import_id')->constrained()->cascadeOnDelete();
            $table->string('key', 100);
            $table->string('method', 10);
            $table->string('path', 2048);
            $table->string('label');
            $table->text('description')->nullable();
            $table->boolean('enabled')->default(true);
            $table->boolean('removed_upstream')->default(false);
            $table->json('inputs');
            $table->json('outputs');
            $table->json('body')->nullable();
            $table->json('trigger')->nullable();
            $table->boolean('trigger_enabled')->default(false);
            $table->timestamps();

            $table->unique(['api_import_id', 'key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('api_actions');
        Schema::dropIfExists('api_imports');
    }
};
