<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plugins', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->string('name', 214);
            $table->string('label');
            $table->string('source', 20);
            $table->string('source_ref', 2048);
            $table->unsignedBigInteger('active_version_id')->nullable();
            $table->foreignUuid('installed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['organization_id', 'name']);
        });

        Schema::create('plugin_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('plugin_id')->constrained()->cascadeOnDelete();
            $table->string('version', 64);
            $table->json('manifest');
            $table->string('path', 512);
            $table->string('sha256', 64);
            $table->string('integrity')->nullable();
            $table->json('approved_permissions');
            $table->foreignUuid('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['plugin_id', 'version']);
        });

        Schema::table('plugins', function (Blueprint $table) {
            $table->foreign('active_version_id')->references('id')->on('plugin_versions')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('plugins', function (Blueprint $table) {
            $table->dropForeign(['active_version_id']);
        });

        Schema::dropIfExists('plugin_versions');
        Schema::dropIfExists('plugins');
    }
};
