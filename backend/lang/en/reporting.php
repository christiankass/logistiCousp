<?php

return [
    'reports' => [
        'indicators' => 'Indicators',
        'warehouses' => 'Stock by warehouse',
        'stock_at_date' => 'Stock position',
    ],
    'indicators' => [
        'stock_availability' => 'Stock availability rate',
        'stockout' => 'Stock-out rate',
        'expiring_value' => 'Value of batches expiring within 90 days',
        'request_satisfaction' => 'Request fill rate',
        'processing_time' => 'Average request lead time',
        'fefo_compliance' => 'FEFO compliance rate',
        'fleet_availability' => 'Fleet availability',
        'maintenance_rate' => 'Equipment maintenance rate',
        'consumption' => 'Average fuel consumption: :type',
    ],
    'kinds' => [
        'rate' => 'rate (0 to 1)',
        'money_USD' => 'USD',
        'days' => 'days',
        'l_per_100km' => 'L/100 km',
    ],
    'costs' => [
        'purchases' => 'Logistics cost: purchases received',
        'fuel' => 'Logistics cost: fuel',
        'maintenance' => 'Logistics cost: maintenance',
    ],
    'vehicle_types' => [
        'BERLINE' => 'saloon', '4X4' => '4x4', 'PICKUP' => 'pick-up', 'MINIBUS' => 'minibus',
        'CAMION' => 'truck', 'MOTO' => 'motorbike', 'AMBULANCE' => 'ambulance', 'BATEAU' => 'boat',
    ],
    'snapshot' => 'Current position',
    'period' => 'Period from :from to :to',
    'columns' => [
        'indicator' => 'Indicator', 'value' => 'Value', 'unit' => 'Unit', 'target' => 'Target', 'basis' => 'Basis',
        'organization' => 'Organisation', 'warehouse' => 'Warehouse', 'name' => 'Name', 'references' => 'Items tracked',
        'available' => 'Items available', 'out' => 'Items out of stock', 'availability' => 'Availability rate',
        'stock_value' => 'Stock value (USD)', 'expiring_value' => 'Value expiring within 90 days (USD)',
        'product_code' => 'Item code', 'product' => 'Item', 'unit' => 'Unit', 'lot' => 'Batch', 'expiry' => 'Expiry', 'quantity' => 'Quantity',
    ],
];
