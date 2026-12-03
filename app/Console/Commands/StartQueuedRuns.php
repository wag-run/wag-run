<?php

namespace App\Console\Commands;

use App\Engine\Engine;
use App\Enums\ExecutionStatus;
use App\Models\Execution;
use App\Models\Workflow;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('workflows:start-queued-runs')]
#[Description('Start queued runs, oldest first, as far as each workflow\'s runs per minute allow')]
class StartQueuedRuns extends Command
{
    public function handle(Engine $engine): int
    {
        $started = 0;

        $workflowIds = Execution::query()->where('status', ExecutionStatus::Queued)->distinct()->pluck('workflow_id');

        foreach (Workflow::query()->whereKey($workflowIds)->where('is_enabled', true)->get() as $workflow) {
            $started += $engine->startQueued($workflow);
        }

        $this->components->info("Started {$started} queued run(s).");

        return self::SUCCESS;
    }
}
