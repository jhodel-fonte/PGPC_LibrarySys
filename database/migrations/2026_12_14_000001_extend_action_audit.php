<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->string('category', 30)->default('business');
            $table->string('outcome', 20)->default('success');
            $table->string('subject_type')->nullable()->change();
            $table->string('subject_id')->nullable()->change();
        });
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('REVOKE UPDATE, DELETE, TRUNCATE ON TABLE audit_logs FROM web_app_user');
        }
    }

    public function down(): void
    {
        Schema::table('audit_logs', fn (Blueprint $table) => $table->dropColumn(['category', 'outcome']));
        // Authentication events may have no subject. Preserve those historical rows
        // and the restricted grants when rolling back application code.
    }
};
