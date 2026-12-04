<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Les circuits de validation deviennent paramétrables par l'administrateur
// (RG-04) : leurs modifications entrent au journal d'audit (RG-03).
return new class extends Migration
{
    public function up(): void
    {
        foreach (['workflow_definitions', 'workflow_steps'] as $table) {
            DB::statement("CREATE TRIGGER {$table}_audit AFTER INSERT OR UPDATE OR DELETE ON sigls.{$table} FOR EACH ROW EXECUTE FUNCTION sigls.audit_row()");
        }
    }

    public function down(): void
    {
        foreach (['workflow_definitions', 'workflow_steps'] as $table) {
            DB::statement("DROP TRIGGER IF EXISTS {$table}_audit ON sigls.{$table}");
        }
    }
};
