<?php
require_once __DIR__ . '/../engine/analytics_engine.php';

class DecisionAgent
{
    private UNSAnalyticsEngine $engine;

    public function __construct(UNSAnalyticsEngine $engine)
    {
        $this->engine = $engine;
    }

    public function run(array $context = []): array
    {
        $runId = (string) ($context['meta']['run_id'] ?? '');
        $snapshots = $context['observer_agent']['zone_snapshots'] ?? $this->engine->getZoneSnapshots();
        $profiles = $context['memory_agent']['profiles'] ?? [];
        $zoneAnomalies = $context['observer_agent']['zone_anomalies'] ?? [];

        $decisions = [];
        foreach ($snapshots as $zoneId => $snapshot) {
            $profile = $profiles[$zoneId] ?? [
                'historical_pattern' => [],
                'adaptive_weights' => []
            ];

            $decision = $this->engine->buildDecision(
                (string) $zoneId,
                $snapshot,
                (array) ($profile['historical_pattern'] ?? []),
                (array) ($zoneAnomalies[$zoneId] ?? [])
            );
            $decisionId = $this->engine->persistDecision($runId, $decision, 30);
            $decision['id'] = $decisionId;
            $decision['predicted_for'] = $this->engine->now()->modify('+30 minutes')->format('Y-m-d H:i:s');
            $decisions[] = $decision;

            $severity = in_array($decision['congestion_level'], ['high', 'critical'], true) ? 'high' : 'info';
            $this->engine->logAgent(
                $runId,
                'decision_agent',
                'decision_generated',
                [
                    'decision_id' => $decisionId,
                    'zone_id' => $zoneId,
                    'congestion_level' => $decision['congestion_level'],
                    'confidence_score' => $decision['confidence_score'],
                    'congestion_score' => $decision['congestion_score'],
                    'recommended_actions' => $decision['recommended_actions']
                ],
                (string) $zoneId,
                $severity
            );
        }

        return $context + [
            'decision_agent' => [
                'decisions' => $decisions,
                'decision_count' => count($decisions)
            ]
        ];
    }
}
