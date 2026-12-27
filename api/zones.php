<?php
/**
 * VITACITY - Zones API (FIXED)
 * GET /api/zones.php - Get all zones with real-time occupancy
 * GET /api/zones.php?id=Z1 - Get specific zone with slots
 */

require_once __DIR__ . '/db.php';

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit(0);
}

$zoneId = $_GET['id'] ?? null;

try {
    if ($zoneId) {
        // Get specific zone with all slots
        $zone = adminFetchOne("
            SELECT * FROM zones WHERE id = :id
        ", ['id' => $zoneId]);
        
        if (!$zone) {
            sendJSON(['error' => 'Zone not found'], 404);
        }
        
        // Get all slots for this zone with type counts
        $slots = adminFetchAll("
            SELECT 
                id, slot_number, slot_type, state, sensor_status,
                qr_code, last_occupied_at
            FROM parking_slots
            WHERE zone_id = :zone_id
            ORDER BY slot_number
        ", ['zone_id' => $zoneId]);
        
        // Calculate occupancy by type
        $slotStats = [
            'total' => count($slots),
            'available' => count(array_filter($slots, fn($s) => $s['state'] === 'available')),
            'occupied' => count(array_filter($slots, fn($s) => $s['state'] === 'occupied')),
            'reserved' => count(array_filter($slots, fn($s) => $s['state'] === 'reserved')),
            'maintenance' => count(array_filter($slots, fn($s) => $s['state'] === 'maintenance')),
            'by_type' => [
                'Standard' => count(array_filter($slots, fn($s) => $s['slot_type'] === 'Standard')),
                'Premium' => count(array_filter($slots, fn($s) => $s['slot_type'] === 'Premium')),
                'EV' => count(array_filter($slots, fn($s) => $s['slot_type'] === 'EV')),
                'Disabled' => count(array_filter($slots, fn($s) => $s['slot_type'] === 'Disabled'))
            ]
        ];
        
        sendJSON([
            'zone' => [
                'id' => $zone['id'],
                'name' => $zone['name'],
                'address' => $zone['address'] ?? null,
                'latitude' => floatval($zone['latitude']),
                'longitude' => floatval($zone['longitude']),
                'total_slots' => intval($zone['total_slots']),
                'total' => intval($zone['total_slots']),
                'occupied' => $slotStats['occupied'],
                'available' => $slotStats['available'],
                'reserved' => $slotStats['reserved'],
                'maintenance' => $slotStats['maintenance'],
                'occupied_slots' => $slotStats['occupied'],
                'available_slots' => $slotStats['available'],
                'slot_types' => $slotStats['by_type'],
                'base_price' => floatval($zone['base_price_per_hour']),
                'dynamic_price' => floatval($zone['dynamic_price_per_hour'] ?? $zone['base_price_per_hour']),
                'price' => floatval($zone['dynamic_price_per_hour'] ?? $zone['base_price_per_hour']),
                'hourly_rate' => floatval($zone['dynamic_price_per_hour'] ?? $zone['base_price_per_hour']),
                'congestion_level' => $zone['congestion_level'],
                'congestion' => $zone['congestion_level'],
                'status' => $zone['status']
            ],
            'slots' => array_map(function($slot) {
                $priceMultiplier = [
                    'Standard' => 1.0,
                    'Premium' => 1.5,
                    'EV' => 1.2,
                    'Disabled' => 0.8
                ][$slot['slot_type']] ?? 1.0;
                
                return [
                    'id' => $slot['id'],
                    'slot_number' => intval($slot['slot_number']),
                    'type' => $slot['slot_type'],
                    'state' => $slot['state'],
                    'sensor_status' => (bool)$slot['sensor_status'],
                    'qr_code' => $slot['qr_code'],
                    'price_multiplier' => $priceMultiplier,
                    'icon' => [
                        'Standard' => '🚗',
                        'Premium' => '⭐',
                        'EV' => '🔌',
                        'Disabled' => '♿'
                    ][$slot['slot_type']] ?? '🚗'
                ];
            }, $slots)
        ]);
        
    } else {
        // Get all zones with occupancy stats
        $zones = adminFetchAll("
            SELECT 
                z.id,
                z.name,
                z.address,
                z.latitude,
                z.longitude,
                z.total_slots,
                z.base_price_per_hour,
                z.dynamic_price_per_hour,
                z.congestion_level,
                z.rating,
                z.status,
                COUNT(CASE WHEN ps.state = 'occupied' THEN 1 END) as occupied_count,
                COUNT(CASE WHEN ps.state = 'available' THEN 1 END) as available_count,
                COUNT(CASE WHEN ps.state = 'reserved' THEN 1 END) as reserved_count,
                COUNT(CASE WHEN ps.state = 'maintenance' THEN 1 END) as maintenance_count,
                COUNT(CASE WHEN ps.slot_type = 'Standard' THEN 1 END) as standard_count,
                COUNT(CASE WHEN ps.slot_type = 'Premium' THEN 1 END) as premium_count,
                COUNT(CASE WHEN ps.slot_type = 'EV' THEN 1 END) as ev_count,
                COUNT(CASE WHEN ps.slot_type = 'Disabled' THEN 1 END) as disabled_count
            FROM zones z
            LEFT JOIN parking_slots ps ON z.id = ps.zone_id
            GROUP BY z.id, z.name, z.latitude, z.longitude, z.total_slots, 
                     z.base_price_per_hour, z.dynamic_price_per_hour, 
                     z.congestion_level, z.rating, z.status
            ORDER BY z.id
        ");
        
        if (empty($zones)) {
            sendJSON([
                'error' => 'No zones found',
                'message' => 'Please import seed.sql in Supabase',
                'zones' => []
            ]);
        }
        
        sendJSON([
            'zones' => array_map(function($zone) {
                $total = intval($zone['total_slots']);
                $occupied = intval($zone['occupied_count']);
                $available = intval($zone['available_count']);
                $occupancy = $total > 0 ? round(($occupied / $total) * 100, 2) : 0;
                
                return [
                    'id' => $zone['id'],
                    'name' => $zone['name'],
                    'address' => $zone['address'] ?? null,
                    'latitude' => floatval($zone['latitude']),
                    'longitude' => floatval($zone['longitude']),
                    'total' => $total,
                    'total_slots' => $total,
                    'occupied' => $occupied,
                    'available' => $available,
                    'reserved' => intval($zone['reserved_count']),
                    'maintenance' => intval($zone['maintenance_count']),
                    'occupied_slots' => $occupied,
                    'available_slots' => $available,
                    'occupancy_percent' => $occupancy,
                    'price' => floatval($zone['dynamic_price_per_hour'] ?? $zone['base_price_per_hour']),
                    'hourly_rate' => floatval($zone['dynamic_price_per_hour'] ?? $zone['base_price_per_hour']),
                    'base_price' => floatval($zone['base_price_per_hour']),
                    'congestion' => $zone['congestion_level'],
                    'congestion_level' => $zone['congestion_level'],
                    'rating' => floatval($zone['rating']),
                    'status' => $zone['status'],
                    'slot_types' => [
                        'Standard' => intval($zone['standard_count']),
                        'Premium' => intval($zone['premium_count']),
                        'EV' => intval($zone['ev_count']),
                        'Disabled' => intval($zone['disabled_count'])
                    ]
                ];
            }, $zones),
            'total_zones' => count($zones),
            'timestamp' => date('Y-m-d H:i:s')
        ]);
    }
    
} catch (Exception $e) {
    error_log('Zones API Error: ' . $e->getMessage());
    sendJSON([
        'error' => 'Failed to fetch zones',
        'message' => $e->getMessage(),
        'zones' => []
    ], 500);
}
?>
