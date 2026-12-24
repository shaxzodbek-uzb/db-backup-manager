<?php

use App\Models\BackupArtifact;
use App\Models\BackupPlan;
use App\Models\BackupRun;
use App\Services\Backup\BiBackupRegistry;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    expect(DB::connection()->getDriverName())->toBe('sqlite')
        ->and(DB::connection()->getDatabaseName())->toBe(':memory:');
    $this->travelTo(now()->parse('2026-12-23 07:00:00 UTC'));
    config(['backup.health.grace_hours' => 3]);
    $this->registry = new BiBackupRegistry;
    $this->plan = BackupPlan::factory()->create();
    $this->target = 'blaze_bi_tenant_abc-123';
    $this->run = BackupRun::factory()->create([
        'connection_id' => $this->plan->connection_id,
        'backup_plan_id' => $this->plan->id,
        'trigger' => 'scheduled',
        'databases' => [$this->target],
        'started_at' => now()->subHour(),
        'finished_at' => now()->subMinutes(55),
        'created_at' => now()->subHour(),
    ]);
    $this->check = fn () => $this->registry->check($this->plan->connection_id, $this->plan->id, $this->target);
});

it('returns present only for an exact retained BI artifact', function (string $name, string $selection) {
    $this->target = $name;
    $this->plan->update(['selection' => $selection, 'databases' => $selection === 'selected' ? [$name] : null]);
    $this->run->update(['databases' => [$name]]);
    BackupArtifact::factory()->create(['backup_run_id' => $this->run->id, 'database' => $name]);

    DB::enableQueryLog();
    expect(($this->check)())->toBe('present');
    foreach (DB::getQueryLog() as $query) {
        expect($query['query'])->not->toMatch('/\b(password|host|username|ssh_private_key|error|log|path|checksum)\b/i')
            ->not->toMatch('/^select\s+(?:\*|[^()]*["`]databases["`])/i');
    }
    DB::disableQueryLog();
})->with([['blaze_bi', 'all'], ['blaze_bi_tenant_abc-123', 'selected']]);

it('returns absent only after a complete current all-databases inventory without any target history', function () {
    $this->run->update(['databases' => ['example']]);
    BackupArtifact::factory()->create(['backup_run_id' => $this->run->id, 'database' => 'example']);
    expect(($this->check)())->toBe('absent');
});

it('returns unknown for an invalid target before any query', function (string $name) {
    DB::enableQueryLog();
    expect($this->registry->check($this->plan->connection_id, $this->plan->id, $name))->toBe('unknown')
        ->and(DB::getQueryLog())->toBe([]);
    DB::disableQueryLog();
})->with([
    '', 'example', 'blaze_bi_tenant_', 'blaze_bi_tenant_%', 'blaze_bi_tenant_a/b', "blaze_bi\n",
    'blaze_bi_tenant_ABC', 'blaze_bi_tenant_'.str_repeat('a', 47),
]);

it('returns unknown when a manual run or another plan logged this exact database', function (string $kind) {
    $this->run->update(['databases' => ['example']]);
    $prior = BackupRun::factory()->create([
        'connection_id' => $this->plan->connection_id,
        'backup_plan_id' => $kind === 'manual' ? null : BackupPlan::factory()->create([
            'connection_id' => $this->plan->connection_id,
        ])->id,
        'trigger' => $kind === 'manual' ? 'manual' : 'scheduled',
        'started_at' => now()->subDay(),
        'finished_at' => now()->subDay(),
        'databases' => $kind === 'inventory' ? [$this->target] : null,
    ]);
    if ($kind !== 'inventory') {
        $copy = BackupArtifact::factory()->create(['backup_run_id' => $prior->id, 'database' => $this->target]);
        if ($kind === 'deleted') {
            $copy->delete();
        }
    }
    expect(($this->check)())->toBe('unknown');
})->with(['manual', 'another-plan', 'deleted', 'inventory']);

