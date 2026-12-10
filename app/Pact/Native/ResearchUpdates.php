<?php

declare(strict_types=1);

namespace App\Pact\Native;

use App\Models\AgentRun;
use App\Models\AgentRunEvent;
use App\Models\AgentToolExecution;
use PactLaravel\Models\Task;

final readonly class ResearchUpdates
{
    public const URI = 'https://askmydocs.ai/pact/research/v1';

    public function __construct(private TaskAccess $access) {}

    public function read(Task $task, ?int $after): ?array
    {
        $subject = app(SubjectResolver::class)->find((string) $task->user_id);
        if ($subject === null || ! $this->access->permits($task)) {
            return null;
        }

        $runs = AgentRun::query()->forTenant($subject->tenant_id)->where('user_id', $subject->user_id)
            ->where('project_key', $subject->project_key)->where('input_json->pact_client_task_id', $task->id)
            ->whereNull('input_json->research_parent_id')->pluck('id');
        $pageSize = 25;
        $query = AgentRunEvent::query()->whereIn('agent_run_id', $runs)
            ->whereIn('type', ['research.queued', 'research.result', 'research.findings']);
        $events = $after === null ? $query->latest('id')->limit($pageSize)->get()->reverse()
            : $query->where('id', '>', $after)->orderBy('id')->limit($pageSize + 1)->get();
        $page = $events->take($pageSize);
        $statuses = AgentToolExecution::query()->whereIn('agent_run_id', $runs)->whereIn('status', ['running', 'completed', 'failed'])
            ->selectRaw('status, count(*) as amount')->groupBy('status')->pluck('amount', 'status');
        $running = (int) ($statuses['running'] ?? 0);
        $completed = (int) ($statuses['completed'] ?? 0);
        $failed = (int) ($statuses['failed'] ?? 0);

        return [
            'cursor' => (int) ($page->last()?->id ?? $after), 'has_more' => $events->count() > $pageSize,
            'progress' => ['total' => $running + $completed + $failed, 'running' => $running, 'completed' => $completed, 'failed' => $failed],
            'updates' => $page->map(static fn (AgentRunEvent $event): array => [
                'cursor' => (int) $event->id, 'type' => $event->type, 'message' => $event->message,
                'data' => $event->payload_json['data'] ?? [],
            ])->values()->all(),
        ];
    }
}
