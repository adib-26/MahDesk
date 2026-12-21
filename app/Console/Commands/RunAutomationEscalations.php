<?php

namespace App\Console\Commands;

use App\Jobs\RunWorkspaceEscalations;
use App\Models\AutomationRule;
use App\Models\Workspace;
use App\Services\AutomationEngine;
use App\Services\EscalationRunner;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

class RunAutomationEscalations extends Command
{
    protected $signature = 'desk:run-automations
        {--workspace= : Optional workspace slug to scope evaluation}
        {--queue : Dispatch one queued job per workspace instead of evaluating here}';

    protected $description = 'Evaluate time-based workflow escalation rules across unresolved tickets';

    public function handle(EscalationRunner $runner): int
    {
        $slug = $this->option('workspace');
        $workspace = $slug ? Workspace::query()->where('slug', $slug)->first() : null;

        if ($slug && ! $workspace) {
            $this->error("Workspace [{$slug}] not found.");

            return self::FAILURE;
        }

        $workspaceIds = $this->workspacesWithEscalationRules($workspace);

        if ($this->option('queue')) {
            $workspaceIds->each(fn (int $id) => RunWorkspaceEscalations::dispatch($id));

            $this->info(sprintf(
                '[%s] requested escalation runs for %d workspace(s); a workspace whose last run is still queued is skipped',
                now()->format('H:i:s'),
                $workspaceIds->count(),
            ));

            return self::SUCCESS;
        }

        $evaluated = 0;
        $triggered = 0;
        $summaries = [];

        foreach (Workspace::query()->whereKey($workspaceIds)->orderBy('id')->get() as $target) {
            $stats = $runner->run($target, waitSeconds: 30);

            if ($stats === null) {
                $this->warn("Skipped {$target->slug}: another escalation run is still in progress.");

                continue;
            }

            $evaluated += $stats['evaluated'];
            $triggered += $stats['triggered'];
            array_push($summaries, ...$stats['summaries']);
        }

        $this->info(sprintf(
            '[%s] evaluated %d ticket(s), triggered %d escalation(s)',
            now()->format('H:i:s'),
            $evaluated,
            $triggered,
        ));

        foreach ($summaries as $summary) {
            $this->line("  • {$summary}");
        }

        return self::SUCCESS;
    }

    /** @return Collection<int, int> */
    private function workspacesWithEscalationRules(?Workspace $workspace): Collection
    {
        return AutomationRule::query()
            ->where('event', AutomationEngine::EVENT_TICKET_ESCALATION)
            ->where('is_active', true)
            ->when($workspace, fn ($query) => $query->where('workspace_id', $workspace->id))
            ->distinct()
            ->orderBy('workspace_id')
            ->pluck('workspace_id')
            ->map(fn ($id) => (int) $id);
    }
}
