<?php

namespace Tests\Feature\Assets;

use Illuminate\Support\Facades\DB;

class AssetLifecycleTest extends AssetTestCase
{
    public function test_registration_gives_an_rg40_inventory_number_and_a_qr_payload(): void
    {
        $year = now()->format('Y');
        $r = $this->as($this->manager)->register()->assertCreated()
            ->assertJsonPath('data.inventory_number', "INSP-INSP-SIEGE-INFO-{$year}-00001")
            ->assertJsonPath('data.qr_payload', "SIGLS:PAT:INSP-INSP-SIEGE-INFO-{$year}-00001")
            ->assertJsonPath('data.status', 'DISPONIBLE')
            ->assertJsonPath('data.events.0.type', 'CREATION')
            ->assertJsonPath('data.can.assign', true);

        $this->register(['serial_number' => 'SN-002'])->assertCreated()
            ->assertJsonPath('data.inventory_number', "INSP-INSP-SIEGE-INFO-{$year}-00002");

        // Lecture par le QR code scanné ou par le numéro saisi.
        $this->getJson('/api/v1/assets/lookup?code='.urlencode((string) $r->json('data.qr_payload')))
            ->assertOk()->assertJsonPath('data.id', $r->json('data.id'));
        $this->getJson('/api/v1/assets/lookup?code='.strtolower((string) $r->json('data.inventory_number')))
            ->assertOk()->assertJsonPath('data.id', $r->json('data.id'));
    }

    public function test_duplicate_serial_number_is_refused(): void
    {
        $this->registered();
        $this->register()->assertStatus(422)->assertJsonPath('errors.0.code', 'SERIE_EN_DOUBLE');
    }

    public function test_only_one_active_assignment_then_return(): void
    {
        $id = $this->registered();
        $this->postIdempotent("/api/v1/assets/{$id}/assign", ['assignee_user_id' => $this->requester->id, 'department_id' => $this->lab])
            ->assertOk()
            ->assertJsonPath('data.status', 'AFFECTE')
            ->assertJsonPath('data.current_assignment.assignee.id', $this->requester->id)
            ->assertJsonPath('data.can.return', true);
        $this->assertStringStartsWith('AFF-INSP-', (string) $this->getJson("/api/v1/assets/{$id}")->json('data.current_assignment.document_number'));

        // RG-41 : une seule affectation active.
        $this->postIdempotent("/api/v1/assets/{$id}/assign", ['assignee_user_id' => $this->chief->id])
            ->assertStatus(409)->assertJsonPath('code', 'DEJA_AFFECTE');

        $this->postJson("/api/v1/assets/{$id}/return", ['condition' => 'MOYEN', 'note' => 'Clavier usé'])
            ->assertOk()->assertJsonPath('data.status', 'DISPONIBLE')->assertJsonPath('data.condition', 'MOYEN')
            ->assertJsonPath('data.current_assignment', null)
            ->assertJsonPath('data.events.0.type', 'RETOUR');
        $this->postJson("/api/v1/assets/{$id}/return", ['condition' => 'BON'])->assertStatus(409);

        $this->postIdempotent("/api/v1/assets/{$id}/assign", ['department_id' => $this->lab])->assertOk();
    }

    public function test_assignment_needs_a_recipient_of_the_same_organisation(): void
    {
        $id = $this->registered();
        $this->postIdempotent("/api/v1/assets/{$id}/assign", [])->assertStatus(422)->assertJsonPath('errors.0.code', 'BENEFICIAIRE_REQUIS');
        $this->postIdempotent("/api/v1/assets/{$id}/assign", ['assignee_user_id' => $this->outsider->id])
            ->assertStatus(422)->assertJsonPath('errors.0.code', 'BENEFICIAIRE_INVALIDE');
    }

    public function test_transfer_to_another_site_of_the_organisation(): void
    {
        $id = $this->registered();
        $this->postJson("/api/v1/assets/{$id}/transfer", ['site_id' => $this->siteAntenna, 'location_detail' => 'Bureau 2'])
            ->assertOk()->assertJsonPath('data.site.code', 'GOMA')->assertJsonPath('data.events.0.type', 'TRANSFERT');
        $this->postJson("/api/v1/assets/{$id}/transfer", ['site_id' => $this->siteAntenna])
            ->assertStatus(422)->assertJsonPath('errors.0.code', 'MEME_SITE');
        $cousSite = (int) $this->owner(fn () => DB::table('sites')->where('code', 'COUSP-SIEGE')->value('id'));
        $this->postJson("/api/v1/assets/{$id}/transfer", ['site_id' => $cousSite])
            ->assertStatus(422)->assertJsonPath('errors.0.code', 'SITE_INVALIDE');

        // Un équipement affecté doit d'abord être rendu.
        $this->postIdempotent("/api/v1/assets/{$id}/assign", ['department_id' => $this->lab])->assertOk();
        $this->postJson("/api/v1/assets/{$id}/transfer", ['site_id' => $this->siteInsp])->assertStatus(409);
    }

