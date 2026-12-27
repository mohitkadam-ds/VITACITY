<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/../../uns/engine/analytics_engine.php';
require_once __DIR__ . '/../require_auth.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    unsJsonResponse(['success' => true, 'status' => 'success', 'data' => []]);
}

vitacityRequireUser();

$sourceLat = isset($_GET['source_lat']) ? (float) $_GET['source_lat'] : null;
$sourceLng = isset($_GET['source_lng']) ? (float) $_GET['source_lng'] : null;
$zoneFilter = trim((string) ($_GET['zone_id'] ?? ''));

$engine = UNSAnalyticsEngine::fromGlobals();
$snapshots = $engine->getZoneSnapshots();
$decisions = [];
foreach ($engine->getRecentDecisions(240) as $decision) {
    $zoneId = (string) ($decision['zone_id'] ?? '');
    if ($zoneId !== '' && !isset($decisions[$zoneId])) {
        $decisions[$zoneId] = $decision;
    }
}

$penalty = ['low' => 0, 'medium' => 18, 'high' => 36, 'critical' => 46];
$ranked = [];

foreach ($snapshots as $zoneId => $snapshot) {
    if ($zoneFilter !== '' && $zoneId !== $zoneFilter) {
        continue;
    }

    $available = (int) ($snapshot['available_slots'] ?? 0);
    $total = max(1, (int) ($snapshot['total_slots'] ?? 0));
    $occupancy = (float) ($snapshot['occupancy_percent'] ?? 0);

    $distance = null;
    $etaMinutes = null;
    if ($sourceLat !== null && $sourceLng !== null && isset($snapshot['latitude'], $snapshot['longitude'])) {
        $distance = unsHaversineKm($sourceLat, $sourceLng, (float) $snapshot['latitude'], (float) $snapshot['longitude']);
        $etaMinutes = max(1, (int) round(($distance / 25.0) * 60));
    }

    $decision = $decisions[$zoneId] ?? null;
    $congestion = strtolower((string) ($decision['congestion_level'] ?? $snapshot['stored_congestion_level'] ?? 'low'));
    $confidence = isset($decision['confidence_score']) ? (float) $decision['confidence_score'] : 0.45;

    $score =
        ($available * 4.0) +
        (100 - $occupancy) -
        ($penalty[$congestion] ?? 10) -
        (($distance ?? 0) * 2.5) -
        (($etaMinutes ?? 0) * 0.8) -
        max(0, ((float) ($snapshot['dynamic_price'] ?? 0) - (float) ($snapshot['base_price'] ?? 0)) * 1.5);

    $ranked[] = [
        'zone_id' => $zoneId,
        'zone_name' => $snapshot['zone_name'],
        'available_slots' => $available,
        'total_slots' => $total,
        'occupancy_percent' => round($occupancy, 2),
        'distance_km' => $distance !== null ? round($distance, 2) : null,
        'eta_minutes' => $etaMinutes,
        'congestion_level' => strtoupper($congestion),
        'confidence' => round($confidence, 4),
        'score' => round($score, 2)
    ];
}

usort($ranked, static fn(array $a, array $b): int => $b['score'] <=> $a['score']);
$best = $ranked[0] ?? null;
$alternatives = array_slice($ranked, 1, 3);

$message = null;
if ($best) {
    $eta = $best['eta_minutes'] !== null ? $best['eta_minutes'] . ' mins away' : 'nearby';
    $message = sprintf('Zone %s is recommended (%s, %s congestion).', $best['zone_name'], $eta, $best['congestion_level']);
}

unsJsonResponse([
    'success' => true,
    'status' => 'success',
    'data' => [
        'best_zone' => $best,
        'alternatives' => $alternatives,
        'message' => $message
    ],
    'best_zone' => $best,
    'alternatives' => $alternatives,
    'message' => $message
]);
