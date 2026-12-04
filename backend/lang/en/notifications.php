<?php

// Notification titles and bodies, rendered in the recipient's language.
return [
    'emergency' => [
        'opened' => [
            'title' => 'Emergency operation opened: :code',
            'body' => ':name (:hazard, :province). Linked requests follow the short emergency workflow.',
        ],
        'preempted' => [
            'title' => 'Reserved stock taken back for emergency :code',
            'body' => 'Your request :request lost its reservation to operation :code (RG-50). It goes back for arbitration.',
        ],
        'deployed' => [
            'title' => 'Deployment: :code',
            'body' => 'You are deployed on operation :name as :role from :from.',
        ],
    ],
    'shipment' => [
        'delivered' => [
            'title' => 'Shipment :number delivered',
            'body' => 'Shipment :number (:status) was received by :receiver.',
        ],
    ],
];
