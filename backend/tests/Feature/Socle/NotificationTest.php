<?php

namespace Tests\Feature\Socle;

use Illuminate\Support\Facades\DB;

class NotificationTest extends SocleTestCase
{
    public function test_the_workflow_notifies_each_approver_then_the_requester_in_their_language(): void
    {
        DB::statement('RESET ROLE');
        DB::table('users')->where('id', $this->requester->id)->update(['preferred_locale' => 'en']);
        DB::statement('SET ROLE '.config('sigls.database.app_role'));

        $id = (int) $this->as($this->requester)->createRequest([], true)->assertCreated()->json('data.id');
        $number = $this->owner(fn () => DB::table('logistics_requests')->where('id', $id)->value('number'));

        // Étape 1 : le chef de la direction seulement, pas encore la logistique.
        $this->as($this->chief)->getJson('/api/v1/notifications')->assertOk()
            ->assertJsonPath('unread_count', 1)
            ->assertJsonPath('data.0.title', "Demande {$number} à valider")
            ->assertJsonPath('data.0.link', "/requests/{$id}");
        $this->as($this->logistician)->getJson('/api/v1/notifications/unread-count')->assertJsonPath('unread_count', 0);

        $this->as($this->chief)->decide($id, ['decision' => 'APPROUVE'])->assertOk();
        $this->as($this->logistician)->getJson('/api/v1/notifications/unread-count')->assertJsonPath('unread_count', 1);

        $this->as($this->logistician)->decide($id, ['decision' => 'APPROUVE'])->assertOk();
        $this->as($this->requester)->getJson('/api/v1/notifications?unread=1')->assertOk()
            ->assertJsonPath('data.0.title', "Request {$number} approved")
            ->assertJsonPath('data.0.category', 'VALIDATION');
    }

    public function test_a_user_reads_their_own_notifications_only(): void
    {
        $id = (int) $this->as($this->requester)->createRequest([], true)->assertCreated()->json('data.id');
        $this->as($this->chief)->decide($id, ['decision' => 'REJETE', 'comment' => 'Quantités excessives'])->assertOk();

        $list = $this->as($this->requester)->getJson('/api/v1/notifications')->assertOk()->assertJsonPath('unread_count', 1);
        $this->assertSame('Motif : Quantités excessives', $list->json('data.0.body'));
        $notification = (int) $list->json('data.0.id');

        $this->as($this->chief)->postJson("/api/v1/notifications/{$notification}/read")->assertNotFound();
        $this->as($this->requester)->postJson("/api/v1/notifications/{$notification}/read")->assertOk()->assertJsonPath('data.unread_count', 0);
        $this->as($this->chief)->postJson('/api/v1/notifications/read-all')->assertOk()->assertJsonPath('data.marked', 1);
        $this->as($this->chief)->getJson('/api/v1/notifications?unread=1')->assertOk()->assertJsonCount(0, 'data');
    }
}
