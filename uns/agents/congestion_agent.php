<?php
require_once __DIR__ . '/../engine/analytics_engine.php';

class CongestionDetectionAgent
{
    private UNSAnalyticsEngine $engine;

    public function __construct(UNSAnalyticsEngine $engine)
    {
        $this->engine = $engine;
    }

    private function classify(float $index): string
    {
        if ($index >= 72) {
            return 'high';
        }
        if ($index >= 46) {
            return 'medium';
        }
        return 'low';
    }

    public function run(array $context = []): array
    {
        $snapshots = $context['data_agent']['zone_snapshots'] ?? $this->engine->getZoneSnapshots();
        $analytics = $context['data_agent']['structured_analytics'] ?? [];
        $results = [];

        foreach ($snapshots as $zoneId => $snapshot) {
            $telemetry = $analytics[$zoneId] ?? [];
            $gpsDensity = intval($telemetry['gps_density'] ?? $snapshot['gps_density']);
            $occupancyPercent = floatval($telemetry['occupancy_percent'] ?? $snapshot['occupancy_percent']);
            $avgSpeed = $telemetry['avg_speed'] ?? $snapshot['avg_speed'];

            $densityScore = min(100, $gpsDensity * 10);
            $occupancyScore = min(100, $occupancyPercent);
            $speedScore = $avgSpeed === null ? 40 : max(0, 100 - min(100, floatval($avgSpeed) * 4));
            $anomalyBoost = 0;
            if (!empty($telemetry['density_spike_detected'])) {
                $anomalyBoost += 10;
            }
            if (!empty($telemetry['speed_drop_detected'])) {
                $anomalyBoost += 8;
            }
            if (!empty($telemetry['abnormal_parking_occupancy'])) {
                $anomalyBoost += 7;
            }

            $congestionIndex = round(($densityScore * 0.37) + ($occupancyScore * 0.38) + ($speedScore * 0.25) + $anomalyBoost, 2);
            $level = $this->classify($congestionIndex);
            $this->engine->recordZoneCongestion($zoneId, intval(round($congestionIndex)), $level, 'agentic_uns_congestion_agent');

            $results[$zoneId] = [
                'zone_id' => $zoneId,
                'zone_name' => $snapshot['zone_name'],
                'density_score' => round($densityScore, 2),
                'occupancy_score' => round($occupancyScore, 2),
                'speed_score' => round($speedScore, 2),
                'congestion_index' => $congestionIndex,
                'density' => intval(round($congestionIndex)),
                'congestion_level' => $level,
                'gps_density' => $gpsDensity,
                'occupancy_percent' => round($occupancyPercent, 2),
                'avg_speed' => $avgSpeed === null ? null : round(floatval($avgSpeed), 2)
            ];
        }

        return $context + ['congestion_agent' => $results];
    }
}