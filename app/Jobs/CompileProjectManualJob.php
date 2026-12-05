<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Kb\ProjectManual\ProjectManual;
use App\Services\Kb\ProjectManual\ProjectManualCompiler;
use App\Support\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;
use Throwable;

final class CompileProjectManualJob implements ShouldQueue, ShouldBeUniqueUntilProcessing
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    public int $timeout = 90;

    public int $uniqueFor = 150;

    public array $backoff = [30, 120, 300, 600];

    public function __construct(public readonly string $tenant, public readonly string $project)
    {
        $this->onQueue(config('kb.autowiki.queue', 'default'));
    }

    public static function schedule(string $tenant, string $project, ?int $delaySeconds = null): bool
    {
        try {
            if (! ProjectManual::enabled($tenant, $project)) {
                return false;
            }
            self::dispatch($tenant, $project)->delay($delaySeconds ?? (int) config('project-manual.debounce_seconds', 30))->afterCommit();
            return true;
        } catch (Throwable $exception) {
            Log::warning('Project manual compilation could not be queued.', ['tenant_id' => $tenant, 'project_key' => $project, 'error' => $exception::class]);
            return false;
        }
    }

    public function uniqueId(): string
    {
        return hash('sha256', $this->tenant.':'.$this->project);
    }

    public function middleware(): array
    {
        return [(new WithoutOverlapping($this->uniqueId(), 15))->expireAfter(120)];
    }

    public function handle(ProjectManualCompiler $compiler, TenantContext $tenants): void
    {
        if (! ProjectManual::enabled($this->tenant, $this->project)) {
            return;
        }

        $previousTenant = $tenants->current();
        try {
            $tenants->set($this->tenant);
            $more = $compiler->compile($this->tenant, $this->project, max(1, (int) config('project-manual.batch_size', 12)));
            if ($more) {
                self::schedule($this->tenant, $this->project);
            }
        } finally {
            $tenants->set($previousTenant);
        }
    }
}
