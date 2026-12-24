<?php

declare(strict_types=1);

namespace App\Services\Backup;

use App\Models\BackupArtifact;
use App\Models\BackupPlan;
use App\Models\BackupRun;
use Cron\CronExpression;
use Exception;
use Illuminate\Database\Eloquent\Builder;

/** Registry evidence for a single server-configured BI database. No storage access. */
final class BiBackupRegistry
{
    public function check(int $connectionId, int $planId, string $database): string
    {
        if ($connectionId < 1 || $planId < 1
            || ! preg_match('/\Ablaze_bi(?:_tenant_[a-z0-9][a-z0-9_-]{0,45})?\z/', $database)) {
            return 'unknown';
        }

        try {
            return $this->lookup($connectionId, $planId, $database);
        } catch (Exception) {
            // An unreadable registry, malformed inventory or bad schedule proves nothing.
            return 'unknown';
        }
    }

    private function lookup(int $connectionId, int $planId, string $database): string
    {
        $plan = BackupPlan::query()
            ->whereKey($planId)->where('connection_id', $connectionId)->has('connection')
            ->where('enabled', true)
            ->where(fn (Builder $q) => $q->whereNull('exclude_databases')
                ->orWhereJsonDoesntContain('exclude_databases', $database))
            ->where(fn (Builder $q) => $q->where('selection', 'all')
                ->orWhere(fn (Builder $q) => $q->where('selection', 'selected')
                    ->whereJsonLength('databases', '>', 0)->whereJsonContains('databases', $database)))
            ->first(['selection', 'cron', 'timezone', 'retention_days', 'retention_copies', 'last_run_at']);

        if (! $plan) {
            return 'unknown';
        }

        // Take the latest attempt first. Filtering for successes here would hide
        // a later failed, partial or still-running backup.
        $runs = BackupRun::query()->where('backup_plan_id', $planId)->where('connection_id', $connectionId);
        $run = (clone $runs)->latest('id')
            ->first(['id', 'status', 'trigger', 'started_at', 'finished_at', 'created_at']);
        if (! $run || ! $this->fresh($plan, $run)) {
            return 'unknown';
        }

        $inventory = (clone $runs)->whereKey($run->id)->whereJsonLength('databases', '>', 0);
        if ((clone $inventory)->whereJsonContains('databases', $database)->exists()) {
            $copy = BackupArtifact::query()
                ->where('backup_run_id', $run->id)->where('database', $database)
                ->where('size_bytes', '>', 0)
                ->where(fn (Builder $q) => $q->where('disk', 'local')->orWhereNotNull('destination_id'));

            // Some registry collations equate upper and lower case.
            if (in_array($copy->getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                $copy->whereRaw('BINARY `database` = ?', [$database]);
            }

            return $copy->exists() ? 'present' : 'unknown';
        }

        // A selected list cannot establish absence. RunBackupJob enumerates the
        // server for an all-plan, but even an empty enumeration can be "success".
        if ($plan->selection !== 'all' || ! $inventory->where('total_bytes', '>', 0)->exists()) {
            return 'unknown';
        }

        // A manual run or an older plan on this connection can also have
        // evidence for this exact database. It can only veto an absence.
        $seen = BackupRun::query()->where('connection_id', $connectionId)
            ->where(fn (Builder $q) => $q->whereJsonContains('databases', $database)
                ->orWhereHas('artifacts', fn (Builder $a) => $a->withTrashed()->where('database', $database)))
            ->exists();

        return $seen ? 'unknown' : 'absent';
    }

    private function fresh(BackupPlan $plan, BackupRun $run): bool
    {
        $now = now()->toImmutable();
        if ($run->trigger !== 'scheduled' || $run->status !== 'success'
            || ! $run->started_at || ! $run->finished_at || ! $run->created_at
            || $run->finished_at->lt($run->started_at) || $run->finished_at->gt($now)
            || $plan->last_run_at?->gt($run->started_at)
            || ($plan->retention_days !== null && ($plan->retention_days < 1
                || $run->created_at->lt($now->subDays($plan->retention_days))))
            || ($plan->retention_copies !== null && $plan->retention_copies < 1)) {
            return false;
        }

        // Same schedule and grace window as BackupHealthChecker. Its public
        // checkPlan() loads whole run rows, including logs, and accepts partial.
        $deadline = $now->subHours(max(0, (int) config('backup.health.grace_hours')));
        $slot = (new CronExpression($plan->cron))->getPreviousRunDate($deadline, 0, true, $plan->timezone);

        return $run->started_at->gte($slot);
    }
}
