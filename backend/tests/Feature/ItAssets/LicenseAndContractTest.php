<?php

namespace Tests\Feature\ItAssets;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

class LicenseAndContractTest extends ItTestCase
{
    public function test_licence_seats_are_counted_and_cannot_be_exceeded(): void
    {
        $server = $this->itRegistered();
        $id = (int) $this->as($this->itManager)->license()->assertCreated()
            ->assertJsonPath('data.seats_used', 0)->assertJsonPath('data.license_key', 'SECRET-KEY-123')->json('data.id');
        $this->assertStringStartsWith('LIC-INSP-', (string) $this->getJson("/api/v1/it/licenses/{$id}")->json('data.number'));

        $this->postIdempotent("/api/v1/it/licenses/{$id}/assignments", ['asset_id' => $server])->assertOk()->assertJsonPath('data.seats_used', 1);
        $this->postIdempotent("/api/v1/it/licenses/{$id}/assignments", ['asset_id' => $server])->assertStatus(409)->assertJsonPath('code', 'DEJA_ATTRIBUEE');
        $this->postIdempotent("/api/v1/it/licenses/{$id}/assignments", ['user_id' => $this->requester->id])->assertOk()
            ->assertJsonPath('data.seats_used', 2)->assertJsonPath('data.can.assign', false);
        $this->postIdempotent("/api/v1/it/licenses/{$id}/assignments", ['user_id' => $this->chief->id])->assertStatus(409)->assertJsonPath('code', 'POSTES_EPUISES');
        $this->postIdempotent("/api/v1/it/licenses/{$id}/assignments", ['user_id' => $this->outsider->id])->assertStatus(409);
        $this->postIdempotent("/api/v1/it/licenses/{$id}/assignments", ['asset_id' => $server, 'user_id' => $this->chief->id])->assertStatus(409);

        // Réduire les postes sous l'usage est refusé ; libérer un poste le rend disponible.
        $this->patchJson("/api/v1/it/licenses/{$id}", ['seats' => 1])->assertStatus(422)->assertJsonPath('errors.0.code', 'POSTES_INSUFFISANTS');
        $assignment = (int) $this->getJson("/api/v1/it/licenses/{$id}")->json('data.assignments.0.id');
        $this->postJson("/api/v1/it/licenses/{$id}/assignments/{$assignment}/release")->assertOk()->assertJsonPath('data.seats_used', 1);
        $this->postJson("/api/v1/it/licenses/{$id}/assignments/{$assignment}/release")->assertStatus(409);
        $this->postIdempotent("/api/v1/it/licenses/{$id}/assignments", ['user_id' => $this->outsider->id])
            ->assertStatus(422)->assertJsonPath('errors.0.code', 'BENEFICIAIRE_INVALIDE');

        // L'agent voit sa licence dans « Mon matériel ».
        $this->as($this->requester)->getJson('/api/v1/it/mine')->assertOk()->assertJsonPath('data.licenses.0.name', 'Microsoft 365');
    }

    public function test_licence_key_is_only_shown_to_it_managers_and_expired_licences_cannot_be_assigned(): void
    {
        $id = (int) $this->as($this->itManager)->license(['valid_from' => now()->subYear()->toDateString(), 'valid_to' => now()->subDay()->toDateString()])
            ->assertCreated()->json('data.id');
        $this->as($this->approver)->getJson("/api/v1/it/licenses/{$id}")->assertOk()
            ->assertJsonPath('data.license_key', null)->assertJsonPath('data.has_key', true)->assertJsonPath('data.can.edit', false);
        $this->as($this->itManager)->postIdempotent("/api/v1/it/licenses/{$id}/assignments", ['user_id' => $this->requester->id])
            ->assertStatus(409)->assertJsonPath('errors.0.message', __('it.state.license_expired'));
        $this->getJson('/api/v1/it/licenses?view=expired')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.expiry', 'expired');
        $this->license(['valid_from' => now()->toDateString(), 'valid_to' => now()->subDay()->toDateString()])
            ->assertStatus(422)->assertJsonPath('errors.0.code', 'DATES_INCOHERENTES');
    }

    public function test_contracts_cover_it_equipment_and_feed_the_renewals(): void
    {
        $server = $this->itRegistered();
        $plain = $this->registered(['serial_number' => 'FRIGO-1']);   // équipement du patrimoine sans fiche informatique
        $body = [
            'organization_id' => $this->insp, 'title' => 'Support serveur', 'contract_type' => 'SUPPORT', 'supplier_id' => $this->supplier,
            'start_date' => now()->subYear()->toDateString(), 'end_date' => now()->addDays(20)->toDateString(),
            'service_level' => 'J+1 ouvré', 'asset_ids' => [$server],
        ];
        $this->as($this->itManager)->postIdempotent('/api/v1/it/contracts', ['asset_ids' => [$server, $plain]] + $body)
            ->assertStatus(422)->assertJsonPath('errors.0.code', 'EQUIPEMENT_INVALIDE');
        $id = (int) $this->postIdempotent('/api/v1/it/contracts', $body)->assertCreated()
            ->assertJsonPath('data.assets_count', 1)->assertJsonPath('data.expiry', 'soon')->json('data.id');

        $this->getJson("/api/v1/it/equipment/{$server}")->assertOk()->assertJsonPath('data.contracts.0.id', $id);
        $this->getJson('/api/v1/it/contracts?view=expiring')->assertOk()->assertJsonCount(1, 'data');
        $renewals = collect($this->getJson('/api/v1/it/overview')->assertOk()->json('data.renewals'));
        $this->assertEqualsCanonicalizing(['contract', 'warranty'], $renewals->pluck('kind')->all());

        $this->patchJson("/api/v1/it/contracts/{$id}", ['asset_ids' => [], 'is_active' => false])->assertOk()->assertJsonPath('data.assets_count', 0);
        $this->as($this->outsider)->getJson("/api/v1/it/contracts/{$id}")->assertNotFound();
    }

    public function test_daily_alerts_warn_it_managers_once(): void
    {
        $this->itRegistered();
        $this->as($this->itManager)->license(['valid_to' => now()->addDays(10)->toDateString()])->assertCreated();
        DB::statement('RESET ROLE');
        Artisan::call('sigls:it-expiry-alerts');
        Artisan::call('sigls:it-expiry-alerts');
        $keys = DB::table('notifications')->where('user_id', $this->itManager->id)->pluck('template_key')->sort()->values()->all();
        $this->assertSame(['it.license_expiring', 'it.warranty_expiring'], $keys);
        $this->assertSame(0, DB::table('notifications')->where('user_id', $this->requester->id)->count());
    }
}
