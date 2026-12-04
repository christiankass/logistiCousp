<?php

namespace Database\Seeders;

use App\Modules\Core\Support\Notifier;
use App\Modules\Requests\Services\RequestService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Socle (SOC) : compte d'auditeur, notifications des validations en
 * attente et d'une intervention affectée.
 *
 * Compte (même mot de passe que admin@sigls.local) :
 * - auditeur@sigls.local  Auditeur, INSP (journal d'audit en lecture seule)
 */
class SocleDemoSeeder extends Seeder
{
    /** @param  array<string, int>  $organizations  code => id */
    public function run(array $organizations): void
    {
        $email = 'auditeur@sigls.local';
        $auditor = (int) (DB::table('users')->where('email', $email)->value('id')
            ?? DB::table('users')->insertGetId([
                'organization_id' => $organizations['INSP'], 'full_name' => 'Béatrice Auditrice', 'email' => $email, 'preferred_locale' => 'fr',
                'password_hash' => password_hash((string) config('sigls.dev_admin_password'), PASSWORD_ARGON2ID),
            ]));
        DB::table('user_role_scopes')->insertOrIgnore([
            'user_id' => $auditor, 'role_id' => DB::table('roles')->where('code', 'AUDITEUR')->value('id'),
            'scope_type' => 'ORGANISATION', 'scope_id' => $organizations['INSP'],
        ]);

        // Demandes en attente : chaque valideur concerné est prévenu.
        foreach (DB::table('logistics_requests')->where('status', 'EN_VALIDATION')->orderBy('id')->pluck('id') as $request) {
            app(RequestService::class)->notifyApprovers((int) $request);
        }

        // Rappel d'entretien pour le technicien : montre une alerte non lue.
        $tech = DB::table('users')->where('email', 'technicien@sigls.local')->value('id');
        $ticket = DB::table('maintenance_tickets as t')->join('assets as a', 'a.id', '=', 't.asset_id')
            ->where('t.technician_id', $tech)->first(['t.id', 't.number', 't.description', 'a.inventory_number']);
        if ($tech !== null && $ticket !== null) {
            app(Notifier::class)->send([(int) $tech], 'MAINTENANCE', 'maintenance.assigned',
                ['number' => $ticket->number, 'target' => $ticket->inventory_number, 'description' => (string) $ticket->description],
                "/maintenance/{$ticket->id}", 'INFO', "demo:maintenance:{$ticket->id}");
        }
    }
}
