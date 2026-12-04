<?php

declare(strict_types=1);

namespace App\Agent\Waves;

use App\Services\Chat\Reasoning\ResearchFailure;
use Illuminate\Support\Facades\Process;
use Laravel\SerializableClosure\SerializableClosure;

use function Illuminate\Support\artisan_binary;
use function Illuminate\Support\php_binary;

/** Separate PHP processes, not shared mutable tenant/DB state or extra queue workers. */
class AgentWaveExecutor
{
    public static function concurrency(): int
    {
        return max(1, min((int) config('agent.waves.concurrency', 10), (int) config('agent.waves.process_concurrency', 2)));
    }

    public function run(array $tasks, bool $forceProcess = false, ?\Closure $diagnostics = null, ?float $timeoutSeconds = null,
        ?\Closure $onResult = null): array
    {
        $observe = $diagnostics ?? static fn (string $phase, callable $operation, array $metadata = []) => $operation();
        $configuredTimeout = max(0.0, (float) config('agent.waves.timeout_seconds', 45));
        $duration = max(0.0, min($configuredTimeout, $timeoutSeconds ?? $configuredTimeout));
        $deadline = hrtime(true) + (int) ($duration * 1_000_000_000);
        $results = [];
        $report = static function (int|string $key, mixed $result) use (&$results, $onResult): void {
            $results[$key] = $result;
            $onResult?->__invoke($key, $result);
        };
        $directory = null;
        $processes = [];
        try {
            foreach (array_chunk($tasks, self::concurrency(), true) as $batch) {
                if (app()->runningUnitTests() && ! $forceProcess) {
                    foreach ($batch as $key => $task) {
                        if (hrtime(true) >= $deadline) {
                            $report($key, new ResearchFailure('research_wave_timeout'));
                            continue;
                        }
                        try {
                            $result = $observe('research.inline_task', $task,
                                ['research_flow_id' => $key, 'driver' => 'inline_test', 'error_handled' => true]);
                        } catch (\Throwable) {
                            $result = new ResearchFailure('research_branch_failed');
                        }
                        $report($key, $result);
                    }
                    continue;
                }
                $processes = [];
                $paths = [];
                if ($directory === null) {
                    $directory = sys_get_temp_dir().'/agent-wave-'.bin2hex(random_bytes(16));
                    if (! @mkdir($directory, 0700)) {
                        $directory = null;
                        foreach ($batch as $key => $_task) $report($key, new ResearchFailure('research_transport_unavailable'));
                        continue;
                    }
                }
                foreach ($batch as $key => $task) {
                    $remaining = ($deadline - hrtime(true)) / 1_000_000_000;
                    if ($remaining <= 0) {
                        $report($key, new ResearchFailure('research_wave_timeout'));
                        continue;
                    }
                    try {
                        $resultPath = $directory.'/'.bin2hex(random_bytes(16));
                        $wrapper = static function () use ($task, $resultPath) { AgentWaveResultTransport::write($resultPath, $task); return null; };
                        $processes[$key] = $observe('research.process_dispatch', fn () => Process::path(base_path())
                            ->env(['LARAVEL_INVOKABLE_CLOSURE' => base64_encode(serialize(new SerializableClosure($wrapper)))])
                            ->quietly()
                            // Laravel accepts integer seconds; the monotonic deadline below enforces fractions.
                            ->timeout(max(1, (int) ceil($remaining)))
                            // Direct argv makes the managed PID the PHP task on every
                            // platform; stopping a shell can leave its child running.
                            ->start([php_binary(), artisan_binary(), 'invoke-serialized-closure']),
                            ['research_flow_id' => $key, 'driver' => 'process', 'wait_reason' => 'process_start', 'error_handled' => true,
                                'timeout_seconds' => $remaining]);
                        $paths[$key] = $resultPath;
                    } catch (\Throwable) {
                        $report($key, new ResearchFailure('research_process_unavailable'));
                    }
                }
                // Observe every process while waiting so a slow first sibling cannot hide
                // another sibling's success when the shared deadline expires.
                while ($processes !== []) {
                    foreach ($processes as $key => $process) {
                        try {
                            if ($process->running()) continue;
                            $result = $observe('research.process_wait', static function () use ($process, $paths, $key) {
                                $result = $process->wait();
                                return $result->successful() ? AgentWaveResultTransport::read($paths[$key]) : new ResearchFailure('research_transport_process_failed');
                            }, ['research_flow_id' => $key, 'driver' => 'process', 'wait_reason' => 'process_result', 'error_handled' => true]);
                        } catch (\Throwable $exception) {
                            $process->stop(0);
                            $result = new ResearchFailure('research_process_error:'.$exception::class);
                        }
                        unset($processes[$key]);
                        $report($key, $result);
                    }
                    if ($processes === []) break;
                    if (hrtime(true) >= $deadline) {
                        foreach ($processes as $key => $process) {
                            // Check once more: completed siblings remain valid at the boundary.
                            $result = new ResearchFailure('research_wave_timeout');
                            try {
                                if (! $process->running()) {
                                    $exit = $process->wait();
                                    $result = $exit->successful() ? AgentWaveResultTransport::read($paths[$key]) : new ResearchFailure('research_transport_process_failed');
                                } else {
                                    $process->stop(0);
                                }
                            } catch (\Throwable) {
                                $process->stop(0);
                            }
                            $report($key, $result);
                        }
                        break;
                    }
                    usleep((int) min(10_000, max(1, ($deadline - hrtime(true)) / 1000)));
                }
            }
        } finally {
            foreach ($processes as $process) {
                try {
                    if ($process->running()) $process->stop(0);
                    $process->wait();
                } catch (\Throwable) {}
            }
            if ($directory !== null && is_dir($directory)) {
                foreach (glob($directory.'/*') ?: [] as $file) @unlink($file);
                @rmdir($directory);
            }
        }
        ksort($results);
        return $results;
    }
}
