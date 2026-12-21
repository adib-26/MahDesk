<?php

namespace App\Services;

use App\Models\Workspace;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * Runs one workspace's time-based escalation rules under a lock. The queued
 * job, the console command and the "Run escalations" button can then never
 * evaluate the same workspace at once and escalate a ticket twice.
 */
class EscalationRunner
{
    /** Upper bound on how long a run holds the lock if its process dies mid-run. */
    private const LOCK_SECONDS = 300;

    public function __construct(private AutomationEngine $engine) {}

    /**
     * @param  int  $waitSeconds  how long to wait for a run that is already in progress
     * @return array{evaluated: int, triggered: int, summaries: list<string>}|null null if another run kept the lock
     */
    public function run(Workspace $workspace, int $waitSeconds = 0): ?array
    {
        try {
            return Cache::lock("desk:escalations:{$workspace->id}", self::LOCK_SECONDS)
                ->block($waitSeconds, fn () => $this->engine->runEscalations($workspace));
        } catch (LockTimeoutException) {
            return null;
        }
    }
}
