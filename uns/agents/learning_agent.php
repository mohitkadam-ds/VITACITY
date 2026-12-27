<?php
require_once __DIR__ . '/../engine/analytics_engine.php';

class LearningAgent
{
    private UNSAnalyticsEngine $engine;

    public function __construct(UNSAnalyticsEngine $engine)
    {
        $this->engine = $engine;
    }

    public function run(array $context = []): array
    {
        $runId = (string) ($context['meta']['run_id'] ?? '');
        $candidates = $this->engine->learningCandidates(60);

        $feedbackRows = [];
        foreach ($candidates as $decision) {
            $zoneId = (string) ($decision['zone_id'] ?? '');
            if ($zoneId === '') {
                continue;
            }

            $actual = $this->engine->actualOutcomeForZone($zoneId);
            $feedback = $this->engine->recordFeedback($decision, $actual);
            if ($feedback) {
                $feedbackRows[] = $feedback;
                $this->engine->logAgent(
                    $runId,
                    'learning_agent',
                    'feedback_recorded',
                    [
                        'decision_id' => $feedback['decision_id'],
                        'zone_id' => $zoneId,
                        'error_margin' => $feedback['error_margin'],
                        'reinforcement_score' => $feedback['reinforcement_score'],
                        'predicted' => $feedback['predicted_congestion_level'],
                        'actual' => $feedback['actual_congestion_level']
                    ],
                    $zoneId,
                    ($feedback['error_margin'] ?? 0) > 20 ? 'warning' : 'info'
                );
            }
        }

        return $context + [
            'learning_agent' => [
                'feedback_count' => count($feedbackRows),
                'feedback' => $feedbackRows
            ]
        ];
    }
}
