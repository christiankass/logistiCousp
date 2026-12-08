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
    'request' => [
        'to_validate' => [
            'title' => 'Request :number to approve',
            'body' => ':requester is requesting supplies for :destination.',
        ],
        'approved' => [
            'title' => 'Request :number approved',
            'body' => 'Your request is approved; stock is reserved until it is prepared.',
        ],
        'rejected' => [
            'title' => 'Request :number rejected',
            'body' => 'Reason: :reason',
        ],
        'returned' => [
            'title' => 'Request :number sent back for changes',
            'body' => 'Reason: :reason. Edit it and submit it again.',
        ],
        'shipped' => [
            'title' => 'Request :number shipped',
            'body' => 'The supplies are on their way. Confirm receipt when they arrive.',
        ],
    ],
    'it' => [
        'license_expiring' => [
            'title' => 'Licence to renew: :name',
            'body' => 'Licence :number (:name) expires on :date.',
        ],
        'contract_expiring' => [
            'title' => 'Contract to renew: :name',
            'body' => 'Contract :number (:name) expires on :date.',
        ],
        'warranty_expiring' => [
            'title' => 'Warranty ending: :number',
            'body' => 'The warranty of :name (:number) ends on :date.',
        ],
    ],
    'maintenance' => [
        'assigned' => [
            'title' => 'Job :number assigned to you',
            'body' => ':target: :description',
        ],
        'resolved' => [
            'title' => 'Repair :number to validate',
            'body' => ':target: repair reported as done by :technician.',
        ],
    ],
    'account' => [
        'suspended_inactive' => [
            'title' => 'Account of :name suspended',
            'body' => 'The account :email was suspended automatically after :days days without signing in (RG-05). Reactivate it in account administration if needed.',
        ],
    ],
    'transfer' => [
        'to_validate' => [
            'title' => 'Transfer :number to validate',
            'body' => 'Stock transfer to :destination, waiting for your validation.',
        ],
        'shipped' => [
            'title' => 'Transfer :number on its way',
            'body' => 'Stock is arriving from :source. Receive it and report any differences.',
        ],
        'discrepancy' => [
            'title' => 'Difference on receipt of transfer :number',
            'body' => 'The recipient received a different quantity from what was shipped; the reason is on the transfer.',
        ],
    ],
];
