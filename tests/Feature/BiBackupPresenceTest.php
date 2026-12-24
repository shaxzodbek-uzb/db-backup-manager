<?php

use App\Models\BackupArtifact;
use App\Models\BackupPlan;
use App\Models\BackupRun;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->probePath = '/api/internal/bi/backup-presence';
    $this->probeConfig = [
        'organization_id' => '83', 'connection_id' => '9', 'plan_id' => '17',
        'binding' => bin2hex(random_bytes(16)), 'database' => 'blaze_bi_tenant_example',
        'key_id' => 'test-v2', 'key' => bin2hex(random_bytes(32)),
    ];
    config(['bi_backup_presence' => $this->probeConfig]);
    $this->signPresence = function (array $replace = [], ?string $key = null): array {
        $headers = array_replace([
            'X-BI-Organization' => '83',
            'X-BI-Binding' => $this->probeConfig['binding'],
            'X-BI-Key-Id' => 'test-v2',
            'X-BI-Timestamp' => (string) now()->timestamp,
            'X-BI-Nonce' => bin2hex(random_bytes(16)),
        ], $replace);
        $message = implode("\n", ['blaze.bi-backup.v1', 'GET', $this->probePath, ...array_values($headers)]);
        $headers['X-BI-Signature'] = hash_hmac('sha256', $message, hex2bin($key ?? $this->probeConfig['key']));

        return $headers;
    };
});

it('rejects unauthenticated or misbound requests before registry access', function (string $variant): void {
    $headers = match ($variant) {
        'empty' => [],
        'wrong org' => ($this->signPresence)(['X-BI-Organization' => '84']),
        'wrong binding' => ($this->signPresence)(['X-BI-Binding' => bin2hex(random_bytes(16))]),
        'wrong key id' => ($this->signPresence)(['X-BI-Key-Id' => 'unrecognized']),
        'wrong secret' => ($this->signPresence)([], bin2hex(random_bytes(32))),
        'stale' => ($this->signPresence)(['X-BI-Timestamp' => (string) (now()->timestamp - 61)]),
        'future' => ($this->signPresence)(['X-BI-Timestamp' => (string) (now()->timestamp + 61)]),
        'empty config' => ($this->signPresence)(),
    };
    if ($variant === 'empty config') {
        config(['bi_backup_presence' => []]);
    }
    DB::enableQueryLog();
    $this->get($this->probePath, $headers)->assertForbidden()->assertExactJson(['status' => 'unknown']);
    expect(DB::getQueryLog())->toBeEmpty();
})->with(['empty', 'wrong org', 'wrong binding', 'wrong secret', 'wrong key id', 'stale', 'future', 'empty config']);

it('prevents overrides by query, body or method', function (): void {
    DB::enableQueryLog();
    $this->get($this->probePath.'?tenant=another', ($this->signPresence)())->assertStatus(400);
    $this->json('GET', $this->probePath, ['connection' => 1], ($this->signPresence)())->assertStatus(400);
    $this->postJson($this->probePath, [], ($this->signPresence)())->assertStatus(405);
    $this->get($this->probePath, ($this->signPresence)() + ['X-HTTP-Method-Override' => 'GET'])->assertStatus(400);
    expect(DB::getQueryLog())->toBeEmpty();
});

it('reports unknown without a lookup on incomplete or unsafe server-side scope', function (string $field, mixed $value): void {
    config(['bi_backup_presence.'.$field => $value]);
    DB::enableQueryLog();
    $this->get($this->probePath, ($this->signPresence)())
        ->assertOk()->assertExactJson(['status' => 'unknown']);
    expect(DB::getQueryLog())->toBeEmpty();
})->with([
    ['database', 'blaze_bi_tenant_test_sandbox'], ['database', 'another'], ['database', 'blaze_bi_tenant_%'], ['database', 'blaze_bi_tenant_'],
    ['database', null], ['plan_id', null], ['connection_id', '0'], ['connection_id', '9x'],
]);

it('rejects replay and accepts the previous key only during the configured overlap', function (): void {
    $old = bin2hex(random_bytes(32));
    config([
        'bi_backup_presence.previous_key' => $old, 'bi_backup_presence.previous_key_id' => 'previous',
        'bi_backup_presence.previous_until' => (string) (now()->timestamp + 30),
    ]);
    $headers = ($this->signPresence)(['X-BI-Key-Id' => 'previous'], $old);
    $this->get($this->probePath, $headers)->assertOk()->assertExactJson(['status' => 'unknown']);
    $this->get($this->probePath, $headers)->assertForbidden()->assertExactJson(['status' => 'unknown']);
    $this->travel(31)->seconds();
    $this->get($this->probePath, ($this->signPresence)(['X-BI-Key-Id' => 'previous'], $old))->assertForbidden();
    $this->get($this->probePath, ($this->signPresence)())->assertOk()->assertExactJson(['status' => 'unknown']);
});

it('signs only the tri-state registry decision for the exact configured database', function (string $decision): void {
    $this->travelTo(now()->parse('2026-12-23 07:00:00 UTC'));
    config(['backup.health.grace_hours' => 3]);
    $plan = BackupPlan::factory()->create();
    $database = $this->probeConfig['database'];
    config([
        'bi_backup_presence.connection_id' => (string) $plan->connection_id,
        'bi_backup_presence.plan_id' => (string) $plan->id,
    ]);
    $target = $decision === 'absent' ? 'unrelated' : $database;
    $run = BackupRun::factory()->create([
        'connection_id' => $plan->connection_id, 'backup_plan_id' => $plan->id,
        'trigger' => 'scheduled', 'databases' => [$target],
        'started_at' => now()->subHour(), 'created_at' => now()->subHour(),
        'finished_at' => now()->subMinutes(55),
    ]);
    BackupArtifact::factory()->create([
        'backup_run_id' => $run->id, 'database' => $target,
    ]);
    $headers = ($this->signPresence)();
    $nonce = $headers['X-BI-Nonce'];
    $proof = hash_hmac('sha256', "blaze.bi-backup.result.v1\n{$nonce}\n{$decision}", hex2bin($this->probeConfig['key']));
    $this->get($this->probePath, $headers)
        ->assertOk()->assertExactJson(['status' => $decision])
        ->assertHeader('X-BI-Proof', $proof)
        ->assertHeader('Cache-Control', 'no-store, private');
})->with(['present', 'absent']);
