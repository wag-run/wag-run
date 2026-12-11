<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Until when a failed run keeps the real values behind its masks, so it
     * can be re-run from the step that failed. Null when the run masked
     * nothing, so there was nothing to keep; a time in the past once they
     * are gone.
     */
    public function up(): void
    {
        Schema::table('executions', function (Blueprint $table) {
            $table->timestamp('real_values_until')->nullable()->after('finished_at');
        });

        // Runs that failed before this column existed dropped any real
        // values when they ended, and nothing says whether they had some.
        DB::table('executions')->where('status', 'failed')->update(['real_values_until' => DB::raw('finished_at')]);
    }

    public function down(): void
    {
        Schema::table('executions', function (Blueprint $table) {
            $table->dropColumn('real_values_until');
        });
    }
};
