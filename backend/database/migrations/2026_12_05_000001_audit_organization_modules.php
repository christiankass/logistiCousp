<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// L'activation des modules par organisation devient une action
// d'administration : elle entre au journal d'audit (RG-03).
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE TRIGGER organization_modules_audit AFTER INSERT OR UPDATE OR DELETE ON sigls.organization_modules FOR EACH ROW EXECUTE FUNCTION sigls.audit_row()');
    }

    public function down(): void
    {
        DB::statement('DROP TRIGGER IF EXISTS organization_modules_audit ON sigls.organization_modules');
    }
};
