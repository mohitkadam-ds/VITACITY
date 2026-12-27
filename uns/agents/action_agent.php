<?php
require_once __DIR__ . '/../engine/analytics_engine.php';

class ActionAgent
{
    private UNSAnalyticsEngine $engine;

    public function __construct(UNSAnalyticsEngine $engine)
    {
        $this->engine = $engine;
    }

    private function executeAction(string $zoneId, array $action, array $decision): array
    {
        $type = strtolower((string) ($action['type'] ?? ''));
        $details = is_array($action['details'] ?? null) ? $action['details'] : [];

        switch ($type) {
            case 'update_zone_pricing':
                $multiplier = max(1.0, (float) ($details['price_multiplier'] ?? 1.2));
                $zone = $this->engine->fetchOne('SELECT base_price_per_hour, dynamic_price_per_hour, name FROM zones WHERE id = :zone_id LIMIT 1', ['zone_id' => $zoneId]);
                if (!$zone) {
                    return ['type' => $type, 'status' => 'failed', 'message' => 'Zone missing'];
                }
                $base = (float) ($zone['base_price_per_hour'] ?? 0);
                $currentDynamic = (float) ($zone['dynamic_price_per_hour'] ?? $base);
                $newPrice = round(max($currentDynamic, $base * $multiplier), 2);
                $this->engine->execute('UPDATE zones SET dynamic_price_per_hour = :price, updated_at = :updated_at WHERE id = :zone_id', [
                    'price' => $newPrice,
                    'updated_at' => $this->engine->timestamp(),
                    'zone_id' => $zoneId
                ]);
                $description = sprintf('Dynamic pricing updated for zone %s to %.2f based on congestion %s.', $zoneId, $newPrice, strtoupper((string) ($decision['congestion_level'] ?? 'low')));
                $this->engine->recordAction('update_zone_pricing', $zoneId, $description, 'action_agent');
                return ['type' => $type, 'status' => 'executed', 'new_price' => $newPrice];

            case 'normalize_zone_pricing':
                $target = (float) ($details['target_price'] ?? 0);
                if ($target > 0) {
                    $this->engine->execute('UPDATE zones SET dynamic_price_per_hour = :price, updated_at = :updated_at WHERE id = :zone_id', [
                        'price' => $target,
                        'updated_at' => $this->engine->timestamp(),
                        'zone_id' => $zoneId
                    ]);
                }
                $this->engine->recordAction('normalize_zone_pricing', $zoneId, 'Normalized dynamic pricing after congestion cooldown.', 'action_agent');
                return ['type' => $type, 'status' => 'executed', 'target_price' => $target];

            case 'trigger_alert':
                $title = (string) ($details['title'] ?? 'UNS Alert');
                $message = (string) ($details['message'] ?? 'Congestion escalation detected.');
                $this->engine->recordAlert('uns_decision_alert', 'high', $zoneId, $title, $message);
                $this->engine->recordAction('trigger_alert', $zoneId, $message, 'action_agent');
                return ['type' => $type, 'status' => 'executed', 'title' => $title];

            case 'broadcast_advisory':
                $message = (string) ($details['message'] ?? 'Traffic advisory issued.');
                $this->engine->recordAlert('uns_advisory', 'medium', $zoneId, 'UNS Traffic Advisory', $message);
                $this->engine->recordAction('broadcast_advisory', $zoneId, $message, 'action_agent');
                return ['type' => $type, 'status' => 'executed'];

            case 'suggest_rerouting':
                $alternative = $this->engine->findAlternativeZone($zoneId);
                $description = $alternative
                    ? sprintf('Route diversion suggested from %s to %s (%d slots available).', $zoneId, $alternative['name'], (int) ($alternative['available_slots'] ?? 0))
                    : sprintf('Route diversion suggested for %s with no alternative zone identified.', $zoneId);
                $this->engine->recordAction('suggest_rerouting', $zoneId, $description, 'action_agent');
                return ['type' => $type, 'status' => 'executed', 'alternative' => $alternative];

            case 'dispatch_field_check':
                $anomalies = (array) ($details['anomalies'] ?? []);
                $description = sprintf('Field verification dispatched for anomalies in %s: %s', $zoneId, implode(', ', $anomalies));
                $this->engine->recordAction('dispatch_field_check', $zoneId, $description, 'action_agent');
                $this->engine->recordIncident($zoneId, $description, 'medium', 'field_dispatch', 'action_agent');
                return ['type' => $type, 'status' => 'executed'];

            default:
                return ['type' => $type !== '' ? $type : 'unknown', 'status' => 'skipped', 'message' => 'Unsupported action type'];
        }
    }

    public function run(array $context = []): array
    {
        $runId = (string) ($context['meta']['run_id'] ?? '');
        $decisions = $context['decision_agent']['decisions'] ?? [];

        $executions = [];
        foreach ($decisions as $decision) {
            $zoneId = (string) ($decision['zone_id'] ?? '');
            $decisionId = (int) ($decision['id'] ?? 0);
            $actions = is_array($decision['recommended_actions'] ?? null) ? $decision['recommended_actions'] : [];

            $decisionResults = [];
            $failed = false;
            foreach ($actions as $action) {
                try {
                    $result = $this->executeAction($zoneId, (array) $action, (array) $decision);
                    $decisionResults[] = $result;
                    if (($result['status'] ?? 'executed') === 'failed') {
                        $failed = true;
                    }
                } catch (Throwable $e) {
                    $failed = true;
                    $decisionResults[] = ['type' => $action['type'] ?? 'unknown', 'status' => 'failed', 'message' => $e->getMessage()];
                }
            }

            $status = $failed ? 'failed' : (count($decisionResults) > 0 ? 'executed' : 'skipped');
            if ($decisionId > 0) {
                $this->engine->markDecisionStatus($decisionId, $status, json_encode($decisionResults, JSON_UNESCAPED_SLASHES));
            }

            $executions[] = [
                'decision_id' => $decisionId,
                'zone_id' => $zoneId,
                'status' => $status,
                'actions' => $decisionResults
            ];

            $this->engine->logAgent(
                $runId,
                'action_agent',
                'decision_executed',
                [
                    'decision_id' => $decisionId,
                    'zone_id' => $zoneId,
                    'status' => $status,
                    'actions' => $decisionResults
                ],
                $zoneId,
                $failed ? 'error' : 'info'
            );
        }

        return $context + [
            'action_agent' => [
                'executions' => $executions,
                'executed_count' => count($executions)
            ]
        ];
    }
}
