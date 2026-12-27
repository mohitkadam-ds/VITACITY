<?php
/**
 * Legacy compatibility wrapper for UNS AI APIs.
 *
 * This file now delegates to the agentic UNS orchestrator and engine while
 * preserving the original UrbanNervousSystem method signatures.
 */

declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/../uns/engine/uns_orchestrator.php';

class UrbanNervousSystem
{
    public static function observe($zoneId = null)
    {
        $engine = UNSAnalyticsEngine::fromGlobals();
        $snapshots = $engine->getZoneSnapshots();
        if ($zoneId !== null && $zoneId !== '') {
            return $snapshots[(string) $zoneId] ?? null;
        }
        return array_values($snapshots);
    }

    public static function recall($zoneId, $dayOfWeek = null, $hourOfDay = null)
    {
        $engine = UNSAnalyticsEngine::fromGlobals();
        $day = $dayOfWeek === null ? (int) date('N') : (int) $dayOfWeek;
        $hour = $hourOfDay === null ? (int) date('G') : (int) $hourOfDay;
        return $engine->historicalPattern((string) $zoneId, $day, $hour);
    }

    public static function predict($zoneId, $hoursAhead = 2)
    {
        $engine = UNSAnalyticsEngine::fromGlobals();
        $hoursAhead = max(1, min(6, (int) $hoursAhead));

        (new UNSOrchestrator($engine))->run();

        $predictions = $engine->getLatestPredictions((string) $zoneId, $hoursAhead);
        if (!$predictions) {
            return ['error' => 'No prediction available'];
        }

        $latest = $predictions[0];
        $decisions = $engine->getRecentDecisions(1, (string) $zoneId);
        $decision = $decisions[0] ?? null;

        return [
            'zone_id' => $zoneId,
            'prediction_for' => $latest['prediction_for'] ?? null,
            'hours_ahead' => $hoursAhead,
            'predicted_occupancy' => isset($latest['predicted_occupancy_percent']) ? (float) $latest['predicted_occupancy_percent'] : null,
            'predicted_congestion' => strtoupper((string) ($latest['predicted_congestion_level'] ?? 'LOW')),
            'confidence' => isset($latest['confidence_score']) ? (float) $latest['confidence_score'] : 0,
            'decision' => $decision
        ];
    }

    public static function act($zoneId)
    {
        $engine = UNSAnalyticsEngine::fromGlobals();

        (new UNSOrchestrator($engine))->run();

        $actions = $engine->getRecentActions((string) $zoneId, 20);
        return [
            'zone_id' => $zoneId,
            'actions_taken' => count($actions),
            'actions' => $actions,
            'timestamp' => date('Y-m-d H:i:s')
        ];
    }

    public static function detectAnomalies($zoneId)
    {
        $engine = UNSAnalyticsEngine::fromGlobals();
        $incidents = $engine->getRecentIncidents((string) $zoneId, 20);

        $anomalies = array_values(array_filter($incidents, static function (array $incident): bool {
            $type = strtolower((string) ($incident['incident_type'] ?? ''));
            return str_contains($type, 'anomaly') || str_contains($type, 'observer');
        }));

        return [
            'zone_id' => $zoneId,
            'timestamp' => date('Y-m-d H:i:s'),
            'anomalies_detected' => count($anomalies),
            'anomalies' => $anomalies
        ];
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $requiredRoles = ['super_admin', 'traffic_officer', 'support_staff'];
    require_once __DIR__ . '/admin/bootstrap.php';
    $action = strtolower((string) ($_GET['action'] ?? ''));
    if (in_array($action, ['act', 'get_recommendations'], true) && strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
        sendJSON(['success' => false, 'error' => 'POST required for actions.'], 405);
    }
    $zoneId = (string) ($_GET['zone_id'] ?? $_GET['zone'] ?? '');
    $hoursAhead = max(1, min(6, (int) ($_GET['hours_ahead'] ?? $_GET['hours'] ?? 2)));

    try {
        switch ($action) {
            case 'observe':
                sendJSON([
                    'success' => true,
                    'action' => 'observe',
                    'data' => UrbanNervousSystem::observe($zoneId !== '' ? $zoneId : null)
                ]);
                break;

            case 'recall':
                if ($zoneId === '') {
                    sendJSON(['success' => false, 'error' => 'zone_id required'], 400);
                }
                sendJSON([
                    'success' => true,
                    'action' => 'recall',
                    'data' => UrbanNervousSystem::recall($zoneId)
                ]);
                break;

            case 'predict':
            case 'get_predictions':
                if ($zoneId === '') {
                    sendJSON(['success' => false, 'error' => 'zone_id required'], 400);
                }
                sendJSON(UrbanNervousSystem::predict($zoneId, $hoursAhead));
                break;

            case 'act':
            case 'get_recommendations':
                if ($zoneId === '') {
                    sendJSON(['success' => false, 'error' => 'zone_id required'], 400);
                }
                sendJSON(UrbanNervousSystem::act($zoneId));
                break;

            case 'anomalies':
            case 'get_incidents':
                if ($zoneId === '') {
                    sendJSON(['success' => false, 'error' => 'zone_id required'], 400);
                }
                sendJSON(UrbanNervousSystem::detectAnomalies($zoneId));
                break;

            default:
                sendJSON([
                    'success' => false,
                    'error' => 'Unsupported action',
                    'supported_actions' => ['observe', 'recall', 'predict', 'act', 'anomalies']
                ], 400);
        }
    } catch (Throwable $e) {
        sendJSON([
            'success' => false,
            'error' => $e->getMessage()
        ], 500);
    }
}
