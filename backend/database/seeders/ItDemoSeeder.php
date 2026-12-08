<?php

namespace Database\Seeders;

use App\Modules\ItAssets\Services\ItExpiryAlerts;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Parc informatique de démonstration (développement uniquement) : module
 * INF dans les deux organisations, un responsable informatique, le
 * matériel du siège de l'INSP (salle serveur, réseau, postes, imprimante
 * en panne), des licences (dont une à renouveler et une échue) et des
 * contrats de support. L'ordinateur portable du Patrimoine reçoit sa fiche
 * technique. Ne crée rien en double.
 *
 * Compte (même mot de passe que admin@sigls.local) :
 * - informatique@sigls.local  Responsable informatique, INSP
 */
class ItDemoSeeder extends Seeder
{
    /** @param  array<string, int>  $organizations  code => id */
    public function run(array $organizations): void
    {
        foreach ($organizations as $orgId) {
            DB::table('organization_modules')->insertOrIgnore(['organization_id' => $orgId, 'module_code' => 'INF']);
        }
        $insp = $organizations['INSP'];
        $email = 'informatique@sigls.local';
        $it = (int) (DB::table('users')->where('email', $email)->value('id')
            ?? DB::table('users')->insertGetId([
                'organization_id' => $insp, 'full_name' => 'Joël Informaticien', 'email' => $email, 'preferred_locale' => 'fr',
                'password_hash' => password_hash((string) config('sigls.dev_admin_password'), PASSWORD_ARGON2ID),
            ]));
        $role = DB::table('roles')->where('code', 'RESP_INFO')->value('id');
        if (! DB::table('user_role_scopes')->where(['user_id' => $it, 'role_id' => $role])->exists()) {
            DB::table('user_role_scopes')->insert(['user_id' => $it, 'role_id' => $role, 'scope_type' => 'ORGANISATION', 'scope_id' => $insp]);
        }

        $site = DB::table('sites')->where(['organization_id' => $insp, 'code' => 'KIN-SIEGE'])->first();
        $category = DB::table('categories')->where('code', 'EQP-INFO')->value('id');
        if ($site === null || $category === null || DB::table('it_assets')->where('organization_id', $insp)->exists()) {
            return;
        }
        $user = fn (string $e) => DB::table('users')->where('email', $e)->value('id');
        $supplier = (int) (DB::table('suppliers')->where('code', 'KIN-INFO')->value('id')
            ?? DB::table('suppliers')->insertGetId(['code' => 'KIN-INFO', 'name' => 'Kin Informatique SARL', 'email' => 'contact@kin-informatique.example', 'phone' => '+243 81 000 0000', 'address' => 'Gombe, Kinshasa']));

        // Ordinateur portable du Patrimoine : fiche technique ajoutée.
        $laptop = DB::table('assets')->where('organization_id', $insp)->where('inventory_number', 'like', '%-EQP-INFO-%')->orderBy('id')->first();
        if ($laptop !== null) {
            DB::table('it_assets')->insert([
                'asset_id' => $laptop->id, 'organization_id' => $insp, 'it_type' => 'PORTABLE', 'hostname' => 'INSP-LT-042',
                'operating_system' => 'Windows 11 Pro', 'processor' => 'Intel Core i5-1345U', 'ram_gb' => 16, 'storage_gb' => 512, 'criticality' => 'NORMALE',
            ]);
            DB::table('assets')->where('id', $laptop->id)->update(['warranty_end' => now()->addMonths(10)->toDateString()]);
        }

        $devices = [
            'server' => ['Serveur de fichiers / File server', 'Dell', 'PowerEdge R650', 'DL-R650-7781', 8900, 'SERVEUR', 'insp-srv-01', '10.10.1.10', 'Windows Server 2022', 'Intel Xeon Silver 4314', 64, 4000, 'Salle serveur, baie A, U12 / Server room, rack A, U12', 'CRITIQUE', 40],
            'switch' => ['Commutateur 48 ports / 48-port switch', 'Cisco', 'Catalyst 9200L', 'CS-9200-5521', 3200, 'RESEAU', 'insp-sw-core', '10.10.1.2', 'Cisco IOS XE', null, null, null, 'Salle serveur, baie A, U40 / Server room, rack A, U40', 'HAUTE', 400],
            'firewall' => ['Pare-feu / Firewall', 'Fortinet', 'FortiGate 60F', 'FG60F-0193', 1100, 'SECURITE', 'insp-fw-01', '10.10.1.1', 'FortiOS 7.4', null, null, null, 'Salle serveur, baie A, U41 / Server room, rack A, U41', 'CRITIQUE', 200],
            'ups' => ['Onduleur 3 kVA / 3 kVA UPS', 'APC', 'Smart-UPS SRT 3000', 'APC-3000-4410', 2100, 'ONDULEUR', null, null, null, null, null, null, 'Salle serveur, baie A, bas / Server room, rack A, bottom', 'HAUTE', 120],
            'desktop' => ['Poste de travail / Desktop computer', 'HP', 'ProDesk 400 G9', 'HP-400-2290', 780, 'POSTE_FIXE', 'INSP-PC-017', '10.10.20.17', 'Windows 11 Pro', 'Intel Core i5-12500', 8, 256, 'Bureau logistique / Logistics office', 'NORMALE', 300],
            'spare' => ['Ordinateur portable de réserve / Spare laptop', 'Lenovo', 'ThinkPad E14', 'LN-E14-8804', 950, 'PORTABLE', 'INSP-LT-051', null, 'Windows 11 Pro', 'AMD Ryzen 5 7530U', 16, 512, 'Magasin informatique / IT store', 'NORMALE', 700],
            'printer' => ['Imprimante laser réseau / Network laser printer', 'HP', 'LaserJet Pro M507', 'HP-M507-3317', 640, 'IMPRIMANTE', 'insp-prn-02', '10.10.20.50', null, null, null, null, 'Secrétariat de direction / Executive office', 'NORMALE', -30],
        ];
        $ids = [];
        $year = (int) now()->format('Y');
        foreach ($devices as $key => [$designation, $brand, $model, $serial, $value, $type, $host, $ip, $os, $cpu, $ram, $disk, $location, $criticality, $warrantyDays]) {
            $seq = (int) DB::selectOne(<<<'SQL'
                INSERT INTO number_sequences (organization_id, doc_type, year, last_value) VALUES (?, 'PAT', ?, 1)
                ON CONFLICT (organization_id, doc_type, year) DO UPDATE SET last_value = number_sequences.last_value + 1
                RETURNING last_value
                SQL, [$insp, $year])->last_value;
            $number = sprintf('INSP-%s-EQP-INFO-%d-%05d', $site->code, $year, $seq);
            $id = (int) DB::table('assets')->insertGetId([
                'organization_id' => $insp, 'inventory_number' => $number, 'qr_payload' => 'SIGLS:PAT:'.$number, 'category_id' => $category,
                'designation' => $designation, 'brand' => $brand, 'model' => $model, 'serial_number' => $serial, 'acquisition_value' => $value,
                'currency' => 'USD', 'acquisition_date' => now()->subYear()->toDateString(), 'funding_source' => 'Budget État / State budget',
                'warranty_end' => now()->addDays($warrantyDays)->toDateString(), 'condition' => 'BON', 'site_id' => $site->id,
                'location_detail' => str_contains($location, 'baie') ? null : $location, 'useful_life_months' => 60,
            ]);
            DB::table('asset_events')->insert(['asset_id' => $id, 'event_type' => 'CREATION', 'to_status' => 'DISPONIBLE', 'details' => json_encode(['inventory_number' => $number]), 'performed_by' => $it]);
            DB::table('it_assets')->insert([
                'asset_id' => $id, 'organization_id' => $insp, 'it_type' => $type, 'hostname' => $host, 'ip_address' => $ip, 'operating_system' => $os,
                'processor' => $cpu, 'ram_gb' => $ram, 'storage_gb' => $disk, 'rack_location' => str_contains($location, 'baie') ? $location : null, 'criticality' => $criticality,
            ]);
            $ids[$key] = $id;
        }

        // Poste fixe attribué à la responsable logistique.
        $logistics = $user('logistique@sigls.local');
        if ($logistics !== null) {
            $doc = DB::selectOne('SELECT sigls.next_document_number(?, ?) AS n', [$insp, 'AFF'])->n;
            DB::table('asset_assignments')->insert(['asset_id' => $ids['desktop'], 'assignee_user_id' => $logistics, 'site_id' => $site->id, 'document_number' => $doc, 'assigned_by' => $it]);
            DB::table('assets')->where('id', $ids['desktop'])->update(['status' => 'AFFECTE']);
            DB::table('asset_events')->insert(['asset_id' => $ids['desktop'], 'event_type' => 'AFFECTATION', 'from_status' => 'DISPONIBLE', 'to_status' => 'AFFECTE', 'details' => json_encode(['document_number' => $doc]), 'performed_by' => $it]);
        }

        // Imprimante en panne : ticket de maintenance ouvert (RG-45).
        $reporter = $user('demandeur@sigls.local') ?? $it;
        $ticket = DB::selectOne('SELECT sigls.next_document_number(?, ?) AS n', [$insp, 'MNT'])->n;
        DB::table('maintenance_tickets')->insert([
            'organization_id' => $insp, 'number' => $ticket, 'asset_id' => $ids['printer'], 'ticket_type' => 'CORRECTIVE', 'priority' => 'NORMALE',
            'description' => 'Bourrages papier à chaque impression recto verso / Paper jams on every duplex print',
            'previous_asset_status' => 'DISPONIBLE', 'reported_by' => $reporter, 'status' => 'OUVERT', 'created_at' => now()->subHours(5),
        ]);
        DB::table('assets')->where('id', $ids['printer'])->update(['status' => 'EN_PANNE']);
        DB::table('asset_events')->insert(['asset_id' => $ids['printer'], 'event_type' => 'PANNE', 'from_status' => 'DISPONIBLE', 'to_status' => 'EN_PANNE', 'details' => json_encode(['ticket' => $ticket]), 'performed_by' => $reporter]);

        // Licences.
        $license = function (array $row) use ($insp, $it, $supplier): int {
            return (int) DB::table('software_licenses')->insertGetId($row + [
                'organization_id' => $insp, 'number' => DB::selectOne('SELECT sigls.next_document_number(?, ?) AS n', [$insp, 'LIC'])->n,
                'supplier_id' => $supplier, 'currency' => 'USD', 'created_by' => $it,
            ]);
        };
        $assignLicense = fn (int $licenseId, ?int $assetId, ?int $userId) => DB::table('license_assignments')->insert([
            'license_id' => $licenseId, 'asset_id' => $assetId, 'user_id' => $userId, 'assigned_by' => $it,
        ]);
        $m365 = $license(['name' => 'Microsoft 365 Business Standard', 'publisher' => 'Microsoft', 'license_type' => 'ABONNEMENT', 'seats' => 25,
            'valid_from' => now()->subYear()->addDays(25)->toDateString(), 'valid_to' => now()->addDays(25)->toDateString(), 'cost' => 3750,
            'license_key' => 'Locataire / Tenant: insp-rdc.onmicrosoft.com']);
        foreach (['demandeur@sigls.local', 'logistique@sigls.local', 'informatique@sigls.local', 'acheteur@sigls.local', 'finances@sigls.local'] as $e) {
            if (($u = $user($e)) !== null) {
                $assignLicense($m365, null, (int) $u);
            }
        }
        $winSrv = $license(['name' => 'Windows Server 2022 Standard', 'publisher' => 'Microsoft', 'version' => '2022', 'license_type' => 'PERPETUELLE', 'seats' => 2,
            'valid_from' => now()->subYear()->toDateString(), 'cost' => 1070, 'license_key' => 'XXXXX-XXXXX-XXXXX-XXXXX-7H3KQ']);
        $assignLicense($winSrv, $ids['server'], null);
        $antivirus = $license(['name' => 'Kaspersky Endpoint Security for Business', 'publisher' => 'Kaspersky', 'version' => '12', 'license_type' => 'ABONNEMENT', 'seats' => 10,
            'valid_from' => now()->subYear()->subDays(5)->toDateString(), 'valid_to' => now()->subDays(5)->toDateString(), 'cost' => 420]);
        foreach (array_filter([$laptop->id ?? null, $ids['desktop'], $ids['spare']]) as $assetId) {
            $assignLicense($antivirus, (int) $assetId, null);
        }
        $license(['name' => 'LibreOffice', 'publisher' => 'The Document Foundation', 'version' => '24.8', 'license_type' => 'LIBRE', 'supplier_id' => null]);

        // Contrats de support, de maintenance et de connectivité.
        $contract = function (array $row, array $assets) use ($insp, $it, $supplier): void {
            $id = (int) DB::table('it_contracts')->insertGetId($row + [
                'organization_id' => $insp, 'number' => DB::selectOne('SELECT sigls.next_document_number(?, ?) AS n', [$insp, 'CTI'])->n,
                'supplier_id' => $supplier, 'currency' => 'USD', 'created_by' => $it,
            ]);
            foreach ($assets as $assetId) {
                DB::table('it_contract_assets')->insert(['contract_id' => $id, 'asset_id' => $assetId]);
            }
        };
        $contract(['title' => 'Support constructeur du serveur / Server vendor support', 'contract_type' => 'SUPPORT', 'supplier_reference' => 'PS-INSP-2291',
            'start_date' => now()->subYear()->addDays(40)->toDateString(), 'end_date' => now()->addDays(40)->toDateString(),
            'service_level' => 'Intervention sur site J+1 ouvré / Next business day on site', 'support_contact' => '+243 81 000 0001', 'cost' => 650], [$ids['server']]);
        $contract(['title' => 'Maintenance onduleur et climatisation de la salle serveur / UPS and server room cooling maintenance', 'contract_type' => 'MAINTENANCE',
            'start_date' => now()->subMonths(4)->toDateString(), 'end_date' => now()->addMonths(8)->toDateString(),
            'service_level' => 'Visite trimestrielle, intervention sous 4 h / Quarterly visit, 4-hour response', 'cost' => 1800], [$ids['ups'], $ids['switch']]);
        $contract(['title' => 'Liaison internet fibre 50 Mbit/s / 50 Mbit/s fibre internet link', 'contract_type' => 'CONNECTIVITE',
            'start_date' => now()->subMonths(2)->toDateString(), 'end_date' => now()->addMonths(10)->toDateString(),
            'service_level' => 'Disponibilité 99,5 % / 99.5% availability', 'cost' => 4800], [$ids['firewall']]);

        app(ItExpiryAlerts::class)->run();
    }
}
