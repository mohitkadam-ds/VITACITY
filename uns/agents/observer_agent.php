<?php
require_once __DIR__ . '/../engine/analytics_engine.php';

class ObserverAgent
{
    private UNSAnalyticsEngine $engine;

    public function __construct(UNSAnalyticsEngine $engine)
    {
        $this->engine = $engine;
    }

    private function detectAnomalies(array $snapshot, array $memory): array
    {
        $anomalies = [];

        $gpsDensity = (int) ($snapshot['gps_density'] ?? 0);
        $bookingRate = (float) ($snapshot['recent_bookings'] ?? 0);
        $occupancy = (float) ($snapshot['occupancy_percent'] ?? 0);
        $avgSpeed = isset($snapshot['avg_speed']) ? (float) $snapshot['avg_speed'] : null;

        $historicalOccupancy = (float) ($memory['avg_occupancy'] ?? $occupancy);
        $historicalBookings = (float) ($memory['avg_bookings'] ?? $bookingRate);

        if ($gpsDensity >= max(8, (int) round($historicalBookings * 2.2))) {
            $anomalies[] = 'sudden_density_spike';
        }
        if ($occupancy >= max(82.0, $historicalOccupancy + 18.0)) {
            $anomalies[] = 'abnormal_occupancy_jump';
        }
        if ($bookingRate >= max(6.0, $historicalBookings * 1.8)) {
            $anomalies[] = 'unusual_booking_pattern';
        }
        if ($avgSpeed !== null && $avgSpeed > 0 && $avgSpeed < 10) {
            $anomalies[] = 'speed_drop_cluster';
        }

        return array_values(array_unique($anomalies));
    }

    public function run(array $context = []): array
    {
        $runId = (string) ($context['meta']['run_id'] ?? '');
        $snapshots = $this->engine->getZoneSnapshots();
        $zoneAnomalies = [];
        $criticalZones = [];

        $now = $this->engine->now();
        $dayOfWeek = (int) $now->format('N');
        $hourOfDay = (int) $now->format('G');

        foreach ($snapshots as $zoneId => $snapshot) {
            $memory = $this->engine->historicalPattern((string) $zoneId, $dayOfWeek, $hourOfDay);
            $anomalies = $this->detectAnomalies($snapshot, $memory);

            if ($anomalies) {
                $criticalZones[] = $zoneId;
                $zoneAnomalies[$zoneId] = $anomalies;

                $description = sprintf(
                    'Observer detected anomalies in %s: %s',
                    (string) ($snapshot['zone_name'] ?? $zoneId),
                    implode(', ', $anomalies)
                );
                $this->engine->recordIncident((string) $zoneId, $description, 'high', 'observer_anomaly', 'observer_agent');
            }

            $this->engine->logAgent(
                $runId,
                'observer_agent',
                'zone_observed',
                [
                    'zone_id' => $zoneId,
                    'gps_density' => $snapshot['gps_density'] ?? 0,
                    'booking_rate_per_hour' => $snapshot['recent_bookings'] ?? 0,
                    'occupancy_percent' => $snapshot['occupancy_percent'] ?? 0,
                    'anomalies' => $anomalies
                ],
                (string) $zoneId,
                $anomalies ? 'warning' : 'info'
            );
        }

        return $context + [
            'observer_agent' => [
                'zone_snapshots' => $snapshots,
                'zone_anomalies' => $zoneAnomalies,
                'critical_zones' => array_values(array_unique($criticalZones)),
                'zones_processed' => count($snapshots)
            ]
        ];
    }
}
