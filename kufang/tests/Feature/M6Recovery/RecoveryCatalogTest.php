<?php

namespace Tests\Feature\M6Recovery;

use PDOException;
use Tests\Feature\M2Blackbox\Fixture;

test('RN-STG-09 backfills legacy recovery roots across gaps and drops the old table', function (): void {
    $fixture = new Fixture;
    $fixture->db->beginTransaction();
    try {
        $fixture->clearRecoveryCatalog();
        $fixture->db->exec(<<<'SQL'
            DROP TABLE m6_recovery_root_span;
            CREATE TABLE m6_recovery_root (
                point_id uuid REFERENCES m6_recovery_point,
                digest sha256 NOT NULL,
                PRIMARY KEY (point_id, digest)
            );
            CREATE INDEX m6_recovery_root_digest ON m6_recovery_root (digest);
            INSERT INTO m6_recovery_point (id, cutoff_at, before_snapshot, repository_id, base_label, manifest_digest, manifest_bytes)
            SELECT md5(n::text)::uuid, TIMESTAMPTZ '2026-11-01Z' + n * interval '1 day', pg_current_snapshot(),
                md5('repository')::uuid, '20261101-000000F', repeat('0', 64), 100
            FROM generate_series(0, 3) n;
            INSERT INTO m6_recovery_root (point_id, digest)
            VALUES (md5('0')::uuid, repeat('a', 64)), (md5('3')::uuid, repeat('a', 64)),
                   (md5('0')::uuid, repeat('b', 64)), (md5('2')::uuid, repeat('b', 64)),
                   (md5('1')::uuid, repeat('c', 64));
            SQL);

        $migration = file_get_contents(__DIR__.'/../../../database/migrations/sql/000018_m6_recovery_root_spans.sql');
        $publisher = fixtureDb();
        $publisher->beginTransaction();
        try {
            $publisher->exec("SELECT pg_advisory_xact_lock(hashtextextended('recovery:admission', 0))");
            $fixture->db->exec("SAVEPOINT before_backfill; SET LOCAL lock_timeout = '100ms'");
            expect(fn () => $fixture->db->exec($migration))->toThrow(PDOException::class, 'SQLSTATE[55P03]');
            $fixture->db->exec('ROLLBACK TO SAVEPOINT before_backfill');
        } finally {
            $publisher->rollBack();
        }

        $fixture->db->exec($migration);

        expect($fixture->sql(<<<'SQL'
            SELECT left(digest, 1) AS digest, from_cutoff::date::text AS "from", until_cutoff::date::text AS "until"
            FROM m6_recovery_root_span ORDER BY digest
            SQL))->toBe([
            ['digest' => 'a', 'from' => '2026-11-01', 'until' => null],
            ['digest' => 'b', 'from' => '2026-11-01', 'until' => '2026-11-03'],
            ['digest' => 'c', 'from' => '2026-11-02', 'until' => '2026-11-02'],
        ])->and($fixture->sql("SELECT to_regclass('m6_recovery_root') IS NULL AS dropped")[0]['dropped'])->toBeTrue()
            ->and($fixture->sql("SELECT has_table_privilege('kufang_backup', 'm6_recovery_root_span', 'SELECT') AS readable")[0]['readable'])->toBeTrue()
            ->and($fixture->sql("SELECT has_function_privilege('kufang_worker', 'm6_can_reclaim(sha256[], timestamptz)', 'EXECUTE') AS callable")[0]['callable'])->toBeTrue();
    } finally {
        $fixture->db->rollBack();
    }
});
