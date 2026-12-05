<?php

namespace Tests\Feature\M5Blackbox;

use PDO;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\Feature\M2Blackbox\Fixture as NativeFixture;

use function Tests\Feature\M2Blackbox\ok;
use function Tests\Feature\M2Blackbox\request;

require_once __DIR__.'/../M2Blackbox/Requests.php';
require_once __DIR__.'/Http.php';

final class Intake
{
    public const ROOM = NativeFixture::COMMISSIONING;

    public const SECOND = 251;

    public const OMITTED = 252;

    public const SHELF = 253;

    public const OTHER_SHELF = 254;

    public const LIVE = NativeFixture::ROOM;

    public const OTHER_LIVE = NativeFixture::OTHER_ROOM;

    public const ITEM = NativeFixture::PLAIN;

    public const LOT_ITEM = NativeFixture::LOT;

    public const SERIAL_ITEM = NativeFixture::SERIAL;

    public const ADMIN = NativeFixture::ADMIN;

    public const OPERATOR = NativeFixture::OTHER_ADMIN;

    public const LIMITED = NativeFixture::WEST;

    public const CLOCK = NativeFixture::NOW;

    public const LATER = NativeFixture::LATER;

    public const SOURCE_TIME = NativeFixture::EARLIER;

    public readonly NativeFixture $native;

    public readonly PDO $db;

    private static int $fixtureNumber = 0;

    private readonly string $sourceIp;

    /** @var array<int, array{id:string,credential:string}> */
    private array $tokens = [];

    public function __construct()
    {
        $this->native = new NativeFixture;
        $this->native->reset();
        $this->db = $this->native->db;
        $this->sourceIp = '198.18.'.(++self::$fixtureNumber % 256).'.10';
        $this->native->place(self::SECOND, NativeFixture::EAST_TEMPLE, 'room', live: false);
        $this->native->place(self::OMITTED, NativeFixture::WEST_TEMPLE, 'room', live: false);
        $this->native->place(self::SHELF, self::ROOM, 'shelf', self::ROOM);
        $this->native->place(self::OTHER_SHELF, self::ROOM, 'shelf', self::ROOM);
        foreach ([self::ADMIN, self::OPERATOR] as $actor) {
            $this->native->grant($actor, ['commission', 'attach', 'manage_places']);
        }
    }

    /**
     * @param  list<int|string|null>  $params
     * @return list<array<string, mixed>>
     */
    public function sql(string $sql, array $params = []): array
    {
        return $this->native->sql($sql, $params);
    }

    /** @param list<string> $arguments */
    public function operator(string $command, array $arguments): string
    {
        $process = new Process([PHP_BINARY, 'artisan', 'kufang:'.$command, ...$arguments,
            '--reason', 'Synthetic M5 acceptance fixture', '--no-ansi', '--no-interaction'], env: [
                'DB_USERNAME' => 'kufang_operator',
                'DB_PASSWORD' => (string) getenv('KUFANG_TEST_OPERATOR_DB_PASSWORD'),
            ]);
        $exit = $process->run();
        if ($exit !== 0) {
            throw new RuntimeException("Fixture operator command $command failed (exit $exit).");
        }

        return $process->getOutput();
    }

    /** @return array{id:string,credential:string} */
    public function token(int $actor = self::ADMIN, bool $rotate = false): array
    {
        if (! $rotate && isset($this->tokens[$actor])) {
            return $this->tokens[$actor];
        }

        $output = $this->operator('intake-token-create', ['--account', \uid($actor)]);
        // The contract specifies the returned values, while allowing human-readable or JSON output.
        preg_match_all('/(?<![A-Za-z0-9_-])[A-Za-z0-9_-]{43}(?![A-Za-z0-9_-])/', $output, $credentials);
        preg_match_all('/\b[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\b/i', $output, $ids);
        $publicIds = array_values(array_diff($ids[0], [\uid($actor)]));
        if (count($credentials[0]) !== 1 || count($publicIds) !== 1) {
            throw new RuntimeException('The operator command did not return one intake credential and public UUID.');
        }

        return $this->tokens[$actor] = ['id' => $publicIds[0], 'credential' => $credentials[0][0]];
    }

