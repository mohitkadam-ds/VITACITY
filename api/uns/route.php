<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/../../uns/engine/analytics_engine.php';
require_once __DIR__ . '/../require_auth.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    unsJsonResponse(['success' => true, 'status' => 'success', 'data' => []]);
}

vitacityRequireUser();

function unsReadFloat(string $key): ?float
{
    if (!isset($_GET[$key])) {
        return null;
    }
    return (float) $_GET[$key];
}

function unsNormalizeTrafficProfile(string $profile): string
{
    $normalized = strtolower(trim($profile));
    if (!in_array($normalized, ['recommended', 'fastest', 'shortest'], true)) {
        return 'recommended';
    }
    return $normalized;
}

function unsFlattenSteps(array $segments): array
{
    $steps = [];
    foreach ($segments as $segment) {
        if (!is_array($segment) || !isset($segment['steps']) || !is_array($segment['steps'])) {
            continue;
        }
        foreach ($segment['steps'] as $step) {
            if (is_array($step)) {
                $steps[] = $step;
            }
        }
    }
    return $steps;
}

function unsNormalizeOrsFeature(array $feature): ?array
{
    $summary = $feature['properties']['summary'] ?? [];
    $segments = $feature['properties']['segments'] ?? [];
    if (!is_array($segments)) {
        $segments = [];
    }

    $coords = $feature['geometry']['coordinates'] ?? [];
    $normalizedCoords = [];
    foreach ($coords as $pair) {
        if (!is_array($pair) || count($pair) < 2) {
            continue;
        }
        $normalizedCoords[] = [(float) $pair[1], (float) $pair[0]];
    }

    if (!$normalizedCoords) {
        return null;
    }

    $steps = unsFlattenSteps($segments);

    return [
        'provider' => 'openrouteservice',
        'is_fallback' => false,
        'distance_km' => isset($summary['distance']) ? round(((float) $summary['distance']) / 1000, 2) : null,
        'eta_minutes' => isset($summary['duration']) ? max(1, (int) round(((float) $summary['duration']) / 60)) : null,
        'coordinates' => $normalizedCoords,
        'segments' => $segments,
        'steps' => $steps,
        'instructions' => $steps
    ];
}

function unsBuildFallbackRoute(float $srcLat, float $srcLng, float $dstLat, float $dstLng, float $speedKmh = 25.0): array
{
    $distance = unsHaversineKm($srcLat, $srcLng, $dstLat, $dstLng);
    $durationMinutes = max(1, (int) round(($distance / max($speedKmh, 5.0)) * 60));
    return [
        'provider' => 'fallback',
        'is_fallback' => true,
        'distance_km' => round($distance, 2),
        'eta_minutes' => $durationMinutes,
        'coordinates' => [
            [$srcLat, $srcLng],
            [$dstLat, $dstLng]
        ],
        'segments' => [],
        'steps' => [],
        'instructions' => []
    ];
}

