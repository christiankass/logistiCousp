<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Droits du rôle applicatif (sigls_app par défaut), qui n'est pas
 * propriétaire des tables : la Row Level Security s'applique donc à lui
 * (docs/02-architecture.md §2.3). Sans effet si le rôle n'existe pas.
 *
 * Les privilèges par défaut couvrent les tables créées ensuite par le
 * même rôle propriétaire (migrations suivantes).
 */
return new class extends Migration
{
    public function up(): void
    {
        $role = config('sigls.database.app_role');
        $exists = DB::selectOne('SELECT 1 AS ok FROM pg_roles WHERE rolname = ?', [$role]);
        if (! $exists) {
            return;
        }

        $r = '"'.str_replace('"', '""', $role).'"';
        foreach (['sigls', 'public'] as $schema) {
            DB::statement("GRANT USAGE ON SCHEMA {$schema} TO {$r}");
            DB::statement("GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA {$schema} TO {$r}");
            DB::statement("GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA {$schema} TO {$r}");
            DB::statement("GRANT EXECUTE ON ALL FUNCTIONS IN SCHEMA {$schema} TO {$r}");
            DB::statement("ALTER DEFAULT PRIVILEGES IN SCHEMA {$schema} GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO {$r}");
            DB::statement("ALTER DEFAULT PRIVILEGES IN SCHEMA {$schema} GRANT USAGE, SELECT ON SEQUENCES TO {$r}");
            DB::statement("ALTER DEFAULT PRIVILEGES IN SCHEMA {$schema} GRANT EXECUTE ON FUNCTIONS TO {$r}");
        }
    }

    public function down(): void
    {
        // Les droits disparaissent avec les objets.
    }
};
