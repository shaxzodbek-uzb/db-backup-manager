<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Backup\BiBackupRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Throwable;

/** One read-only scope. Neither database identifiers nor storage details cross the wire. */
final class BiBackupPresenceController
{
    private const PATH = '/api/internal/bi/backup-presence';

    public function __invoke(Request $request): JsonResponse
    {
        if ($request->getRealMethod() !== 'GET' || $request->getMethod() !== 'GET'
            || $request->getRequestUri() !== self::PATH || $request->query->count()
            || $request->headers->get('Content-Length', '0') !== '0'
            || $request->headers->has('Transfer-Encoding') || $request->headers->has('X-Method-Override')
            || $request->headers->has('X-HTTP-Method')
            || $request->getContent() !== '' || $request->request->count() || $request->files->count()
            || $request->headers->has('X-HTTP-Method-Override')) {
            return $this->answer('unknown', 400);
        }

        try {
            $config = config('bi_backup_presence');
            $key = $this->authenticate($request, $config);
            if ($key === null) {
                return $this->answer('unknown', 403);
            }

            $nonce = $request->header('X-BI-Nonce');
            if (! Cache::add('bi-presence:'.hash('sha256', $nonce), true, 125)) {
                return $this->answer('unknown', 403);
            }

            $database = $config['database'] ?? null;
            $connection = $config['connection_id'] ?? null;
            $plan = $config['plan_id'] ?? null;
            if (! is_string($database) || str_starts_with($database, 'blaze_bi_tenant_test_')
                || ! preg_match('/\Ablaze_bi(?:_tenant_[a-z0-9][a-z0-9_-]{0,45})?\z/', $database)
                || ! $this->positiveId($connection) || ! $this->positiveId($plan)) {
                return $this->answer('unknown');
            }

            $status = app(BiBackupRegistry::class)->check((int) $connection, (int) $plan, $database);
            if (! in_array($status, ['present', 'absent'], true)) {
                return $this->answer('unknown');
            }

            return $this->answer($status)->header(
                'X-BI-Proof', hash_hmac('sha256', "blaze.bi-backup.result.v1\n{$nonce}\n{$status}", $key),
            );
        } catch (Throwable) {
            return $this->answer('unknown');
        }
    }

    private function positiveId(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[1-9][0-9]{0,18}\z/', $value) && (string) (int) $value === $value;
    }

    /** Reject malformed, mismatched and expired requests before accessing cache or registry. */
    private function authenticate(Request $request, array $config): ?string
    {
        $fields = [];
        foreach (['Organization', 'Binding', 'Key-Id', 'Timestamp', 'Nonce', 'Signature'] as $name) {
            $values = $request->headers->all('X-BI-'.$name);
            if (count($values) !== 1 || ! is_string($values[0])) {
                return null;
            }
            $fields[] = $values[0];
        }

        [$org, $binding, $id, $time, $nonce, $signature] = $fields;
        if (! $this->positiveId($org) || $org !== ($config['organization_id'] ?? null)
            || ! preg_match('/\A[a-f0-9]{32}\z/', $binding) || $binding !== ($config['binding'] ?? null)
            || ! preg_match('/\A[a-zA-Z0-9_-]{1,32}\z/', $id)
            || ! preg_match('/\A[0-9]{10}\z/', $time) || abs(now()->timestamp - (int) $time) > 60
            || ! preg_match('/\A[a-f0-9]{32}\z/', $nonce)
            || ! preg_match('/\A[a-f0-9]{64}\z/', $signature)) {
            return null;
        }

        $secret = $config['key'] ?? null;
        $current = $config['key_id'] ?? null;
        if (! is_string($secret) || ! preg_match('/\A[a-f0-9]{64}\z/', $secret)
            || ! is_string($current) || ! preg_match('/\A[a-zA-Z0-9_-]{1,32}\z/', $current)) {
            return null;
        }
        if ($id !== $current) {
            $until = $config['previous_until'] ?? null;
            $secret = $config['previous_key'] ?? null;
            if ($id !== ($config['previous_key_id'] ?? null) || ! is_string($until)
                || ! preg_match('/\A[0-9]{10}\z/', $until) || (int) $until <= now()->timestamp
                || ! is_string($secret) || ! preg_match('/\A[a-f0-9]{64}\z/', $secret)) {
                return null;
            }
        }

        $key = hex2bin($secret);
        $message = implode("\n", ['blaze.bi-backup.v1', 'GET', self::PATH, $org, $binding, $id, $time, $nonce]);

        return hash_equals(hash_hmac('sha256', $message, $key), $signature) ? $key : null;
    }

    private function answer(string $status, int $code = 200): JsonResponse
    {
        return response()->json(['status' => $status], $code, ['Cache-Control' => 'no-store, private']);
    }
}
