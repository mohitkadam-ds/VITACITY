<?php
require_once __DIR__ . '/../engine/analytics_engine.php';

class MemoryAgent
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

        $now = $this->engine->now();
        $dayOfWeek = (int) $now->format('N');
        $hourOfDay = (int) $now->format('G');

        $profiles = [];

        foreach ($snapshots as $zoneId => $snapshot) {
            $pattern = $this->engine->historicalPattern((string) $zoneId, $dayOfWeek, $hourOfDay);
            $weights = $this->engine->adaptiveWeights((string) $zoneId);

            $profiles[$zoneId] = [
                'zone_id' => $zoneId,
                'day_of_week' => $dayOfWeek,
                'hour_of_day' => $hourOfDay,
                'historical_pattern' => $pattern,
                'adaptive_weights' => $weights,
                'observed_occupancy' => (float) ($snapshot['occupancy_percent'] ?? 0),
                'observed_booking_rate' => (float) ($snapshot['recent_bookings'] ?? 0)
            ];

            $this->engine->logAgent(
                $runId,
                'memory_agent',
                'profile_loaded',
                [
                    'zone_id' => $zoneId,
                    'pattern_strength' => $pattern['pattern_strength'] ?? null,
                    'avg_error' => $pattern['avg_error'] ?? null,
                    'weights' => $weights
                ],
                (string) $zoneId,
                'info'
            );
        }

        return $context + [
            'memory_agent' => [
                'profiles' => $profiles,
                'profile_count' => count($profiles)
            ]
        ];
    }
}