function unsCallOpenRouteService(float $srcLat, float $srcLng, float $dstLat, float $dstLng, string $trafficProfile = 'recommended'): ?array
{
    if (!function_exists('curl_init')) {
        return null;
    }

    $apiKey = unsResolveOrsApiKey();
    if ($apiKey === '') {
        return null;
    }

    $url = 'https://api.openrouteservice.org/v2/directions/driving-car/geojson';
    $payload = json_encode([
        'coordinates' => [
            [$srcLng, $srcLat],
            [$dstLng, $dstLat]
        ],
        'instructions' => true,
        'instructions_format' => 'text',
        'preference' => unsNormalizeTrafficProfile($trafficProfile),
        'alternative_routes' => [
            'share_factor' => 0.6,
            'target_count' => 2
        ]
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    if ($payload === false) {
        return null;
    }

    $ch = curl_init($url);
    if ($ch === false) {
        return null;
    }

    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_HTTPHEADER => [
            'Authorization: ' . $apiKey,
            'Content-Type: application/json'
        ]
    ]);

    $raw = curl_exec($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if (!is_string($raw) || $httpCode >= 400) {
        return null;
    }

    $parsed = json_decode($raw, true);
    if (!is_array($parsed)) {
        return null;
    }

    $features = $parsed['features'] ?? [];
    if (!is_array($features) || !$features) {
        return null;
    }

    $routes = [];
    foreach ($features as $feature) {
        if (!is_array($feature)) {
            continue;
        }
        $normalized = unsNormalizeOrsFeature($feature);
        if ($normalized) {
            $routes[] = $normalized;
        }
    }

    if (!$routes) {
        return null;
    }

    $primary = array_shift($routes);
    return ['primary' => $primary, 'alternatives' => $routes];
}

$sourceLat = unsReadFloat('source_lat');
$sourceLng = unsReadFloat('source_lng');
$destinationLat = unsReadFloat('destination_lat');
$destinationLng = unsReadFloat('destination_lng');
$destinationZoneId = trim((string) ($_GET['destination_zone_id'] ?? ''));
$trafficProfile = unsNormalizeTrafficProfile((string) ($_GET['traffic_profile'] ?? 'recommended'));

if ($sourceLat === null || $sourceLng === null) {
    unsJsonResponse([
        'success' => false,
        'status' => 'error',
        'message' => 'source_lat and source_lng are required.',
        'data' => []
    ], 400);
}

if (($destinationLat === null || $destinationLng === null) && $destinationZoneId !== '' && unsTableExists($conn, 'zones')) {
    $destinationZone = adminFetchOne($conn, 'SELECT id, name, latitude, longitude FROM zones WHERE id = :id LIMIT 1', ['id' => $destinationZoneId]);
    if ($destinationZone) {
        $destinationLat = (float) $destinationZone['latitude'];
        $destinationLng = (float) $destinationZone['longitude'];
    }
}

if ($destinationLat === null || $destinationLng === null) {
    unsJsonResponse([
        'success' => false,
        'status' => 'error',
        'message' => 'destination_lat and destination_lng (or destination_zone_id) are required.',
        'data' => []
    ], 400);
}

$normalOrs = unsCallOpenRouteService($sourceLat, $sourceLng, $destinationLat, $destinationLng, $trafficProfile);
$normalRoute = $normalOrs['primary'] ?? unsBuildFallbackRoute($sourceLat, $sourceLng, $destinationLat, $destinationLng, 22.0);
$normalAlternatives = $normalOrs['alternatives'] ?? [];
$normalRoute['is_fallback'] = (($normalRoute['provider'] ?? 'fallback') === 'fallback');

$engine = UNSAnalyticsEngine::fromGlobals();
$snapshots = $engine->getZoneSnapshots();
$latestDecisions = [];
foreach ($engine->getRecentDecisions(200) as $decision) {
    $zoneId = (string) ($decision['zone_id'] ?? '');
    if ($zoneId !== '' && !isset($latestDecisions[$zoneId])) {
        $latestDecisions[$zoneId] = $decision;
    }
}

$bestZone = null;
$optimizedTarget = ['lat' => $destinationLat, 'lng' => $destinationLng];
if ($snapshots) {
    $scores = [];
    foreach ($snapshots as $zoneId => $snapshot) {
        if (!isset($snapshot['latitude'], $snapshot['longitude'])) {
            continue;
        }

        $distance = unsHaversineKm($sourceLat, $sourceLng, (float) $snapshot['latitude'], (float) $snapshot['longitude']);
        $decision = $latestDecisions[$zoneId] ?? null;
        $congestion = strtolower((string) ($decision['congestion_level'] ?? $snapshot['stored_congestion_level'] ?? 'low'));
        $penalty = $congestion === 'critical' ? 42 : ($congestion === 'high' ? 30 : ($congestion === 'medium' ? 12 : 0));
        $available = (int) ($snapshot['available_slots'] ?? 0);
        $occupancy = (float) ($snapshot['occupancy_percent'] ?? 0);
        $score = ($available * 5) - ($distance * 3) - $penalty + max(0, 100 - $occupancy);

        $scores[] = [
            'zone_id' => $zoneId,
            'zone_name' => $snapshot['zone_name'],
            'lat' => (float) $snapshot['latitude'],
            'lng' => (float) $snapshot['longitude'],
            'distance_km' => round($distance, 2),
            'congestion' => strtoupper($congestion),
            'available_slots' => $available,
            'score' => round($score, 2)
        ];
    }

    usort($scores, static fn(array $a, array $b): int => $b['score'] <=> $a['score']);
    $bestZone = $scores[0] ?? null;
    if ($bestZone) {
        $optimizedTarget = ['lat' => $bestZone['lat'], 'lng' => $bestZone['lng']];
    }
}

$optimizedTrafficProfile = $trafficProfile;
if ($bestZone && strtoupper((string) ($bestZone['congestion'] ?? 'LOW')) === 'HIGH') {
    $optimizedTrafficProfile = 'fastest';
}

$optimizedOrs = unsCallOpenRouteService($sourceLat, $sourceLng, $optimizedTarget['lat'], $optimizedTarget['lng'], $optimizedTrafficProfile);
$optimizedRoute = $optimizedOrs['primary'] ?? unsBuildFallbackRoute($sourceLat, $sourceLng, $optimizedTarget['lat'], $optimizedTarget['lng'], 28.0);
$optimizedAlternatives = $optimizedOrs['alternatives'] ?? [];
$optimizedRoute['is_fallback'] = (($optimizedRoute['provider'] ?? 'fallback') === 'fallback');

$normalEta = (int) ($normalRoute['eta_minutes'] ?? 0);
$optimizedEta = (int) ($optimizedRoute['eta_minutes'] ?? 0);
$saved = max(0, $normalEta - $optimizedEta);

unsJsonResponse([
    'success' => true,
    'status' => 'success',
    'data' => [
        'normal_route' => $normalRoute,
        'normal_alternatives' => $normalAlternatives,
        'optimized_route' => $optimizedRoute,
        'optimized_alternatives' => $optimizedAlternatives,
        'recommended_zone' => $bestZone,
        'time_saved_minutes' => $saved,
        'traffic_profile' => $trafficProfile,
        'optimized_traffic_profile' => $optimizedTrafficProfile
    ],
    'normal_route' => $normalRoute,
    'normal_alternatives' => $normalAlternatives,
    'optimized_route' => $optimizedRoute,
    'optimized_alternatives' => $optimizedAlternatives,
    'recommended_zone' => $bestZone,
    'time_saved_minutes' => $saved,
    'traffic_profile' => $trafficProfile,
    'optimized_traffic_profile' => $optimizedTrafficProfile
]);
