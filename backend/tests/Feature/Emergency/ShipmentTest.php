<?php

namespace Tests\Feature\Emergency;

class ShipmentTest extends EmergencyTestCase
{
    public function test_a_shipment_is_tracked_until_delivery(): void
    {
        $op = $this->openOperation();
        $requestId = (int) $this->as($this->outsider)->mobilize($op, 30)->json('data.request_id');
        $this->as($this->coordinator)->decide($requestId, ['decision' => 'APPROUVE'])->assertOk();

        $this->as($this->outsider)->postIdempotent('/api/v1/shipments', ['request_id' => $requestId])
            ->assertStatus(422)->assertJsonPath('errors.0.code', 'TRANSPORT_REQUIS');
        $id = (int) $this->postIdempotent('/api/v1/shipments', ['request_id' => $requestId, 'carrier' => 'CAA Fret', 'waybill_number' => 'LTA-778'])
            ->assertCreated()->assertJsonPath('data.status', 'PREPAREE')->assertJsonPath('data.operation.id', $op)->json('data.id');

        $this->postIdempotent("/api/v1/shipments/{$id}/events", ['status' => 'LIVREE', 'received_by_name' => 'X'])->assertStatus(409);
        $this->postIdempotent("/api/v1/shipments/{$id}/events", ['status' => 'EN_TRANSIT', 'location' => 'Aéroport de N\'djili', 'latitude' => -4.385, 'longitude' => 15.444])
            ->assertCreated()->assertJsonPath('data.status', 'EN_TRANSIT')->assertJsonPath('data.last_location', 'Aéroport de N\'djili');
        $this->postIdempotent("/api/v1/shipments/{$id}/events", ['status' => 'LIVREE'])->assertStatus(422)
            ->assertJsonPath('errors.0.code', 'RECEPTIONNAIRE_REQUIS');
        $this->postIdempotent("/api/v1/shipments/{$id}/events", ['status' => 'LIVREE', 'received_by_name' => 'Dr Mbala, ZS Limete', 'location' => 'Limete'])
            ->assertCreated()->assertJsonPath('data.status', 'LIVREE')->assertJsonCount(3, 'data.events')->assertJsonPath('data.can.track', false);
        $this->assertContains('shipment.delivered', array_column($this->notificationsOf($this->outsider), 'template_key'));

        $this->getJson("/api/v1/shipments?emergency_operation_id={$op}")->assertOk()->assertJsonPath('data.0.id', $id);
        $this->as($this->logistician)->getJson("/api/v1/shipments/{$id}")->assertNotFound();
    }
}
