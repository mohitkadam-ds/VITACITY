<?php
require_once __DIR__ . '/../engine/analytics_engine.php';

class IncidentDetectionAgent
{
    private UNSAnalyticsEngine $engine;

    public function __construct(UNSAnalyticsEngine $engine)
    {
        $this->engine = $engine;
    }

    private function raiseIncident(array &$incidents, ?string $zoneId, string $type, string $severity, string $description, string $alertType, string $alertTitle): void
    {
        if ($this->engine->recordIncident($zoneId, $description, $severity, $type, 'agentic_uns_incident_agent')) {
            $this->engine->recordAlert($alertType, $severity, $zoneId, $alertTitle, $description);
            $incidents[] = [
                'zone_id' => $zoneId,
                'incident_type' => $type,
                'severity' => $severity,
                'description' => $description
            ];
        }
    }

    public function run(array $context = []): array
    {
        $snapshots = $context['data_agent']['zone_snapshots'] ?? $this->engine->getZoneSnapshots();
        $analytics = $context['data_agent']['structured_analytics'] ?? [];
        $congestion = $context['congestion_agent'] ?? [];
        $patterns = $this->engine->recentComplaintPatterns();
        $recentIncidentPatterns = [];
        foreach ($this->engine->fetchAll(
            "SELECT zone_id, COUNT(*) AS incident_cluster_count FROM traffic_incidents WHERE timestamp >= :incident_pattern_threshold AND incident_type <> 'accident_pattern' GROUP BY zone_id",
            [
                'incident_pattern_threshold' => $this->engine->timestamp('-6 hours')
            ]
        ) as $row) {
            $recentIncidentPatterns[$row['zone_id']] = intval($row['incident_cluster_count']);
        }

        $incidents = [];

        foreach ($snapshots as $zoneId => $snapshot) {
            $telemetry = $analytics[$zoneId] ?? [];
            $congestionRow = $congestion[$zoneId] ?? [];
            $zoneName = $snapshot['zone_name'];

            if (!empty($telemetry['density_spike_detected'])) {
                $description = sprintf(
                    'Sudden density spike detected in %s. GPS density rose to %d with a spike ratio of %.2f.',
                    $zoneName,
                    intval($telemetry['gps_density'] ?? 0),
                    floatval($telemetry['density_spike_ratio'] ?? 0)
                );
                $severity = ($congestionRow['congestion_level'] ?? 'medium') === 'high' ? 'high' : 'medium';
                $this->raiseIncident($incidents, $zoneId, 'sudden_density_spike', $severity, $description, 'congestion', 'Sudden density spike');
            }

            if (!empty($telemetry['speed_drop_detected'])) {
                $description = sprintf(
                    'Speed drop anomaly in %s. Average speed is %.2f km/h against a baseline of %.2f km/h.',
                    $zoneName,
                    floatval($telemetry['avg_speed'] ?? 0),
                    floatval($telemetry['baseline_speed'] ?? 0)
                );
                $this->raiseIncident($incidents, $zoneId, 'speed_drop', 'high', $description, 'speed_drop', 'Traffic speed drop');
            }

            if (!empty($telemetry['abnormal_parking_occupancy'])) {
                $description = sprintf(
                    'Abnormal parking occupancy detected in %s. Occupancy is %.2f%% with only %d slots available.',
                    $zoneName,
                    floatval($telemetry['occupancy_percent'] ?? 0),
                    intval($telemetry['available_slots'] ?? 0)
                );
                $this->raiseIncident($incidents, $zoneId, 'abnormal_parking_occupancy', 'medium', $description, 'parking_pressure', 'Parking occupancy stress');
            }

            if (intval($telemetry['complaint_cluster_count'] ?? 0) >= 3) {
                $description = sprintf(
                    'Complaint cluster detected in %s. %d complaints were registered in the last 90 minutes.',
                    $zoneName,
                    intval($telemetry['complaint_cluster_count'])
                );
                $this->raiseIncident($incidents, $zoneId, 'complaint_cluster', 'medium', $description, 'complaint_pattern', 'Complaint cluster');
            }

            if (($recentIncidentPatterns[$zoneId] ?? 0) >= 2) {
                $description = sprintf(
                    'Repeated incident pattern detected in %s based on multiple incidents within the last 6 hours.',
                    $zoneName
                );
                $this->raiseIncident($incidents, $zoneId, 'accident_pattern', 'high', $description, 'incident_pattern', 'Repeated incident pattern');
            }
        }

        foreach ($patterns as $pattern) {
            if (intval($pattern['occurrence_count']) < 3) {
                continue;
            }

            $description = sprintf(
                'Complaint pattern escalation in zone %s for %s%s.',
                $pattern['zone_id'],
                $pattern['complaint_type'],
                $pattern['slot_id'] ? ' at slot ' . $pattern['slot_id'] : ''
            );
            $this->raiseIncident($incidents, $pattern['zone_id'], 'complaint_pattern', 'medium', $description, 'complaint_pattern', 'Complaint pattern escalation');
        }

        return $context + ['incident_agent' => $incidents];
    }
}