    /**
     * Bearer requests carry no session cookie.
     *
     * @param  array<string,mixed>|string|null  $body
     * @param  array<string,string>  $headers
     * @return array{string,string,?string,array<string,string>}
     */
    public function spec(string $method, string $path, array|string|null $body = null, ?int $key = null,
        int $actor = self::ADMIN, array $headers = []): array
    {
        $headers += ['Authorization' => 'Bearer '.$this->token($actor)['credential'],
            'X-P3A-Source-IP' => $this->sourceIp];
        if ($key !== null) {
            $headers += ['Idempotency-Key' => \uid($key)];
        }
        $bytes = is_array($body) ? json_encode((object) $body, JSON_THROW_ON_ERROR) : $body;

        return [$method, '/api/v1/intake'.$path, $bytes, $headers];
    }

    /**
     * @param  array<string,mixed>|string|null  $body
     * @param  array<string,string>  $headers
     * @return array{int,array<string,mixed>,array<string,string>}
     */
    public function call(string $method, string $path, array|string|null $body = null, ?int $key = null,
        int $actor = self::ADMIN, array $headers = []): array
    {
        return Http::send($this->spec($method, $path, $body, $key, $actor, $headers));
    }

    /**
     * @param  array<string,mixed>  $body
     * @param  array<string,string>  $headers
     */
    public function denied(string $path, array $body, int $key, int $status, string $code, ?string $field = null,
        int $actor = self::ADMIN, array $headers = []): void
    {
        $spec = $this->spec('POST', $path, $body, $key, $actor, $headers);
        $before = $this->snapshot();
        reject(Http::send($spec), $status, $code, $field);
        \expect($this->snapshot())->toBe($before);
    }

    /**
     * @param  array<string,mixed>  $plan
     * @param  array<string,string>  $headers
     * @return array<string,mixed>
     */
    public function preview(array $plan, int $actor = self::ADMIN, array $headers = []): array
    {
        $spec = $this->spec('POST', '/preview', $plan, actor: $actor, headers: $headers);
        $before = $this->snapshot();
        $preview = accept(Http::send($spec), 200);
        \expect($this->snapshot())->toBe($before);

        return $preview;
    }

    /**
     * @param  array<string,mixed>  $plan
     * @param  array<string,string>  $headers
     * @return array<string,mixed>
     */
    public function approved(array $plan, int $actor = self::ADMIN, array $headers = []): array
    {
        return attested($plan, $this->preview($plan, $actor, $headers)['reviewDigest']);
    }

    /**
     * @param  list<int>  $roomIds
     * @param  list<array<string,mixed>>  $catalog
     * @param  array<string,string>  $headers
     * @return array<string,mixed>
     */
    public function basis(array $roomIds, array $catalog = [], int $actor = self::ADMIN, array $headers = []): array
    {
        $spec = $this->spec('POST', '/basis', ['roomIds' => array_map(\uid(...), $roomIds),
            'catalog' => $catalog, 'observationIds' => [], 'collectionIds' => [], 'covers' => []],
            actor: $actor, headers: $headers);
        $before = $this->snapshot();
        $basis = accept(Http::send($spec), 200);
        \expect($this->snapshot())->toBe($before);

        return $basis;
    }

    /**
     * @param  array<string,mixed>  $room
     * @param  array<string,string>  $headers
     * @return array<string,mixed>
     */
    public function nativeOpening(array $room, int $actor = self::ADMIN, array $headers = []): array
    {
        return ok(request('POST', '/openings/replace', array_intersect_key($room,
            array_flip(['roomId', 'expectedRevision', 'targets'])), $actor, $headers));
    }

