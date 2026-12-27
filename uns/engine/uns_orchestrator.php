<?php
date_default_timezone_set('Asia/Kolkata');

require_once __DIR__ . '/analytics_engine.php';
require_once __DIR__ . '/../agents/observer_agent.php';
require_once __DIR__ . '/../agents/memory_agent.php';
require_once __DIR__ . '/../agents/decision_agent.php';
require_once __DIR__ . '/../agents/action_agent.php';
require_once __DIR__ . '/../agents/learning_agent.php';

class UNSOrchestrator
{
    private UNSAnalyticsEngine $engine;

    public function __construct(?UNSAnalyticsEngine $engine = null)
    {
        $this->engine = $engine ?? UNSAnalyticsEngine::fromGlobals();
    }

    public function run(): array
    {
        $startedAt = microtime(true);
        $runId = $this->engine->uuid();
        if ($runId === '') {
            $runId = bin2hex(random_bytes(16));
        }

        $this->engine->ensureAgenticTables();

        $context = [
            'meta' => [
                'run_id' => $runId,
                'started_at' => $this->engine->timestamp(),
                'pipeline' => ['observer_agent', 'memory_agent', 'decision_agent', 'action_agent', 'learning_agent'],
                'errors' => []
            ]
        ];

        $agents = [
            'observer_agent' => new ObserverAgent($this->engine),
            'memory_agent' => new MemoryAgent($this->engine),
            'decision_agent' => new DecisionAgent($this->engine),
            'action_agent' => new ActionAgent($this->engine),
            'learning_agent' => new LearningAgent($this->engine)
        ];

        foreach ($agents as $name => $agent) {
            try {
                $context = $agent->run($context);
            } catch (Throwable $e) {
                $context['meta']['errors'][] = ['agent' => $name, 'message' => $e->getMessage()];
                $this->engine->logAgent($runId, $name, 'agent_failure', ['message' => $e->getMessage()], null, 'error');
            }
        }

        $context['meta']['duration_seconds'] = round(microtime(true) - $startedAt, 4);
        $context['meta']['completed_at'] = $this->engine->timestamp();
        $context['meta']['health'] = $this->engine->decisionHealthSummary();

        return $context;
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    try {
        $orchestrator = new UNSOrchestrator();
        $result = $orchestrator->run();
        if (PHP_SAPI === 'cli') {
            echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
        } else {
            sendJSON(['success' => true, 'result' => $result]);
        }
    } catch (Throwable $e) {
        if (PHP_SAPI === 'cli') {
            fwrite(STDERR, $e->getMessage() . PHP_EOL);
            exit(1);
        }
        sendJSON(['success' => false, 'error' => $e->getMessage()], 500);
    }
}
