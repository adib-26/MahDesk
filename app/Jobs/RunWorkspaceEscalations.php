<?php

namespace App\Jobs;

use App\Enums\QueueName;
use App\Models\Workspace;
use App\Services\EscalationRunner;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Evaluates one workspace's escalation rules. The scheduler dispatches one per
 * workspace every minute; workers run them in parallel.
 *
 * Unique per workspace: while a run is queued or running, the next minute's
 * dispatch is dropped instead of piling up behind it.
 */
class RunWorkspaceEscalations implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 120];

    public int $timeout = 90;

    /** Release the unique lock after five minutes even if a worker died mid-run. */
    public int $uniqueFor = 300;

    public function __construct(public int $workspaceId)
    {
        $this->onQueue(QueueName::Automations);
    }

    public function uniqueId(): string
    {
        return (string) $this->workspaceId;
    }

    public function handle(EscalationRunner $runner): void
    {
        $workspace = Workspace::find($this->workspaceId);

        if (! $workspace) {
            return;
        }

        // Null means a manual run holds the workspace; the next minute's job catches up.
        $stats = $runner->run($workspace);

        if ($stats !== null && $stats['triggered'] > 0) {
            Log::info('Escalation rules triggered.', [
                'workspace_id' => $workspace->id,
                'evaluated' => $stats['evaluated'],
                'triggered' => $stats['triggered'],
            ]);
        }
    }
}
