<?php
require_once __DIR__ . '/../engine/analytics_engine.php';

class DataCollectionAgent
{
    private UNSAnalyticsEngine $engine;

    public function __construct(UNSAnalyticsEngine $engine)
    {
        $this->engine = $engine;
    }

    private function mapByZone(array $rows, string $zoneKey = 'zone_id'): array
    {
        $mapped = [];
        foreach ($rows as $row) {
            $mapped[$row[$zoneKey]] = $row;
        }
        return $mapped;
    }

    public function run(array $context = []): array
    {
        $patterns = $this->engine->fetchAll(
            "SELECT zone_id, slot_id, type AS complaint_type, COUNT(*) AS occurrence_count, MAX(created_at) AS last_occurrence FROM complaints WHERE created_at >= :pattern_threshold GROUP BY zone_id, slot_id, type",
            [
                'pattern_threshold' => $this->engine->timestamp('-7 days')
            ]
        );

        foreach ($patterns as $pattern) {
            $maintenanceRequired = in_array($pattern['complaint_type'], ['Sensor Fault', 'Slot Maintenance', 'QR Unreadable'], true) ? 1 : 0;
            $this->engine->storeComplaintPattern([
                'zone_id' => $pattern['zone_id'],
                'slot_id' => $pattern['slot_id'] ?: null,
                'complaint_type' => $pattern['complaint_type'],
                'occurrence_count' => intval($pattern['occurrence_count']),
                'last_occurrence' => $pattern['last_occurrence'],
                'pattern_detected' => intval($pattern['occurrence_count']) >= 3 ? 1 : 0,
                'maintenance_required' => $maintenanceRequired
            ]);
        }

        $snapshots = $this->engine->getZoneSnapshots();
        $recentLocationStats = $this->mapByZone($this->engine->fetchAll(
            "SELECT zone_id, COUNT(DISTINCT user_id) AS gps_density, AVG(speed) AS avg_speed, MIN(speed) AS min_speed FROM user_locations WHERE zone_id IS NOT NULL AND timestamp >= :recent_location_threshold GROUP BY zone_id",
            [
                'recent_location_threshold' => $this->engine->timestamp('-10 minutes')
            ]
        ));
        $baselineLocationStats = $this->mapByZone($this->engine->fetchAll(
            "SELECT zone_id, COUNT(DISTINCT user_id) AS baseline_density, AVG(speed) AS baseline_speed FROM user_locations WHERE zone_id IS NOT NULL AND timestamp < :baseline_window_end AND timestamp >= :baseline_window_start GROUP BY zone_id",
            [
                'baseline_window_end' => $this->engine->timestamp('-10 minutes'),
                'baseline_window_start' => $this->engine->timestamp('-40 minutes')
            ]
        ));
        $occupancyBaselines = $this->mapByZone($this->engine->fetchAll(
            "SELECT zone_id, AVG(avg_occupancy) AS historical_occupancy FROM ai_learning_data WHERE aggregated_for >= :occupancy_baseline_threshold GROUP BY zone_id",
            [
                'occupancy_baseline_threshold' => $this->engine->now()->modify('-14 days')->format('Y-m-d')
            ]
        ));
        $complaintClusters = $this->mapByZone($this->engine->fetchAll(
            "SELECT zone_id, COUNT(*) AS complaint_cluster_count FROM complaints WHERE created_at >= :complaint_cluster_threshold GROUP BY zone_id",
            [
                'complaint_cluster_threshold' => $this->engine->timestamp('-90 minutes')
            ]
        ));
        $recentIncidents = $this->mapByZone($this->engine->fetchAll(
            "SELECT zone_id, COUNT(*) AS recent_incident_count FROM traffic_incidents WHERE timestamp >= :recent_incident_threshold GROUP BY zone_id",
            [
                'recent_incident_threshold' => $this->engine->timestamp('-60 minutes')
            ]
        ));

        $zoneAnalytics = [];
        $criticalZones = [];

        foreach ($snapshots as $zoneId => $snapshot) {
            $recent = $recentLocationStats[$zoneId] ?? [];
            $baseline = $baselineLocationStats[$zoneId] ?? [];
            $occupancyBaseline = floatval($occupancyBaselines[$zoneId]['historical_occupancy'] ?? $snapshot['occupancy_percent']);
            $complaintClusterCount = intval($complaintClusters[$zoneId]['complaint_cluster_count'] ?? 0);
            $recentIncidentCount = intval($recentIncidents[$zoneId]['recent_incident_count'] ?? 0);

            $gpsDensity = intval($recent['gps_density'] ?? $snapshot['gps_density']);
            $avgSpeed = isset($recent['avg_speed']) ? round(floatval($recent['avg_speed']), 2) : $snapshot['avg_speed'];
            $baselineDensity = max(1, intval($baseline['baseline_density'] ?? $gpsDensity));
            $baselineSpeed = isset($baseline['baseline_speed']) ? round(floatval($baseline['baseline_speed']), 2) : ($avgSpeed ?? 20.0);
            $densitySpikeRatio = round($gpsDensity / max(1, $baselineDensity), 2);
            $speedDropRatio = $avgSpeed === null || $baselineSpeed <= 0 ? 1.0 : round($avgSpeed / $baselineSpeed, 2);
            $densitySpikeDetected = $gpsDensity >= max(6, intval(round($baselineDensity * 1.8)));
            $speedDropDetected = $avgSpeed !== null && ($avgSpeed < 10 || $speedDropRatio <= 0.65);
            $abnormalParkingOccupancy = $snapshot['occupancy_percent'] >= max(80, $occupancyBaseline + 18);

            $analytics = [
                'zone_id' => $zoneId,
                'zone_name' => $snapshot['zone_name'],
                'gps_density' => $gpsDensity,
                'avg_speed' => $avgSpeed,
                'baseline_density' => $baselineDensity,
                'baseline_speed' => $baselineSpeed,
                'density_spike_ratio' => $densitySpikeRatio,
                'speed_drop_ratio' => $speedDropRatio,
                'density_spike_detected' => $densitySpikeDetected,
                'speed_drop_detected' => $speedDropDetected,
                'abnormal_parking_occupancy' => $abnormalParkingOccupancy,
                'occupancy_percent' => round(floatval($snapshot['occupancy_percent']), 2),
                'available_slots' => intval($snapshot['available_slots']),
                'complaint_cluster_count' => $complaintClusterCount,
                'recent_incident_count' => $recentIncidentCount,
                'recent_bookings' => intval($snapshot['recent_bookings']),
                'maintenance_slots' => intval($snapshot['maintenance_slots'])
            ];

            if ($densitySpikeDetected || $speedDropDetected || $abnormalParkingOccupancy || $complaintClusterCount >= 3) {
                $criticalZones[] = $zoneId;
            }

            $zoneAnalytics[$zoneId] = $analytics;
        }

        return $context + [
            'data_agent' => [
                'zone_snapshots' => $snapshots,
                'structured_analytics' => $zoneAnalytics,
                'critical_zones' => array_values(array_unique($criticalZones)),
                'complaint_patterns_refreshed' => count($patterns),
                'zones_processed' => count($snapshots)
            ]
        ];
    }
}
