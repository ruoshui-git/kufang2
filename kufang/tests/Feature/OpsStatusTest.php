<?php

namespace Tests\Feature;

use App\Domain\Ops\OpsStatus;
use Illuminate\Support\Facades\DB;
use Tests\Feature\M2Blackbox\Fixture;
use Tests\Feature\M4Reports\ProjectionTestCase;

final class OpsStatusTest extends ProjectionTestCase
{
    public function test_keeps_liveness_independent_and_exposes_only_a_readiness_verdict(): void
    {
        $this->getJson('/ready')->assertOk()->assertExactJson(['data' => ['ready' => true]])
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->get('/up')->assertOk();

        $marker = tempnam(sys_get_temp_dir(), 'kufang-restore-');
        config(['ops.restore_marker_file' => $marker]);
        try {
            $this->getJson('/ready')->assertStatus(503)->assertExactJson(['error' => ['code' => 'RETRYABLE', 'field' => null]]);
            $this->get('/up')->assertOk();
        } finally {
            unlink($marker);
        }

        $fixture = fixtureDb();
        $fixture->exec("INSERT INTO public.migrations (migration, batch) VALUES ('synthetic_unexpected_migration', 99)");
        try {
            $this->getJson('/ready')->assertStatus(503)->assertExactJson(['error' => ['code' => 'RETRYABLE', 'field' => null]]);
        } finally {
            $fixture->exec("DELETE FROM public.migrations WHERE migration = 'synthetic_unexpected_migration'");
        }
        try {
            config(['database.connections.ops.port' => 1]);
            DB::purge('ops');
            $this->getJson('/ready')->assertStatus(503)->assertExactJson(['error' => ['code' => 'RETRYABLE', 'field' => null]]);
            $this->get('/up')->assertOk();
        } finally {
            DB::purge('ops');
        }
    }

    public function test_readiness_removes_only_stale_regular_probe_files(): void
    {
        $prefix = '/var/lib/kufang/private/.ready-'.bin2hex(random_bytes(15));
        $stale = $prefix.'00';
        $fresh = $prefix.'01';
        $link = $prefix.'02';
        $unrelated = $prefix.'-unrelated';
        try {
            touch($stale, time() - 61);
            touch($fresh);
            touch($unrelated, time() - 120);
            symlink($unrelated, $link);
            $this->getJson('/ready')->assertOk();
            clearstatcache();
            expect(file_exists($stale))->toBeFalse()
                ->and(is_file($fresh))->toBeTrue()
                ->and(is_file($unrelated))->toBeTrue()
                ->and(is_link($link))->toBeTrue();
        } finally {
            foreach ([$stale, $fresh, $link, $unrelated] as $path) {
                @unlink($path);
            }
        }
    }

