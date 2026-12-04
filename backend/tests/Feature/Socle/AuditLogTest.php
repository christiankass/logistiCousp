<?php

namespace Tests\Feature\Socle;

class AuditLogTest extends SocleTestCase
{
    public function test_an_auditor_sees_who_changed_what_within_their_organization(): void
    {
        $auditor = $this->userWith('audit@example.org', 'AUDITEUR', 'ORGANISATION', $this->insp);
        $cousAuditor = $this->userWith('audit.cousp@example.org', 'AUDITEUR', 'ORGANISATION', $this->cousp, $this->cousp);
        $id = (int) $this->as($this->requester)->createRequest([], true)->assertCreated()->json('data.id');

        $logs = $this->as($auditor)->getJson("/api/v1/audit-logs?entity=logistics_requests&entity_id={$id}")->assertOk();
        $actions = array_column($logs->json('data'), 'action');
        $this->assertContains('INSERT', $actions);
        $this->assertContains('UPDATE', $actions);
        $update = collect($logs->json('data'))->firstWhere('action', 'UPDATE');
        $this->assertSame($this->requester->id, $update['user']['id']);
        $status = collect($update['changes'])->firstWhere('field', 'status');
        $this->assertNotNull($status);
        $this->assertNotSame($status['old'], $status['new']);

        $this->as($auditor)->getJson('/api/v1/audit-logs/options')->assertOk()->assertJsonFragment(['logistics_requests']);
        $this->as($cousAuditor)->getJson("/api/v1/audit-logs?entity=logistics_requests&entity_id={$id}")->assertOk()->assertJsonCount(0, 'data');
        $this->as($this->requester)->getJson('/api/v1/audit-logs')->assertForbidden();
    }

    public function test_passwords_never_leave_the_audit_log(): void
    {
        $admin = $this->userWith('admin@example.org', 'ADMIN', 'ORGANISATION', $this->insp);
        $this->createUser($this->insp, 'nouveau@example.org');

        $rows = $this->as($admin)->getJson('/api/v1/audit-logs?entity=users&action=INSERT')->assertOk()->json('data');
        $this->assertNotEmpty($rows);
        foreach ($rows as $row) {
            $hash = collect($row['changes'])->firstWhere('field', 'password_hash');
            $this->assertTrue($hash === null || $hash['new'] === '••••');
        }
    }
}
