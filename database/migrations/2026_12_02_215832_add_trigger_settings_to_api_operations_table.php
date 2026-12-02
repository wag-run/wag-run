<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('api_operations', function (Blueprint $table) {
            $table->json('trigger')->nullable()->after('body');
            $table->boolean('trigger_enabled')->default(false)->after('trigger');
        });
    }

    public function down(): void
    {
        Schema::table('api_operations', function (Blueprint $table) {
            $table->dropColumn(['trigger', 'trigger_enabled']);
        });
    }
};
