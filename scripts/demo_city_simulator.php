<?php
date_default_timezone_set('Asia/Kolkata');

require_once __DIR__ . '/../api/db.php';

if (PHP_SAPI !== 'cli') {
    sendJSON(['success' => false, 'error' => 'CLI only'], 405);
}

$cycles = max(1, intval($argv[1] ?? 1));
$maxIncidents = max(0, intval($argv[2] ?? 2));
$users = Database::fetchAll('SELECT id FROM users LIMIT 100');
$zones = Database::fetchAll("SELECT id, name, latitude, longitude, congestion_level FROM zones WHERE status = 'active' ORDER BY id");

if (!$users || !$zones) {
    fwrite(STDERR, "Simulator requires at least one user and one active zone." . PHP_EOL);
    exit(1);
}

$summary = [
    'user_locations' => 0,
    'zone_congestion' => 0,
    'traffic_incidents' => 0
];

function uuid(PDO $db): string
{
    return $db->query('SELECT UUID() AS id')->fetchColumn();
}

for ($cycle = 0; $cycle < $cycles; $cycle++) {
    foreach ($zones as $zone) {
        $density = random_int(3, 16);
        $isBurst = random_int(1, 100) <= 22;
        if ($isBurst) {
            $density += random_int(6, 14);
        }

        $baseSpeed = $isBurst ? random_int(4, 10) : random_int(16, 36);
        $eventTimestamp = date('Y-m-d H:i:s');

        for ($i = 0; $i < $density; $i++) {
            $user = $users[array_rand($users)];
            $latitude = floatval($zone['latitude']) + (random_int(-45, 45) / 10000);
            $longitude = floatval($zone['longitude']) + (random_int(-45, 45) / 10000);
            $speed = max(2, $baseSpeed + random_int(-5, 5));
            Database::execute(
                'INSERT INTO user_locations (id, user_id, zone_id, latitude, longitude, speed, timestamp) VALUES (:id, :user_id, :zone_id, :latitude, :longitude, :speed, :timestamp)',
                [
                    'id' => uuid($db),
                    'user_id' => $user['id'],
                    'zone_id' => $zone['id'],
                    'latitude' => round($latitude, 8),
                    'longitude' => round($longitude, 8),
                    'speed' => round($speed, 2),
                    'timestamp' => $eventTimestamp
                ]
            );
            $summary['user_locations']++;
        }

        $level = $isBurst ? 'high' : (random_int(1, 100) <= 40 ? 'medium' : 'low');
        Database::execute(
            'INSERT INTO zone_congestion (id, zone_id, density, congestion_level, source, timestamp) VALUES (:id, :zone_id, :density, :congestion_level, :source, :timestamp)',
            [
                'id' => uuid($db),
                'zone_id' => $zone['id'],
                'density' => $density,
                'congestion_level' => $level,
                'source' => 'demo_city_simulator',
                'timestamp' => $eventTimestamp
            ]
        );
        $summary['zone_congestion']++;

        if ($maxIncidents > 0 && random_int(1, 100) <= 20) {
            $incidentType = $isBurst ? 'sudden_density_spike' : 'parking_pressure';
            $description = $isBurst
                ? sprintf('Live simulator injected a congestion burst near %s.', $zone['name'])
                : sprintf('Live simulator detected parking pressure near %s.', $zone['name']);

            Database::execute(
                'INSERT INTO traffic_incidents (id, zone_id, description, severity, incident_type, created_by, timestamp) VALUES (:id, :zone_id, :description, :severity, :incident_type, :created_by, :timestamp)',
                [
                    'id' => uuid($db),
                    'zone_id' => $zone['id'],
                    'description' => $description,
                    'severity' => $isBurst ? 'high' : 'medium',
                    'incident_type' => $incidentType,
                    'created_by' => 'demo_city_simulator',
                    'timestamp' => $eventTimestamp
                ]
            );
            $summary['traffic_incidents']++;
        }
    }
}

echo json_encode([
    'success' => true,
    'cycles' => $cycles,
    'summary' => $summary
], JSON_PRETTY_PRINT) . PHP_EOL;