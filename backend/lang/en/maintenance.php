<?php

return [
    'stock_reason' => 'Parts for maintenance ticket :number',
    'rules' => [
        'BIEN_REQUIS' => 'Select an equipment item or a vehicle (one or the other).',
        'BIEN_REFORME' => 'This item has been disposed of: it can no longer be maintained.',
        'INTERVENANT_REQUIS' => 'Select a technician or an external provider.',
        'TECHNICIEN_INVALIDE' => 'This technician does not work at this item\'s site.',
        'PRODUIT_REQUIS' => 'Select the stock item to issue.',
        'ENTREPOT_INVALIDE' => 'This warehouse does not belong to the ticket\'s organisation.',
        'DESCRIPTION_REQUISE' => 'Describe the part used.',
        'MOTIF_REQUIS' => 'Give the reason for rejecting the repair.',
        'INTERVALLE_REQUIS' => 'Set an interval in days or in kilometres.',
        'KM_VEHICULE' => 'A kilometre interval only applies to a vehicle.',
    ],
    'state' => [
        'not_assignable' => 'This ticket can no longer be assigned: work has started.',
        'not_assigned' => 'The ticket must be assigned before work starts.',
        'not_in_progress' => 'Work on this ticket is not in progress.',
        'not_waiting' => 'This ticket is not waiting for parts.',
        'parts_closed' => 'Parts can no longer be added to this ticket.',
        'not_resolved' => 'Only a resolved ticket can be validated.',
        'not_cancellable' => 'Only a ticket whose work has not started can be cancelled.',
        'vehicle_on_mission' => 'The vehicle is on a mission: work will start when it returns.',
    ],
];
