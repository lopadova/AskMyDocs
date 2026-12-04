<?php

namespace Tests\Unit\Agent;

use App\Services\Chat\Reasoning\ResearchFailure;
use App\Agent\Waves\AgentWaveExecutor;
use Tests\TestCase;

class AgentWaveExecutorTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Testbench's skeleton is not this application's Artisan entry point.
        app()->setBasePath(dirname(__DIR__, 3));
    }

    public function test_native_processes_overlap_and_failure_keeps_sibling_results(): void
    {
        config(['agent.waves.concurrency' => 3, 'agent.waves.timeout_seconds' => 15]);
        $tasks = [];
        for ($i = 0; $i < 2; $i++) {
            $tasks[$i] = static function () {
                $start = microtime(true);
                usleep(700000);
                return ['pid' => getmypid(), 'start' => $start, 'end' => microtime(true)];
            };
        }
        $tasks[2] = static function () { throw new \RuntimeException('Synthetic branch failure'); };
        $results = app(AgentWaveExecutor::class)->run($tasks, forceProcess: true);
        $this->assertIsArray($results[0], json_encode($results));
        $this->assertNotSame($results[0]['pid'], $results[1]['pid']);
        $this->assertLessThan(min($results[0]['end'], $results[1]['end']), max($results[0]['start'], $results[1]['start']));
        $this->assertInstanceOf(ResearchFailure::class, $results[2]);
    }

    public function test_process_results_ignore_output_and_preserve_binary_values(): void
    {
        config(['agent.waves.concurrency' => 3, 'agent.waves.timeout_seconds' => 15]);
        $tasks = [];
        foreach (['documents', 'api'] as $kind) {
            $tasks[] = static function () use ($kind) {
                echo "bootstrap\x1b[31m noisy output\n";
                $start = microtime(true);
                usleep(700000);
                $value = new \App\Agent\Tools\AgentToolActionResult(
                    ['kind' => $kind, 'data' => "binary\0\xff", 'pid' => getmypid(), 'start' => $start, 'end' => microtime(true)], 1
                );
                echo "trailing output\n";
                return $value;
            };
        }
        $tasks[] = static fn () => null;
        $results = app(AgentWaveExecutor::class)->run($tasks, forceProcess: true);
        $this->assertInstanceOf(\App\Agent\Tools\AgentToolActionResult::class, $results[0]);
        $this->assertInstanceOf(\App\Agent\Tools\AgentToolActionResult::class, $results[1]);
        $this->assertSame("binary\0\xff", $results[0]->body['data']);
        $this->assertSame('documents', $results[0]->body['kind']);
        $this->assertSame('api', $results[1]->body['kind']);
        $this->assertNotSame($results[0]->body['pid'], $results[1]->body['pid']);
        $this->assertLessThan(min($results[0]->body['end'], $results[1]->body['end']), max($results[0]->body['start'], $results[1]->body['start']));
        $this->assertNull($results[2]);
    }

    public function test_wide_logical_wave_respects_the_php_process_limit_and_keeps_all_results(): void
    {
        config(['agent.waves.concurrency' => 10, 'agent.waves.process_concurrency' => 2, 'agent.waves.timeout_seconds' => 15]);
        $tasks = [];
        for ($i = 0; $i < 5; $i++) {
            $tasks[] = static function () {
                $start = microtime(true);
                usleep(300000);
                return ['start' => $start, 'end' => microtime(true)];
            };
        }
        $results = app(AgentWaveExecutor::class)->run($tasks, forceProcess: true);
        $this->assertCount(5, $results);
        $events = [];
        foreach ($results as $result) {
            $this->assertIsArray($result);
            $events[] = [$result['start'], 1];
            $events[] = [$result['end'], -1];
        }
        sort($events);
        $active = $peak = 0;
        foreach ($events as [, $change]) $peak = max($peak, $active += $change);
        $this->assertSame(2, $peak, 'Two tasks overlap, but the wide wave never boots five PHP workers together.');
    }

    public function test_timeout_does_not_discard_the_completed_sibling(): void
    {
        config(['agent.waves.concurrency' => 2, 'agent.waves.timeout_seconds' => 1]);
        $results = app(AgentWaveExecutor::class)->run([
            static function () { sleep(3); return 'late'; },
            static fn () => 'finished',
        ], forceProcess: true);
        $this->assertInstanceOf(ResearchFailure::class, $results[0]);
        $this->assertSame('finished', $results[1]);
    }

    public function test_observes_completed_result_before_a_slow_process_can_finish(): void
    {
        config(['agent.waves.concurrency' => 2, 'agent.waves.process_concurrency' => 2, 'agent.waves.timeout_seconds' => 8]);
        $receipt = sys_get_temp_dir().'/wave-first-receipt-'.bin2hex(random_bytes(8));
        $arrival = [];
        try {
            $results = app(AgentWaveExecutor::class)->run([
                'slow' => static function () use ($receipt) {
                    $deadline = microtime(true) + 4;
                    while (! is_file($receipt) && microtime(true) < $deadline) {
                        usleep(10000);
                    }

                    return is_file($receipt) ? 'released by first observation' : 'callback arrived too late';
                },
                'fast' => static fn () => 'first',
            ], forceProcess: true, onResult: static function ($key, $result) use ($receipt, &$arrival): void {
                $arrival[] = $key;
                if ($key === 'fast' && $result === 'first') {
                    file_put_contents($receipt, 'verified');
                }
            });
            $this->assertSame(['fast', 'slow'], $arrival);
            $this->assertSame('released by first observation', $results['slow']);
        } finally {
            if (is_file($receipt)) unlink($receipt);
        }
    }

    public function test_the_managed_process_is_the_task_process(): void
    {
        config(['agent.waves.timeout_seconds' => 15]);
        $managedPid = null;
        $results = app(AgentWaveExecutor::class)->run([
            static fn () => getmypid(),
        ], forceProcess: true, diagnostics: static function (string $phase, callable $operation) use (&$managedPid) {
            $result = $operation();
            if ($phase === 'research.process_dispatch') $managedPid = $result->id();
            return $result;
        });

        $this->assertIsInt($results[0]);
        $this->assertSame($managedPid, $results[0], 'Stopping the managed process must stop the actual research task.');
    }

    public function test_a_timed_out_task_cannot_continue_writing_after_the_wave_returns(): void
    {
        config(['agent.waves.timeout_seconds' => 15]);
        $marker = sys_get_temp_dir().'/wave-stopped-'.uniqid('', true);
        try {
            $results = app(AgentWaveExecutor::class)->run([
                static function () use ($marker) {
                    file_put_contents($marker, 'started');
                    usleep(1600000);
                    file_put_contents($marker, 'continued');
                    return 'late';
                },
            ], forceProcess: true, timeoutSeconds: 1, diagnostics: static function (string $phase, callable $operation) use ($marker) {
                $result = $operation();
                if ($phase === 'research.process_dispatch') {
                    // Make the regression exercise an entered task even when
                    // bootstrap takes longer on a busy CI worker.
                    $until = hrtime(true) + 10_000_000_000;
                    while (! is_file($marker) && $result->running() && hrtime(true) < $until) usleep(10000);
                }
                return $result;
            });
            $this->assertInstanceOf(ResearchFailure::class, $results[0]);
            $this->assertFileExists($marker, 'The task must have started before its timeout.');
            usleep(1800000);
            $this->assertSame('started', file_get_contents($marker), 'A timed-out child must not outlive the common barrier.');
        } finally {
            if (is_file($marker)) unlink($marker);
        }
    }

    public function test_next_wave_starts_only_after_all_previous_tasks_finish(): void
    {
        config(['agent.waves.concurrency' => 2, 'agent.waves.timeout_seconds' => 15]);
        $executor = app(AgentWaveExecutor::class);
        $first = $executor->run([
            static function () { usleep(200000); return microtime(true); },
            static function () { usleep(500000); return microtime(true); },
        ], forceProcess: true);
        $second = $executor->run([static fn () => microtime(true)], forceProcess: true);
        $this->assertIsFloat($first[0]);
        $this->assertIsFloat($first[1]);
        $this->assertIsFloat($second[0]);
        $this->assertGreaterThanOrEqual(max($first), $second[0]);
    }

    public function test_total_wave_deadline_stops_late_batch_and_preserves_finished_sibling(): void
    {
        config(['agent.waves.concurrency' => 2, 'agent.waves.timeout_seconds' => 15]);
        $marker = sys_get_temp_dir().'/wave-deadline-'.uniqid('', true);
        try {
            $start = microtime(true);
            $results = app(AgentWaveExecutor::class)->run([
                static function () { usleep(250000); return 'first'; },
                static function () { usleep(250000); return 'second'; },
                static function () { sleep(4); return 'too late'; },
                static fn () => 'finished sibling',
                static function () use ($marker) { file_put_contents($marker, 'started'); return 'must not run'; },
            ], forceProcess: true, timeoutSeconds: 1.2);
            $this->assertLessThan(3, microtime(true) - $start);
            $this->assertSame('first', $results[0]);
            $this->assertSame('second', $results[1]);
            $this->assertInstanceOf(ResearchFailure::class, $results[2]);
            $this->assertSame('finished sibling', $results[3]);
            $this->assertInstanceOf(ResearchFailure::class, $results[4]);
            $this->assertFileDoesNotExist($marker);
        } finally {
            if (is_file($marker)) unlink($marker);
        }
    }

}
