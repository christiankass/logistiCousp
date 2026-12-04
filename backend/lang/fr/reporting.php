<?php

return [
    'reports' => [
        'indicators' => 'Indicateurs',
        'warehouses' => 'Stock par entrepot',
        'stock_at_date' => 'Etat du stock',
    ],
    'indicators' => [
        'stock_availability' => 'Taux de disponibilité du stock',
        'stockout' => 'Taux de rupture',
        'expiring_value' => 'Valeur des lots expirant dans moins de 90 jours',
        'request_satisfaction' => 'Taux de satisfaction des demandes',
        'processing_time' => 'Délai moyen de traitement des demandes',
        'fefo_compliance' => 'Taux de respect FEFO',
        'fleet_availability' => 'Disponibilité du parc',
        'maintenance_rate' => 'Taux de maintenance des équipements',
        'consumption' => 'Consommation moyenne : :type',
    ],
    'kinds' => [
        'rate' => 'taux (0 à 1)',
        'money_USD' => 'USD',
        'days' => 'jours',
        'l_per_100km' => 'L/100 km',
    ],
    'costs' => [
        'purchases' => 'Coût logistique : achats reçus',
        'fuel' => 'Coût logistique : carburant',
        'maintenance' => 'Coût logistique : maintenance',
    ],
    'vehicle_types' => [
        'BERLINE' => 'berline', '4X4' => '4x4', 'PICKUP' => 'pick-up', 'MINIBUS' => 'minibus',
        'CAMION' => 'camion', 'MOTO' => 'moto', 'AMBULANCE' => 'ambulance', 'BATEAU' => 'bateau',
    ],
    'snapshot' => 'État actuel',
    'period' => 'Période du :from au :to',
    'columns' => [
        'indicator' => 'Indicateur', 'value' => 'Valeur', 'unit' => 'Unité', 'target' => 'Cible', 'basis' => 'Base de calcul',
        'organization' => 'Organisation', 'warehouse' => 'Entrepôt', 'name' => 'Nom', 'references' => 'Références suivies',
        'available' => 'Références disponibles', 'out' => 'Références en rupture', 'availability' => 'Taux de disponibilité',
        'stock_value' => 'Valeur du stock (USD)', 'expiring_value' => 'Valeur expirant sous 90 jours (USD)',
        'product_code' => 'Code article', 'product' => 'Article', 'unit' => 'Unité', 'lot' => 'Lot', 'expiry' => 'Péremption', 'quantity' => 'Quantité',
    ],
];