it('returns absent without mixing in the same name from another connection', function () {
    $this->run->update(['databases' => ['example']]);
    $other = BackupRun::factory()->create(['databases' => [$this->target]]);
    BackupArtifact::factory()->create(['backup_run_id' => $other->id, 'database' => $this->target]);
    expect(($this->check)())->toBe('absent');
});

it('returns unknown for a wrong connection, plan or tenant', function () {
    BackupArtifact::factory()->create(['backup_run_id' => $this->run->id, 'database' => 'blaze_bi_tenant_other']);
    expect(($this->check)())->toBe('unknown')
        ->and($this->registry->check(999, $this->plan->id, $this->target))->toBe('unknown')
        ->and($this->registry->check($this->plan->connection_id, 999, $this->target))->toBe('unknown');
    $this->plan->update(['selection' => 'selected', 'databases' => ['blaze_bi_tenant_other']]);
    $this->run->update(['databases' => ['blaze_bi_tenant_other']]);
    expect(($this->check)())->toBe('unknown');
});

it('returns unknown for disabled, excluded, stale or invalid plans', function (array $attributes) {
    BackupArtifact::factory()->create(['backup_run_id' => $this->run->id, 'database' => $this->target]);
    $this->plan->update($attributes);
    expect(($this->check)())->toBe('unknown');
})->with([
    [['enabled' => false]],
    [['exclude_databases' => ['blaze_bi_tenant_abc-123']]],
    [['selection' => 'selected', 'databases' => []]],
    [['cron' => 'bad schedule']],
    [['timezone' => 'Unknown/Zone']],
    [['last_run_at' => '2026-12-23 06:45:00']],
]);

it('returns unknown for unusable copies even with a matching inventory', function () {
    expect(($this->check)())->toBe('unknown');
    $copy = BackupArtifact::factory()->create([
        'backup_run_id' => $this->run->id, 'database' => $this->target, 'size_bytes' => 0,
    ]);
    expect(($this->check)())->toBe('unknown');
    $copy->update(['size_bytes' => 12]);
    $copy->delete();
    expect(($this->check)())->toBe('unknown');
    $this->run->update(['databases' => ['example']]);
    expect(($this->check)())->toBe('unknown');
});

it('returns unknown when the latest attempt cannot verify an earlier copy', function (string $status) {
    BackupArtifact::factory()->create(['backup_run_id' => $this->run->id, 'database' => $this->target]);
    BackupRun::factory()->create([
        'connection_id' => $this->plan->connection_id,
        'backup_plan_id' => $this->plan->id,
        'trigger' => 'scheduled',
        'status' => $status,
        'databases' => ['example'],
    ]);
    expect(($this->check)())->toBe('unknown');
})->with(['failed', 'partial', 'pending', 'running', 'success']);

it('returns unknown for a missing run, incomplete inventory or impossible times', function (array $attributes) {
    $this->run->update($attributes);
    expect(($this->check)())->toBe('unknown');
    $this->run->delete();
    expect(($this->check)())->toBe('unknown');
})->with([
    [['databases' => null]], [['databases' => []]], [['databases' => ['example'], 'total_bytes' => 0]],
    [['databases' => ['example'], 'finished_at' => null]],
    [['databases' => ['example'], 'finished_at' => '2026-12-23 08:00:00']],
    [['databases' => ['example'], 'finished_at' => '2026-12-23 05:00:00']],
    [['databases' => ['example'], 'trigger' => 'manual']],
]);

it('returns unknown after retention expiry or a missed scheduled slot', function () {
    BackupArtifact::factory()->create(['backup_run_id' => $this->run->id, 'database' => $this->target]);
    $this->run->forceFill(['started_at' => now()->subDays(2), 'created_at' => now()->subDays(2)])->save();
    expect(($this->check)())->toBe('unknown');
    $this->plan->update(['cron' => '0 2 1 * *', 'retention_days' => 1]);
    expect(($this->check)())->toBe('unknown');
});
