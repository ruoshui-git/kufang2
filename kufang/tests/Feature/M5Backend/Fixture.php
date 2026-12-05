<?php

namespace Tests\Feature\M5Backend;

use PDO;
use Symfony\Component\Process\Process;

final class Fixture
{
    public const ACTOR = 50;

    public const ROOM = 501;

    public const SECOND = 502;

    public const ITEM = 503;

    public const CLOCK = '2026-10-15T16:00:00.000000Z';

    public const SOURCE = '2026-10-14T15:00:00.000000Z';

    public readonly PDO $db;

    private readonly string $network;

    /** @var array{id:string,token:string,expiresAt:string} */
    public array $token;

    public function __construct()
    {
        $this->db = \fixtureDb();
        \expect($this->db->query("SELECT to_regnamespace('kufang_disposable')::text")->fetchColumn())->toBe('kufang_disposable');
        $this->db->exec('TRUNCATE scan_identifier, scan_reservation, deleted_identity, retained_reference');
        $this->db->exec('TRUNCATE account, place, unit, item, category, blob, event, holding, audit, outbox RESTART IDENTITY CASCADE');
        $this->network = '198.19.'.random_int(1, 254);
        $this->run("INSERT INTO account (id,login,password_hash) VALUES (?, 'synthetic-m5', 'unused')", [\uid(self::ACTOR)]);
        [$cookie, $csrf] = \tokens(self::ACTOR);
        $this->run("INSERT INTO auth_session VALUES (?,?,1,?,'2027-01-01Z')",
            [hash('sha256', $cookie), \uid(self::ACTOR), hash('sha256', $csrf)]);
        foreach (['read', 'catalog_read', 'catalog_write', 'commission', 'attach', 'manage_places', 'manage_grants'] as $grant) {
            $this->run("INSERT INTO capability (account_id,name,mode) VALUES (?,?,'direct')", [\uid(self::ACTOR), $grant]);
        }
        $this->run("INSERT INTO place (id,kind,code,label,storable) VALUES (?,'temple','DEMO','Synthetic temple',false)", [\uid(500)]);
        foreach ([self::ROOM, self::SECOND] as $room) {
            $this->run("INSERT INTO place (id,room_id,parent_id,kind,code,label,storable,phase)
                VALUES (?,?,?,'room',?,'Synthetic room',true,'commissioning')", [\uid($room), \uid($room), \uid(500), 'R'.$room]);
        }
        $this->db->exec("INSERT INTO unit (code,label,quantity_scale) VALUES ('m5ea','Synthetic each',0)");
        $this->run("INSERT INTO item (id,name,base_unit,tracking) VALUES (?,'Synthetic item','m5ea','none')", [\uid(self::ITEM)]);
        $this->run("INSERT INTO item_code (item_id,code,canonical) VALUES (?,'SYNTHETIC-ITEM',true)", [\uid(self::ITEM)]);
        $this->token = $this->issue();
    }

    /** @return array{id:string,token:string,expiresAt:string} */
    public function issue(?string $expiry = null): array
    {
        $params = ['--account', \uid(self::ACTOR)];
        if ($expiry !== null) {
            $params = [...$params, '--expires-at', $expiry];
        }
        $process = $this->operator('intake-token-create', $params);
        \expect($process->getExitCode())->toBe(0, $process->getErrorOutput());

        return json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @param list<string> $params */
    public function operator(string $command, array $params): Process
    {
        $process = $this->operatorProcess($command, $params);
        $process->run();

        return $process;
    }

    /**
     * @param  list<string>  $params
     * @param  array<string,string>  $environment
     */
    public function operatorProcess(string $command, array $params, array $environment = []): Process
    {
        return new Process([PHP_BINARY, 'artisan', 'kufang:'.$command, ...$params,
            '--reason', 'Synthetic fixture', '--no-ansi', '--no-interaction'], env: $environment + [
                'DB_USERNAME' => 'kufang_operator', 'DB_PASSWORD' => (string) getenv('KUFANG_TEST_OPERATOR_DB_PASSWORD'),
            ]);
    }

    /** @param list<int|string|null> $params */
    public function run(string $sql, array $params = []): \PDOStatement
    {
        $statement = $this->db->prepare($sql);
        $statement->execute($params);

        return $statement;
    }

    /**
     * @param  array<string, mixed>|string|null  $body
     * @param  array<string,string>  $headers
     * @return array{int,array<string,mixed>,list<string>}
     */
    public function send(string $path, array|string|null $body = null, array $headers = [], ?int $key = null): array
    {
        return \send($body === null ? 'GET' : 'POST', '/intake'.$path, $body, self::ACTOR,
            $headers + ['Cookie' => '', 'X-CSRF-Token' => '', 'Authorization' => 'Bearer '.$this->token['token'],
                'X-P3A-Source-IP' => $this->network.'.12'] + ($key === null ? [] : ['Idempotency-Key' => \uid($key)]));
    }

    /**
     * @param  array<string,mixed>  $plan
     * @return array<string,mixed>
     */
    public function approve(array $plan): array
    {
        $preview = \data($this->send('/preview', $plan), 200);

        return ['plan' => $plan, 'approval' => ['reviewDigest' => $preview['reviewDigest'], 'approvedAt' => self::CLOCK,
            'reference' => 'Synthetic approval', 'artifactDigest' => str_repeat('b', 64)]];
    }

    /** @return array<string,mixed> */
    public static function plan(int $id = 520): array
    {
        return ['schemaVersion' => 1, 'planId' => \uid($id), 'version' => 1, 'mode' => 'commissioning',
            'source' => ['system' => 'kufang-uploads', 'batchRef' => 'synthetic-'.$id, 'partRef' => null, 'approvedBatchAt' => self::SOURCE,
                'packageDigest' => str_repeat('a', 64), 'batchDigest' => str_repeat('c', 64)],
            'catalog' => [], 'rooms' => [], 'collections' => [], 'observations' => [], 'skips' => [],
            'evidence' => [], 'evidenceLinks' => [], 'media' => []];
    }

    /** @return array<string,mixed> */
    public static function change(int $id = self::ITEM, string $operation = 'verify', ?int $expected = 1, ?object $values = null): array
    {
        return ['changeId' => \uid($id + 100), 'entity' => 'item', 'id' => \uid($id),
            'operation' => $operation, 'expected' => $expected, 'values' => $values ?? (object) []];
    }

    /**
     * @param  list<array<string,mixed>>  $targets
     * @return array<string,mixed>
     */
    public static function room(int $id = self::ROOM, array $targets = [], int $revision = 0, ?string $previous = null, string $action = 'replace'): array
    {
        return ['roomId' => \uid($id), 'expectedRevision' => $revision, 'previousOpeningEventId' => $previous,
            'targets' => $targets, 'action' => $action];
    }

    /** @return array<string,mixed> */
    public static function row(int $room = self::ROOM, string $qty = '2'): array
    {
        return ['key' => ['placeId' => \uid($room), 'itemId' => \uid(self::ITEM), 'unitId' => null, 'lotId' => null,
            'condition' => 'fit'], 'qty' => $qty];
    }

    /** @return array<string,mixed> */
    public static function basis(): array
    {
        return ['roomIds' => [], 'catalog' => [], 'observationIds' => [], 'collectionIds' => [], 'covers' => []];
    }

    /** @param array<string,mixed> $plan */
    public static function status(array $plan): string
    {
        return '/plans/'.$plan['planId'].'/versions/'.$plan['version'];
    }

    public function stage(string $bytes, string $type): string
    {
        $digest = hash('sha256', $bytes);
        \data($this->send('/evidence', $bytes, ['Content-Type' => $type, 'X-Content-Sha256' => $digest]));

        return $digest;
    }

    public static function png(int $width = 1, int $height = 1): string
    {
        $image = imagecreatetruecolor($width, $height);
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    /** @return list<int> */
    public function effects(): array
    {
        return array_map(fn ($name) => (int) $this->db->query('SELECT count(*) FROM '.$name)->fetchColumn(),
            ['event', 'stock_delta', 'request_receipt', 'audit', 'intake_plan_version', 'intake_observation_revision', 'attachment', 'outbox']);
    }
}
