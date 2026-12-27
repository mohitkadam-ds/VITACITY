<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/../require_auth.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    unsJsonResponse(['success' => true, 'status' => 'success', 'data' => []]);
}

vitacityRequireUser();

$text = trim((string) ($_GET['text'] ?? ''));
if ($text === '') {
    unsJsonResponse([
        'success' => false,
        'status' => 'error',
        'message' => 'text is required.',
        'data' => []
    ], 400);
}

if (!function_exists('curl_init')) {
    unsJsonResponse([
        'success' => false,
        'status' => 'error',
        'message' => 'Geocoding unavailable.',
        'data' => []
    ], 500);
}

$apiKey = unsResolveOrsApiKey();
if ($apiKey === '') {
    unsJsonResponse([
        'success' => false,
        'status' => 'error',
        'message' => 'OpenRouteService key not configured.',
        'data' => []
    ], 503);
}

$url = 'https://api.openrouteservice.org/geocode/search?api_key='
    . rawurlencode($apiKey)
    . '&text=' . rawurlencode($text)
    . '&size=1';

$ch = curl_init($url);
if ($ch === false) {
    unsJsonResponse([
        'success' => false,
        'status' => 'error',
        'message' => 'Geocoding initialization failed.',
        'data' => []
    ], 500);
}

curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 8
]);

$raw = curl_exec($ch);
$httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

if (!is_string($raw) || $httpCode >= 400) {
    unsJsonResponse([
        'success' => false,
        'status' => 'error',
        'message' => 'Geocoding request failed.',
        'data' => []
    ], 502);
}

$parsed = json_decode($raw, true);
$feature = is_array($parsed) ? ($parsed['features'][0] ?? null) : null;
$coords = is_array($feature) ? ($feature['geometry']['coordinates'] ?? null) : null;
if (!is_array($coords) || count($coords) < 2) {
    unsJsonResponse([
        'success' => false,
        'status' => 'error',
        'message' => 'Address not found.',
        'data' => []
    ], 404);
}

unsJsonResponse([
    'success' => true,
    'status' => 'success',
    'data' => [
        'lat' => (float) $coords[1],
        'lng' => (float) $coords[0],
        'label' => (string) ($feature['properties']['label'] ?? $text)
    ]
]);

