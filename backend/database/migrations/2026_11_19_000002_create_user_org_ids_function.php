<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Organisations accessibles à un utilisateur, d'après ses rôles × périmètres
 * en cours de validité (RG-01).
 *
 * SECURITY DEFINER : la fonction lit sites, entrepôts et directions sans
 * être filtrée par la RLS, puisque c'est justement elle qui calcule
 * app.org_ids avant que la RLS ne s'applique. Elle ne renvoie que des
 * identifiants d'organisation. Reportée telle quelle dans database/schema.sql.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE FUNCTION sigls.user_org_ids(p_user_id BIGINT) RETURNS BIGINT[]
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = sigls, pg_temp AS $$
  SELECT COALESCE(array_agg(DISTINCT org_id ORDER BY org_id), '{}')
  FROM (
    SELECT o.id AS org_id
      FROM user_role_scopes s JOIN organizations o ON o.is_active
     WHERE s.user_id = p_user_id AND s.scope_type = 'PLATEFORME'
       AND s.valid_from <= CURRENT_DATE AND (s.valid_to IS NULL OR s.valid_to >= CURRENT_DATE)
    UNION
    SELECT CASE s.scope_type
             WHEN 'ORGANISATION' THEN s.scope_id
             WHEN 'SITE'         THEN (SELECT organization_id FROM sites WHERE id = s.scope_id)
             WHEN 'ENTREPOT'     THEN (SELECT organization_id FROM warehouses WHERE id = s.scope_id)
             WHEN 'DIRECTION'    THEN (SELECT organization_id FROM departments WHERE id = s.scope_id)
             WHEN 'PROVINCE'     THEN u.organization_id
           END
      FROM user_role_scopes s JOIN users u ON u.id = s.user_id
     WHERE s.user_id = p_user_id AND s.scope_type <> 'PLATEFORME' AND u.status = 'ACTIF'
       AND s.valid_from <= CURRENT_DATE AND (s.valid_to IS NULL OR s.valid_to >= CURRENT_DATE)
  ) t
  WHERE org_id IS NOT NULL
$$;
SQL);
    }

    public function down(): void
    {
        DB::statement('DROP FUNCTION IF EXISTS sigls.user_org_ids(BIGINT)');
    }
};
