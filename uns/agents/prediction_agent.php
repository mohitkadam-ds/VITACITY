<?php
require_once __DIR__ . '/../engine/analytics_engine.php';

class PredictionAgent
{
    private UNSAnalyticsEngine $engine;

    public function __construct(UNSAnalyticsEngine $engine)
    {
        $this->engine = $engine;
    }

    private function classify(float $score): string
    {
        if ($score >= 72) {
            return 'high';
        }
        if ($score >= 46) {
            return 'medium';
        }
        return 'low';
    }

    private function normalizedPredictionTime(int $minutesAhead): DateTimeImmutable
    {
        $target = $this->engine->now()->modify('+' . $minutesAhead . ' minutes');
        return $target->setTime(
            intval($target->format('H')),
            intval($target->format('i')),
            0
        );
    }

    public function run(array $context = []): array
    {
        $snapshots = $context['data_agent']['zone_snapshots'] ?? $this->engine->getZoneSnapshots();
        $analytics = $context['data_agent']['structured_analytics'] ?? [];
        $congestion = $context['congestion_agent'] ?? [];
        $predictions = [];
        $horizons = [
            ['label' => '30 minutes', 'minutes' => 30, 'weight' => 1.00, 'confidence_penalty' => 0.00],
            ['label' => '1 hour', 'minutes' => 60, 'weight' => 0.92, 'confidence_penalty' => 0.04],
            ['label' => '3 hours', 'minutes' => 180, 'weight' => 0.82, 'confidence_penalty' => 0.10]
        ];

        foreach ($snapshots as $zoneId => $snapshot) {
            $telemetry = $analytics[$zoneId] ?? [];
            $currentCongestion = $congestion[$zoneId] ?? [];
            $historicalAverage = $this->engine->recentCongestionAverage($zoneId, 12);

            foreach ($horizons as $horizon) {
                $predictionTime = $this->normalizedPredictionTime($horizon['minutes']);
                $dayOfWeek = intval($predictionTime->format('N'));
                $hourOfDay = intval($predictionTime->format('G'));
                $history = $this->engine->getLearningPattern($zoneId, $dayOfWeek, $hourOfDay);

                $gpsDensityInput = intval($telemetry['gps_density'] ?? $snapshot['gps_density'] ?? 0);
                $parkingOccupancyInput = round(floatval($snapshot['occupancy_percent'] ?? 0), 2);
                $bookingRateInput = round(floatval($snapshot['recent_bookings'] ?? 0), 2);
                $avgVehicleSpeedInput = isset($telemetry['avg_speed']) && $telemetry['avg_speed'] !== null
                    ? round(floatval($telemetry['avg_speed']), 2)
                    : round(floatval($telemetry['baseline_speed'] ?? $snapshot['avg_speed'] ?? 20), 2);
                $historicalOccupancy = round(floatval($history['avg_occupancy'] ?? $parkingOccupancyInput), 2);
                $historicalPatternStrength = floatval($history['pattern_strength'] ?? 0.55);

                $gpsDensityScore = min(100, $gpsDensityInput * 12);
                $occupancyScore = min(100, max($parkingOccupancyInput, $historicalOccupancy));
                $bookingScore = min(100, $bookingRateInput * 18);
                $speedScore = max(0, 100 - min(100, $avgVehicleSpeedInput * 3.5));
                $congestionScore = floatval($currentCongestion['congestion_index'] ?? $currentCongestion['density'] ?? 0);
                $historicalScore = min(100, ($historicalAverage * 0.55) + ($historicalOccupancy * 0.45));
                $patternScore = min(100, $historicalPatternStrength * 100);
                $anomalyBoost = 0;
                if (!empty($telemetry['density_spike_detected'])) {
                    $anomalyBoost += 10;
                }
                if (!empty($telemetry['speed_drop_detected'])) {
                    $anomalyBoost += 12;
                }
                if (!empty($telemetry['abnormal_parking_occupancy'])) {
                    $anomalyBoost += 8;
                }

                $predictedScore = round(
                    (
                        ($gpsDensityScore * 0.24) +
                        ($occupancyScore * 0.25) +
                        ($bookingScore * 0.16) +
                        ($speedScore * 0.16) +
                        ($congestionScore * 0.10) +
                        ($historicalScore * 0.06) +
                        ($patternScore * 0.03)
                    ) * $horizon['weight'] + $anomalyBoost,
                    2
                );
                $predictedScore = max(10, min(99, $predictedScore));
                $predictedLevel = $this->classify($predictedScore);

                $predictedOccupancy = intval(round(min(98, max(8,
                    ($parkingOccupancyInput * 0.52) +
                    ($historicalOccupancy * 0.18) +
                    ($gpsDensityScore * 0.12) +
                    ($bookingScore * 0.10) +
                    ((100 - $speedScore) * 0.08)
                ))));

                $dataCoverage = 0.30;
                $dataCoverage += $gpsDensityInput > 0 ? 0.12 : 0.00;
                $dataCoverage += $bookingRateInput > 0 ? 0.12 : 0.00;
                $dataCoverage += $avgVehicleSpeedInput > 0 ? 0.10 : 0.00;
                $dataCoverage += $parkingOccupancyInput > 0 ? 0.10 : 0.00;
                $dataCoverage += min(0.18, $historicalPatternStrength * 0.20);
                $confidence = round(min(0.97, max(0.52, $dataCoverage - $horizon['confidence_penalty'])), 4);
                $predictionFor = $predictionTime->format('Y-m-d H:i:s');

                $this->engine->upsertPrediction(
                    $zoneId,
                    'uns_congestion_forecast',
                    $horizon['minutes'],
                    $predictionFor,
                    $confidence,
                    $predictedOccupancy,
                    $predictedLevel,
                    [
                        'gps_density' => $gpsDensityInput,
                        'parking_occupancy' => $parkingOccupancyInput,
                        'booking_rate' => $bookingRateInput,
                        'avg_vehicle_speed' => $avgVehicleSpeedInput
                    ]
                );

                $predictions[] = [
                    'zone_id' => $zoneId,
                    'prediction_for' => $predictionFor,
                    'prediction_window' => $horizon['label'],
                    'prediction_window_minutes' => $horizon['minutes'],
                    'gps_density_input' => $gpsDensityInput,
                    'parking_occupancy_input' => $parkingOccupancyInput,
                    'booking_rate_input' => $bookingRateInput,
                    'avg_vehicle_speed_input' => $avgVehicleSpeedInput,
                    'predicted_occupancy_percent' => $predictedOccupancy,
                    'predicted_congestion_score' => $predictedScore,
                    'predicted_congestion_level' => $predictedLevel,
                    'confidence_score' => $confidence
                ];
            }
        }

        return $context + ['prediction_agent' => $predictions];
    }
}

