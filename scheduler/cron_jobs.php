<?php
date_default_timezone_set('Asia/Kolkata');

require_once __DIR__ . '/../uns/orchestrator.php';
require_once __DIR__ . '/../uns/agents/observer_agent.php';
require_once __DIR__ . '/../uns/agents/memory_agent.php';
require_once __DIR__ . '/../uns/agents/decision_agent.php';
require_once __DIR__ . '/../uns/agents/action_agent.php';
require_once __DIR__ . '/../uns/agents/learning_agent.php';

if (PHP_SAPI !== 'cli') {
    sendJSON(['success' => false, 'error' => 'CLI only'], 405);
}

$job = $argv[1] ?? 'orchestrator';
$intervalSeconds = max(30, intval($argv[2] ?? 60));
$maxRuns = max(0, intval($argv[3] ?? 0));
$engine = UNSAnalyticsEngine::fromGlobals();
$engine->ensureAgenticTables();

$jobs = [
    'orchestrator' => function () use ($engine) {
        return (new UNSOrchestrator($engine))->run();
    },
    'observer' => function () use ($engine) {
        return (new ObserverAgent($engine))->run(['meta' => ['run_id' => $engine->uuid()]])['observer_agent'] ?? [];
    },
    'memory' => function () use ($engine) {
        $ctx = (new ObserverAgent($engine))->run(['meta' => ['run_id' => $engine->uuid()]]);
        return (new MemoryAgent($engine))->run($ctx)['memory_agent'] ?? [];
    },
    'decision' => function () use ($engine) {
        $ctx = (new ObserverAgent($engine))->run(['meta' => ['run_id' => $engine->uuid()]]);
        $ctx = (new MemoryAgent($engine))->run($ctx);
        return (new DecisionAgent($engine))->run($ctx)['decision_agent'] ?? [];
    },
    'action' => function () use ($engine) {
        $ctx = (new ObserverAgent($engine))->run(['meta' => ['run_id' => $engine->uuid()]]);
        $ctx = (new MemoryAgent($engine))->run($ctx);
        $ctx = (new DecisionAgent($engine))->run($ctx);
        return (new ActionAgent($engine))->run($ctx)['action_agent'] ?? [];
    },
    'learning' => function () use ($engine) {
        return (new LearningAgent($engine))->run(['meta' => ['run_id' => $engine->uuid()]])['learning_agent'] ?? [];
    },
    // Legacy aliases for backward compatibility
    'data' => function () use ($engine) {
        return (new ObserverAgent($engine))->run(['meta' => ['run_id' => $engine->uuid()]])['observer_agent'] ?? [];
    },
    'congestion' => function () use ($engine) {
        $ctx = (new ObserverAgent($engine))->run(['meta' => ['run_id' => $engine->uuid()]]);
        $ctx = (new MemoryAgent($engine))->run($ctx);
        return (new DecisionAgent($engine))->run($ctx)['decision_agent'] ?? [];
    },
    'incident' => function () use ($engine) {
        return (new ObserverAgent($engine))->run(['meta' => ['run_id' => $engine->uuid()]])['observer_agent'] ?? [];
    },
    'prediction' => function () use ($engine) {
        $ctx = (new ObserverAgent($engine))->run(['meta' => ['run_id' => $engine->uuid()]]);
        $ctx = (new MemoryAgent($engine))->run($ctx);
        return (new DecisionAgent($engine))->run($ctx)['decision_agent'] ?? [];
    }
];

function schedulerOutput(array $payload, int $exitCode = 0): void
{
    echo json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
    exit($exitCode);
}

try {
    if ($job === 'daemon') {
        $runs = 0;
        while (true) {
            $runs++;
            try {
                $result = (new UNSOrchestrator($engine))->run();
                echo json_encode([
                    'success' => true,
                    'status' => 'success',
                    'job' => 'daemon',
                    'run' => $runs,
                    'interval_seconds' => $intervalSeconds,
                    'result' => $result
                ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
            } catch (Throwable $e) {
                error_log('UNS scheduler daemon failure: ' . $e->getMessage());
                echo json_encode([
                    'success' => false,
                    'status' => 'error',
                    'job' => 'daemon',
                    'run' => $runs,
                    'interval_seconds' => $intervalSeconds,
                    'message' => $e->getMessage(),
                    'timestamp' => date('Y-m-d H:i:s')
                ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
            }

            if ($maxRuns > 0 && $runs >= $maxRuns) {
                break;
            }

            sleep($intervalSeconds);
        }

        exit(0);
    }

    if (!isset($jobs[$job])) {
        schedulerOutput([
            'success' => false,
            'status' => 'error',
            'message' => "Unknown job: {$job}",
            'timestamp' => date('Y-m-d H:i:s')
        ], 1);
    }

    schedulerOutput([
        'success' => true,
        'status' => 'success',
        'job' => $job,
        'result' => $jobs[$job](),
        'timestamp' => date('Y-m-d H:i:s')
    ]);
} catch (Throwable $e) {
    error_log('UNS scheduler failure: ' . $e->getMessage());
    schedulerOutput([
        'success' => false,
        'status' => 'error',
        'job' => $job,
        'message' => $e->getMessage(),
        'timestamp' => date('Y-m-d H:i:s')
    ], 1);
}
