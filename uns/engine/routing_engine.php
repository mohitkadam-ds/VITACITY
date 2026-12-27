<?php
require_once __DIR__ . '/analytics_engine.php';

class UNSRoutingEngine
{
    private UNSAnalyticsEngine $engine;

    public function __construct(UNSAnalyticsEngine $engine)
    {
        $this->engine = $engine;
    }

    public function recommendZone(string $sourceZoneId): ?array
    {
        $snapshots = $this->engine->getZoneSnapshots();
        $latestCongestion = $this->engine->latestCongestionRows();
        $predictions = $this->engine->getLatestPredictions(null, 3);
        $predictionMap = [];

        foreach ($predictions as $prediction) {
            if (!isset($predictionMap[$prediction['zone_id']])) {
                $predictionMap[$prediction['zone_id']] = $prediction;
            }
        }

        $candidates = [];
        foreach ($snapshots as $zoneId => $snapshot) {
            if ($zoneId === $sourceZoneId || $snapshot['available_slots'] <= 0) {
                continue;
            }

            $currentLevel = strtolower($latestCongestion[$zoneId]['congestion_level'] ?? $snapshot['stored_congestion_level'] ?? 'low');
            $predictedLevel = strtolower($predictionMap[$zoneId]['predicted_congestion_level'] ?? $currentLevel);
            $levelPenalty = [
                'low' => 0,
                'medium' => 18,
                'high' => 40
            ];

            $score =
                ($snapshot['available_slots'] * 3.2) +
                max(0, 100 - $snapshot['occupancy_percent']) -
                ($levelPenalty[$currentLevel] ?? 0) -
                (($levelPenalty[$predictedLevel] ?? 0) * 0.7) -
                max(0, ($snapshot['dynamic_price'] - $snapshot['base_price']) * 2);

            $candidates[] = [
                'zone_id' => $zoneId,
                'name' => $snapshot['zone_name'],
                'available_slots' => intval($snapshot['available_slots']),
                'occupancy_percent' => round(floatval($snapshot['occupancy_percent']), 2),
                'current_congestion_level' => strtoupper($currentLevel),
                'predicted_congestion_level' => strtoupper($predictedLevel),
                'dynamic_price' => round(floatval($snapshot['dynamic_price']), 2),
                'route_score' => round($score, 2),
                'reason' => sprintf(
                    '%s has %d available slots, %s current congestion, and %s predicted congestion.',
                    $snapshot['zone_name'],
                    intval($snapshot['available_slots']),
                    strtoupper($currentLevel),
                    strtoupper($predictedLevel)
                )
            ];
        }

        usort($candidates, static function (array $left, array $right): int {
            return $right['route_score'] <=> $left['route_score'];
        });

        return $candidates[0] ?? null;
    }
}