    /**
     * Include all durable business tables, including those added by intake migrations.
     *
     * @return array<string,array{count:int,digest:string}>
     */
    public function snapshot(): array
    {
        $tables = $this->sql("SELECT format('%I.%I',schemaname,tablename) AS name FROM pg_tables
            WHERE schemaname = 'kufang' AND tablename NOT IN ('cache', 'cache_locks', 'auth_limit') ORDER BY name");
        $queries = [];
        foreach (array_column($tables, 'name') as $name) {
            $label = $this->db->quote($name);
            $queries[] = "SELECT $label AS name, count(*) AS count,
                md5(coalesce(string_agg(row_text, E'\\n' ORDER BY row_text), '')) AS digest
                FROM (SELECT to_jsonb(t)::text AS row_text FROM $name t) rows";
        }

        $snapshot = [];
        foreach ($this->sql(implode(' UNION ALL ', $queries).' ORDER BY name') as $row) {
            $snapshot[$row['name']] = ['count' => $row['count'], 'digest' => $row['digest']];
        }

        return $snapshot;
    }

    public function count(string $table): int
    {
        $identifier = '"'.str_replace('"', '""', $table).'"';

        return $this->sql("SELECT count(*) AS count FROM kufang.$identifier")[0]['count'];
    }

    /**
     * @param  list<array<string,mixed>>  $before
     * @param  list<array<string,mixed>>  $target
     * @param  list<int>  $places
     */
    public function openingHistory(string $event, int $room, int $basis, array $before, array $target,
        array $places, string $clock = self::CLOCK): void
    {
        $row = $this->sql("SELECT o.room_id, o.basis_revision, o.before_rows, o.target_rows, e.kind,
                to_char(e.effective_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US\"Z\"') AS effective,
                to_char(e.recorded_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US\"Z\"') AS recorded
            FROM opening_revision o JOIN event e ON e.id = o.event_id WHERE o.event_id = ?", [$event]);
        \expect($row)->toHaveCount(1);
        \expect([$row[0]['room_id'], $row[0]['basis_revision'], $row[0]['kind'], $row[0]['effective'], $row[0]['recorded']])
            ->toBe([\uid($room), $basis, 'opening', $clock, $clock]);
        \expect(canonical(json_decode($row[0]['before_rows'], false, flags: JSON_THROW_ON_ERROR)))->toBe(canonical($before));
        \expect(canonical(json_decode($row[0]['target_rows'], false, flags: JSON_THROW_ON_ERROR)))->toBe(canonical($target));
        \expect(array_column($this->sql('SELECT place_id FROM event_place WHERE event_id = ? ORDER BY place_id', [$event]), 'place_id'))
            ->toBe(array_map(\uid(...), $places));
        \expect($this->sql("SELECT count(*) AS n FROM audit WHERE event_id = ? AND action = 'post'", [$event])[0]['n'])->toBe(1);
    }
}

/** @return array{key:array<string,string|null>,qty:string} */
function target(int $place, string $qty, int $item = Intake::ITEM, ?int $lot = null,
    ?int $unit = null, string $condition = 'fit'): array
{
    return ['key' => ['placeId' => \uid($place), 'itemId' => \uid($item),
        'lotId' => $lot === null ? null : \uid($lot), 'unitId' => $unit === null ? null : \uid($unit),
        'condition' => $condition], 'qty' => $qty];
}

/**
 * @param  list<array<string,mixed>>  $targets
 * @return array<string,mixed>
 */
function room(int $id, array $targets = [], int $revision = 0, ?string $previous = null, string $action = 'replace'): array
{
    return ['roomId' => \uid($id), 'expectedRevision' => $revision, 'action' => $action,
        'previousOpeningEventId' => $previous, 'targets' => $targets];
}

/**
 * @param  array<string,mixed>  $values
 * @return array<string,mixed>
 */
function change(int $id, string $entity = 'item', string $operation = 'verify', ?int $expected = 1,
    array $values = []): array
{
    return ['changeId' => \uid(1000 + $id), 'entity' => $entity, 'operation' => $operation, 'id' => \uid($id),
        'expected' => $expected, 'values' => (object) $values];
}

/**
 * @param  list<array<string,mixed>>  $rooms
 * @param  list<array<string,mixed>>  $catalog
 * @return array<string,mixed>
 */
function plan(int $id, array $rooms = [], array $catalog = [], int $version = 1,
    ?string $sourceTime = Intake::SOURCE_TIME): array
{
    return ['schemaVersion' => 1, 'planId' => \uid($id), 'version' => $version, 'mode' => 'commissioning',
        'source' => ['system' => 'kufang-uploads', 'batchRef' => 'synthetic-batch-'.$id, 'partRef' => null,
            'packageDigest' => hash('sha256', 'synthetic package '.$id), 'batchDigest' => hash('sha256', 'synthetic review '.$id.'-'.$version),
            'approvedBatchAt' => $sourceTime],
        'catalog' => $catalog, 'rooms' => $rooms, 'collections' => [], 'observations' => [],
        'skips' => [], 'evidence' => [], 'evidenceLinks' => [], 'media' => []];
}

/** Only ASCII keys, safe integers and JSON scalars are used in these synthetic JCS vectors. */
function canonical(mixed $value): string
{
    if (is_object($value) || (is_array($value) && ! array_is_list($value))) {
        $members = (array) $value;
        ksort($members, SORT_STRING);

        return '{'.implode(',', array_map(fn ($key) => canonical($key).':'.canonical($members[$key]), array_keys($members))).'}';
    }
    if (is_array($value)) {
        return '['.implode(',', array_map(canonical(...), $value)).']';
    }

    return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

function digest(mixed $value): string
{
    return hash('sha256', canonical($value));
}

/**
 * Supply a preview digest, or independently hash an already normalized plan.
 *
 * @param  array<string,mixed>  $plan
 * @return array<string,mixed>
 */
function attested(array $plan, ?string $reviewDigest = null): array
{
    if ($reviewDigest === null) {
        $normalized = $plan;
        foreach ($plan['observations'] as $index => $observation) {
            $normalized['observations'][$index] = $observation + ['resolveReview' => false];
        }
        $reviewDigest = digest(['schemaVersion' => 1, 'plan' => $normalized]);
    }

    return ['plan' => $plan, 'approval' => ['reviewDigest' => $reviewDigest,
        'approvedAt' => Intake::SOURCE_TIME, 'reference' => 'synthetic review',
        'artifactDigest' => hash('sha256', 'synthetic reviewer artifact')]];
}

/** @param array<string,mixed> $plan */
function statusPath(array $plan): string
{
    return '/plans/'.$plan['planId'].'/versions/'.$plan['version'];
}

function png(): string
{
    // A synthetic one-pixel PNG. No external image or metadata is used.
    return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGPwrdsIAAKYAX0NqDTzAAAAAElFTkSuQmCC', true);
}

/**
 * @param  array<string,mixed>  $plan
 * @return array<string,mixed>
 */
function evidenceForRoom(array $plan, int $room): array
{
    $digest = hash('sha256', png());
    $plan['evidence'][] = ['digest' => $digest, 'bytes' => strlen(png()), 'mediaType' => 'image/png'];
    $plan['evidenceLinks'][] = ['digest' => $digest, 'filename' => 'synthetic.png',
        'collectionId' => null, 'observationId' => null, 'roomId' => \uid($room)];

    return $plan;
}

/** @return array<string,mixed> */
function stagePng(Intake $f, int $key): array
{
    return accept($f->call('POST', '/evidence', png(), $key, headers: [
        'Content-Type' => 'image/png', 'X-Content-Sha256' => hash('sha256', png()),
    ]));
}