    public function test_disposal_needs_another_approver_and_is_final(): void
    {
        $id = $this->registered();
        $this->postIdempotent("/api/v1/assets/{$id}/assign", ['assignee_user_id' => $this->requester->id])->assertOk();
        $this->postIdempotent("/api/v1/assets/{$id}/disposal", ['reason' => 'Carte mère hors service', 'disposal_mode' => 'RECYCLAGE'])
            ->assertCreated()->assertJsonPath('data.disposal.proposed_by', $this->manager->full_name)
            ->assertJsonPath('data.can.decide_disposal', false);
        $this->postIdempotent("/api/v1/assets/{$id}/disposal", ['reason' => 'Encore', 'disposal_mode' => 'DON'])->assertStatus(409);

        // RG-02 : l'auteur de la proposition ne peut pas l'approuver.
        $this->owner(fn () => $this->grantRole($this->manager, 'RESP_LOG', 'ORGANISATION', $this->insp));
        $this->postJson("/api/v1/assets/{$id}/disposal/decision", ['decision' => 'APPROUVE'])
            ->assertForbidden()->assertJsonPath('code', 'SEPARATION_TACHES');

        $this->as($this->requester)->postJson("/api/v1/assets/{$id}/disposal/decision", ['decision' => 'APPROUVE'])->assertForbidden();

        $this->as($this->approver)->getJson("/api/v1/assets/{$id}")->assertJsonPath('data.can.decide_disposal', true);
        $this->postJson("/api/v1/assets/{$id}/disposal/decision", ['decision' => 'APPROUVE', 'comment' => 'PV signé'])
            ->assertOk()->assertJsonPath('data.status', 'REFORME')->assertJsonPath('data.current_assignment', null)
            ->assertJsonPath('data.disposal.approved_by', $this->approver->full_name)
            ->assertJsonPath('data.can.edit', false);

        // Définitive : plus aucune modification.
        $this->as($this->manager)->patchJson("/api/v1/assets/{$id}", ['designation' => 'Autre'])->assertStatus(409);
        $this->owner(fn () => $this->assertSame('REFORME', DB::table('assets')->where('id', $id)->value('status')));
    }

    public function test_rejected_disposal_is_withdrawn_with_a_reason(): void
    {
        $id = $this->registered();
        $this->postIdempotent("/api/v1/assets/{$id}/disposal", ['reason' => 'Écran cassé', 'disposal_mode' => 'DESTRUCTION'])->assertCreated();
        $this->as($this->approver)->postJson("/api/v1/assets/{$id}/disposal/decision", ['decision' => 'REJETE'])
            ->assertStatus(422)->assertJsonPath('errors.0.code', 'MOTIF_REQUIS');
        $this->postJson("/api/v1/assets/{$id}/disposal/decision", ['decision' => 'REJETE', 'comment' => 'Réparable'])
            ->assertOk()->assertJsonPath('data.disposal', null)->assertJsonPath('data.status', 'DISPONIBLE');
    }

    public function test_list_views_and_search(): void
    {
        $a = $this->registered();
        $this->registered(['serial_number' => 'SN-9', 'designation' => 'Imprimante laser']);
        $this->postIdempotent("/api/v1/assets/{$a}/assign", ['department_id' => $this->lab])->assertOk();

        $this->getJson('/api/v1/assets')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('can.create', true);
        $this->getJson('/api/v1/assets?view=assigned')->assertJsonCount(1, 'data')->assertJsonPath('data.0.assigned_to', 'Laboratoire');
        $this->getJson('/api/v1/assets?q=imprim')->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/assets?limit=1')->assertJsonCount(1, 'data')->assertJsonPath('next_cursor', fn ($c) => is_string($c));
        $this->getJson('/api/v1/assets/options')->assertOk()->assertJsonPath('data.categories.0.code', 'INFO');
    }
}
