<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        $this->policies(false);
    }

    public function down(): void
    {
        $this->policies(true);
    }

    private function policies(bool $legacy): void
    {
        if (DB::getDriverName() !== 'pgsql') return;
        if (! DB::selectOne("SELECT 1 AS present FROM pg_roles WHERE rolname = 'web_app_user'")) return;
        $privileged = "current_setting('app.current_user_role', true) IN ('admin', 'librarian', 'system')";
        if ($legacy) $privileged .= " OR current_setting('app.current_user_role', true) IS NULL";
        foreach (['borrowing_transactions' => ['transactions', 'school_id'], 'fines' => ['fines', 'student_id']] as $table => [$name, $owner]) {
            DB::statement("DROP POLICY IF EXISTS web_app_user_{$name}_select_policy ON {$table}");
            DB::statement("DROP POLICY IF EXISTS web_app_user_{$name}_mod_policy ON {$table}");
            DB::statement("CREATE POLICY web_app_user_{$name}_select_policy ON {$table} FOR SELECT TO web_app_user USING (($privileged) OR (current_setting('app.current_user_role', true) = 'student' AND {$owner}::text = NULLIF(current_setting('app.current_student_id', true), '')))");
            DB::statement("CREATE POLICY web_app_user_{$name}_mod_policy ON {$table} FOR ALL TO web_app_user USING ($privileged) WITH CHECK ($privileged)");
        }
    }
};