    public function test_serves_the_same_aggregate_status_through_operator_json_and_the_authenticated_internal_listener(): void
    {
        $dir = sys_get_temp_dir().'/kufang-ops-'.bin2hex(random_bytes(8));
        mkdir($dir, 0700);
        $key = bin2hex(random_bytes(32));
        file_put_contents($dir.'/key', $key."\n");
        $now = gmdate(DATE_ATOM, time() - 3);
        $backup = array_fill_keys([
            'lastFullAt', 'lastDifferentialAt', 'lastSuccessfulBackupAt', 'walVerifiedAt', 'mediaVerifiedAt',
            'combinedAt', 'oldestRecoverableAt', 'lastDrillAt',
        ], $now);
        $backup['state'] = 'verified';
        file_put_contents($dir.'/status', json_encode($backup + ['path' => 'synthetic private path'], JSON_THROW_ON_ERROR));

        config([
            'ops.release' => 'synthetic-m6', 'ops.token_file' => $dir.'/key', 'ops.backup_status_file' => $dir.'/status',
        ]);
        try {
            $path = '/api/v1/ops/status';
            $this->withServerVariables(['SERVER_PORT' => '8320', 'REMOTE_ADDR' => '127.0.0.1'])
                ->withToken($key)->getJson($path)->assertNotFound()->assertExactJson(['error' => ['code' => 'NOT_FOUND', 'field' => null]]);
            $path = 'http://127.0.0.1:8321'.$path;
            $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);
            $this->withoutToken()->getJson($path)->assertUnauthorized();
            $this->withToken('synthetic-intake-token')->getJson($path)->assertUnauthorized();
            $this->withToken($key)->getJson($path)->assertOk()->assertJsonPath('ready', true)
                ->assertJsonPath('release', 'synthetic-m6')->assertJsonPath('backup', $backup)
                ->assertJsonMissingPath('backup.path');
            $status = OpsStatus::snapshot();
            expect($status['backup'])->toBe($backup)
                ->and($status['alerts'])->not->toContain('BACKUP_UNHEALTHY', 'WAL_STALE');
            $this->artisan('kufang:ops-status', ['--json' => true])
                ->expectsOutputToContain('"release":"synthetic-m6"')->assertSuccessful();

            file_put_contents($dir.'/status', json_encode([
                'state' => 'failed', 'walVerifiedAt' => gmdate(DATE_ATOM, time() - 901), 'mediaVerifiedAt' => 'invalid',
            ], JSON_THROW_ON_ERROR));
            $failed = OpsStatus::snapshot();
            expect($failed['backup']['state'])->toBe('failed')
                ->and($failed['backup']['mediaVerifiedAt'])->toBeNull()
                ->and($failed['alerts'])->toContain('BACKUP_UNHEALTHY', 'WAL_STALE', 'MEDIA_STALE', 'COMBINED_STALE');
            unlink($dir.'/status');
            expect(OpsStatus::snapshot()['backup']['state'])->toBe('unknown');
        } finally {
            @unlink($dir.'/status');
            unlink($dir.'/key');
            rmdir($dir);
        }
    }

    public function test_operator_json_uses_the_web_storage_verdict(): void
    {
        config(['database.connections.pgsql.username' => 'kufang_operator', 'ops.web_storage_ready' => '1']);
        $this->artisan('kufang:ops-status', ['--json' => true])
            ->expectsOutputToContain('"storage":{"ready":true}')
            ->doesntExpectOutputToContain('"NOT_READY"')
            ->assertSuccessful();

        config(['ops.web_storage_ready' => '0']);
        $this->artisan('kufang:ops-status', ['--json' => true])
            ->expectsOutputToContain('"storage":{"ready":false}')
            ->expectsOutputToContain('"NOT_READY"')
            ->assertSuccessful();
    }

    public function test_cli_ignores_the_web_storage_verdict_outside_the_operator_service(): void
    {
        config(['database.connections.pgsql.username' => 'kufang_runtime', 'ops.web_storage_ready' => '0']);
        $this->artisan('kufang:ops-status', ['--json' => true])
            ->expectsOutputToContain('"storage":{"ready":true}')
            ->doesntExpectOutputToContain('"NOT_READY"')
            ->assertSuccessful();
    }

    public function test_http_status_and_readiness_use_the_live_storage_probe(): void
    {
        $tokenFile = tempnam(sys_get_temp_dir(), 'kufang-ops-token-');
        $token = bin2hex(random_bytes(32));
        file_put_contents($tokenFile, $token."\n");
        config([
            'database.connections.pgsql.username' => 'kufang_operator',
            'ops.web_storage_ready' => '0',
            'ops.token_file' => $tokenFile,
        ]);
        try {
            $this->getJson('/ready')->assertOk()->assertExactJson(['data' => ['ready' => true]]);
            $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])->withToken($token)
                ->getJson('http://127.0.0.1:8321/api/v1/ops/status')->assertOk()
                ->assertJsonPath('storage.ready', true)->assertJsonPath('ready', true);
        } finally {
            unlink($tokenFile);
        }
    }

    public function test_measures_eligible_queue_lag_and_expired_leases_separately_from_future_work(): void
    {
        $fixture = new Fixture;
        $fixture->reset();
        $actor = uid(Fixture::ADMIN);
        $fixture->sql(<<<'SQL'
            INSERT INTO kufang.outbox (topic, schema_version, effect_key, actor_id, payload, state, run_after)
            VALUES
                ('synthetic-ops', 1, 'ready', ?, '{}', 'ready', now() - interval '3 min'),
                ('synthetic-ops', 1, 'future', ?, '{}', 'ready', now() + interval '60 min'),
                ('synthetic-ops', 1, 'leased', ?, '{}', 'ready', now() - interval '20 min'),
                ('synthetic-ops', 1, 'expired', ?, '{}', 'ready', now() - interval '20 min'),
                ('synthetic-ops', 1, 'failed', ?, '{}', 'ready', now() - interval '5 min')
            SQL, array_fill(0, 5, $actor));
        $fixture->sql(<<<'SQL'
            UPDATE kufang.outbox SET state = 'leased', lease_token = gen_random_uuid(),
                lease_until = now() + CASE effect_key WHEN 'leased' THEN interval '1 min' ELSE interval '-2 min' END
            WHERE topic = 'synthetic-ops' AND effect_key IN ('leased', 'expired', 'failed')
            SQL);
        $fixture->sql("UPDATE kufang.outbox SET state = 'failed', error_code = 'LIMIT', lease_token = NULL, lease_until = NULL WHERE effect_key = 'failed' AND topic = 'synthetic-ops'");
        $status = OpsStatus::snapshot();
        expect($status['queue'])->toMatchArray(['ready' => 1, 'leased' => 2, 'failed' => 1, 'expiredLeases' => 1])
            ->and($status['queue']['oldestEligibleAgeSeconds'])->toBeGreaterThanOrEqual(180)->toBeLessThan(190)
            ->and($status['alerts'])->toContain('QUEUE_LAG_OR_UNKNOWN', 'QUEUE_FAILURES_PRESENT');
    }
}
