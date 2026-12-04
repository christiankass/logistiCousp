<?php

namespace Tests\Feature\Maintenance;

use App\Modules\Core\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Fleet\FleetTestCase;

/**
 * Base des tests Maintenance : modules PAT, FLT et MNT actifs, un
 * technicien du siège, un ordinateur enregistré et le véhicule du parc,
 * puis les requêtes sous sigls_app (RLS).
 */
abstract class MaintenanceTestCase extends FleetTestCase
{
    protected User $technician;

    protected int $asset;

    protected function setUp(): void
    {
        parent::setUp();
        DB::statement('RESET ROLE');
        foreach ([$this->insp, $this->cousp] as $org) {
            foreach (['PAT', 'MNT'] as $module) {
                DB::table('organization_modules')->insert(['organization_id' => $org, 'module_code' => $module]);
            }
        }
        $category = (int) DB::table('categories')->insertGetId([
            'code' => 'INFO', 'kind' => 'EQUIPEMENT', 'name' => json_encode(['fr' => 'Informatique', 'en' => 'IT equipment']),
        ]);
        $this->technician = $this->userWith('tech@example.org', 'TECHNICIEN', 'SITE', $this->siteInsp);
        DB::statement('SET ROLE '.config('sigls.database.app_role'));

        $this->asset = (int) $this->as($this->fleetManager)->postIdempotent('/api/v1/assets', [
            'site_id' => $this->siteInsp, 'category_id' => $category, 'designation' => 'Ordinateur portable',
            'acquisition_date' => now()->subMonth()->toDateString(), 'acquisition_value' => 1200,
        ])->assertCreated()->json('data.id');
    }

    /** @param  array<string, mixed>  $body */
    protected function report(array $body = []): TestResponse
    {
        return $this->postIdempotent('/api/v1/maintenance/tickets', $body + [
            'asset_id' => $this->asset, 'description' => 'L\'écran ne s\'allume plus', 'priority' => 'HAUTE',
        ]);
    }

    /** @param  array<string, mixed>  $body */
    protected function act(int $id, string $action, array $body = []): TestResponse
    {
        return $this->postJson("/api/v1/maintenance/tickets/{$id}/{$action}", $body);
    }

    protected function assetStatus(): string
    {
        return (string) $this->owner(fn () => DB::table('assets')->where('id', $this->asset)->value('status'));
    }

    protected function vehicleStatus(): string
    {
        return (string) $this->owner(fn () => DB::table('vehicles')->where('id', $this->vehicle)->value('status'));
    }

    /** Ticket correctif affecté au technicien et en cours. */
    protected function ticketInProgress(): int
    {
        $id = (int) $this->as($this->requester)->report()->assertCreated()->json('data.id');
        $this->as($this->fleetManager)->act($id, 'assign', ['technician_id' => $this->technician->id])->assertOk();
        $this->as($this->technician)->act($id, 'start')->assertOk()->assertJsonPath('data.status', 'EN_COURS');

        return $id;
    }
}
