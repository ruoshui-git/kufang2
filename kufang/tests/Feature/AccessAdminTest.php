<?php

use App\Domain\Access\Session;
use App\Domain\Shared\Wire;
use PHPUnit\Framework\Assert;

beforeEach(function (): void {
    fixtureDb()->exec('TRUNCATE kufang.account, kufang.audit, kufang.auth_limit, kufang.place, kufang.item RESTART IDENTITY CASCADE');
});

function accessFixture(int $actor, string $login, bool $enabled = true): void
{
    $db = fixtureDb();
    $db->prepare("INSERT INTO kufang.account (id,login,password_hash,enabled) VALUES (?,?,'synthetic fixture',?)")
        ->execute([uid($actor), $login, $enabled ? 'true' : 'false']);
    [$token, $csrf] = tokens($actor);
    $db->prepare("INSERT INTO kufang.auth_session VALUES (?,?,1,?,'2099-01-01Z')")
        ->execute([hash('sha256', $token), uid($actor), hash('sha256', $csrf)]);
}

function accessGrant(string $account, string $name, ?string $place = null, string $mode = 'direct'): void
{
    fixtureDb()->prepare('INSERT INTO kufang.capability (account_id, name, place_id, mode) VALUES (?,?,?,?)')
        ->execute([$account, $name, $place, $mode]);
}

/** @return array{resource, resource, resource} */
function launchAccountCreate(string $login, string $password, bool $firstAdmin, bool $operator = true): array
{
    $args = ['sh', 'docker/operator', 'account-create', '--login', $login, '--reason', 'Synthetic provisioning'];
    if ($firstAdmin) {
        $args[] = '--first-admin';
    }
    $env = $operator ? ['DB_USERNAME' => 'kufang_operator', 'DB_PASSWORD' => (string) getenv('KUFANG_TEST_OPERATOR_DB_PASSWORD')] : [];
    $process = proc_open($args, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, env_vars: $env + getenv());
    if (! is_resource($process)) {
        throw new RuntimeException('Could not launch the operator fixture');
    }
    fwrite($pipes[0], $password."\n");
    fclose($pipes[0]);

    return [$process, $pipes[1], $pipes[2]];
}

/**
 * @param  array{resource, resource, resource}  $child
 * @return array{int, string, string}
 */
function collectAccountCreate(array $child): array
{
    [$process, $stdout, $stderr] = $child;
    $output = trim(stream_get_contents($stdout));
    $error = trim(stream_get_contents($stderr));
    fclose($stdout);
    fclose($stderr);

    return [proc_close($process), $output, $error];
}

/** @return array{Cookie: string, 'X-CSRF-Token': string} */
function accessLogin(string $login, string $password, string $account): array
{
    $response = send('POST', '/session', ['login' => $login, 'password' => $password], headers: ['Origin' => testOrigin(), 'Cookie' => '']);
    $session = data($response, 200);
    expect($session['accountId'])->toBe($account);
    foreach ($response[2] as $header) {
        if (str_starts_with(strtolower($header), 'set-cookie: ')) {
            return ['Cookie' => explode(';', substr($header, 12), 2)[0], 'X-CSRF-Token' => $session['csrfToken']];
        }
    }

    throw new RuntimeException('Expected an account login cookie');
}

function awaitAccountLockWaiters(PDO $db, int $expected): void
{
    $deadline = microtime(true) + 8;
    $sql = <<<'SQL'
        SELECT count(*) FROM pg_locks AS locks JOIN pg_stat_activity AS activity USING (pid)
        WHERE relation = 'kufang.account'::regclass AND NOT granted AND usename = 'kufang_operator'
        SQL;
    do {
        $waiting = $db->query($sql)->fetchColumn();
        if ($waiting === $expected) {
            return;
        }
        usleep(20000);
    } while (microtime(true) < $deadline);
    Assert::assertSame($expected, $waiting, 'Operator account table lock waiters');
}

test('M2 account browse is private, paginated and requires direct global grant authority', function (): void {
    accessFixture(80, 'admin-alpha');
    accessFixture(81, 'admin-bravo');
    accessFixture(82, 'other-user');
    accessFixture(83, 'admin-disabled', enabled: false);
    accessFixture(84, 'admin-review');
    accessGrant(uid(80), 'manage_grants');
    accessGrant(uid(81), 'manage_grants');
    accessGrant(uid(82), 'catalog_write');
    accessGrant(uid(84), 'manage_grants', mode: 'approval');

    $page = send('GET', '/admin/accounts?q=ADMIN-&limit=1');
    $first = data($page, 200);
    expect($first['rows'])->toBe([['id' => uid(80), 'login' => 'admin-alpha', 'enabled' => true]]);
    expect($first['nextCursor'])->toBeString();
    expect(array_map('strtolower', $page[2]))->toContain('cache-control: no-store, private');
    $cursor = rawurlencode($first['nextCursor']);
    $second = data(send('GET', "/admin/accounts?q=admin-&limit=3&cursor=$cursor"), 200);
    expect($second)->toBe(['rows' => [
        ['id' => uid(81), 'login' => 'admin-bravo', 'enabled' => true],
        ['id' => uid(83), 'login' => 'admin-disabled', 'enabled' => false],
        ['id' => uid(84), 'login' => 'admin-review', 'enabled' => true],
    ], 'nextCursor' => null]);
    assertError(send('GET', "/admin/accounts?q=admin-&cursor=$cursor", actor: 81), 422, 'INVALID_FIELD', '/cursor');
    assertError(send('GET', "/admin/accounts?q=other&cursor=$cursor"), 422, 'INVALID_FIELD', '/cursor');
    assertError(send('GET', "/admin/accounts?q=admin-&cursor={$cursor}A"), 422, 'INVALID_FIELD', '/cursor');
    assertError(send('GET', '/admin/accounts?limit=201'), 422, 'INVALID_FIELD', '/limit');
    expect(data(send('GET', '/admin/accounts?q=%25'), 200))->toBe(['rows' => [], 'nextCursor' => null]);

    foreach ([82, 84] as $actor) {
        assertError(send('GET', '/admin/accounts', actor: $actor), 403, 'FORBIDDEN');
        assertError(send('GET', '/admin/accounts/'.uid(80), actor: $actor), 403, 'FORBIDDEN');
        assertError(send('GET', '/admin/accounts/'.uid(80).'/grants', actor: $actor), 403, 'FORBIDDEN');
    }
    assertError(send('GET', '/admin/accounts', actor: 83), 401, 'UNAUTHENTICATED');
    assertError(send('GET', '/admin/accounts/'.uid(85)), 404, 'NOT_FOUND');
    assertError(send('GET', '/admin/accounts/'.uid(85).'/grants'), 404, 'NOT_FOUND');
    expect(data(send('GET', '/admin/accounts/'.uid(83)), 200))
        ->toBe(['id' => uid(83), 'login' => 'admin-disabled', 'enabled' => false]);
    expect(data(send('GET', '/admin/accounts/'.uid(83).'/grants'), 200))
        ->toBe(['accountId' => uid(83), 'grants' => []]);
});

test('M2R-02 grant API and account page require read on every scope in the document', function (): void {
    accessFixture(80, 'grant-admin');
    accessFixture(82, 'grant-subject');
    accessGrant(uid(80), 'manage_grants');
    $db = fixtureDb();
    $insert = $db->prepare("INSERT INTO kufang.place (id,code,label,kind,storable) VALUES (?,?,'Synthetic temple','temple',false)");
    $insert->execute([uid(995), 'ACCESS-A']);
    $insert->execute([uid(996), 'ACCESS-B']);
    accessGrant(uid(80), 'read', uid(995));
    accessGrant(uid(82), 'catalog_read');
    accessGrant(uid(82), 'receipt', uid(995));
    accessGrant(uid(82), 'transfer', uid(996));
    $page = '/admin/access/'.uid(82);
    $url = '/admin/accounts/'.uid(82).'/grants';
    assertError(send('GET', $url), 404, 'NOT_FOUND');
    [$status, $body] = sendRaw('GET', $page, headers: ['X-Inertia' => 'true']);
    expect($status)->toBe(404)->and($body)->not->toContain(uid(995), uid(996), 'grants');

    accessGrant(uid(80), 'read', uid(996));
    $grants = data(send('GET', $url), 200)['grants'];
    expect($grants)->toBe([
        ['name' => 'catalog_read', 'placeId' => null, 'mode' => 'direct'],
        ['name' => 'receipt', 'placeId' => uid(995), 'mode' => 'direct'],
        ['name' => 'transfer', 'placeId' => uid(996), 'mode' => 'direct'],
    ]);
    [$status, $body] = sendRaw('GET', $page, headers: ['X-Inertia' => 'true']);
    expect($status)->toBe(200)->and(json_decode($body, true, 512, JSON_THROW_ON_ERROR)['props']['data']['grants'])->toBe($grants);
});

test('M2 grant replacement validates capability scope and approval mode at the submitted index', function (): void {
    accessFixture(80, 'grant-admin');
    accessFixture(82, 'grant-subject');
    accessGrant(uid(80), 'manage_grants');
    accessGrant(uid(80), 'read');
    $place = uid(993);
    fixtureDb()->prepare("INSERT INTO kufang.place (id,code,label,kind,storable) VALUES (?,'ACCESS-T','Fixture temple','temple',false)")
        ->execute([$place]);
    $grants = [['name' => 'read', 'placeId' => null, 'mode' => 'direct']];
    $replace = static fn (array $grants) => send('PUT', '/admin/grants', ['accountId' => uid(82), 'grants' => $grants]);
    assertError($replace([...$grants, ['name' => 'manage_people', 'placeId' => $place, 'mode' => 'direct']]),
        422, 'INVALID_FIELD', '/grants/1');
    assertError($replace([...$grants, ['name' => 'open_stock', 'placeId' => $place, 'mode' => 'approval']]),
        422, 'INVALID_FIELD', '/grants/1');
    assertError($replace([...$grants, ['name' => 'manage_places', 'placeId' => uid(994), 'mode' => 'direct']]), 404, 'NOT_FOUND');
    expect(data(send('GET', '/admin/accounts/'.uid(82).'/grants'), 200)['grants'])->toBe([]);
    $accepted = data($replace([
        ...$grants,
        ['name' => 'adjust', 'placeId' => $place, 'mode' => 'approval'],
        ['name' => 'dispose', 'placeId' => $place, 'mode' => 'approval'],
        ['name' => 'manage_places', 'placeId' => $place, 'mode' => 'direct'],
        ['name' => 'open_stock', 'placeId' => $place, 'mode' => 'deny'],
        ['name' => 'manage_people', 'placeId' => null, 'mode' => 'direct'],
    ]), 200);
    $fetched = data(send('GET', '/admin/accounts/'.uid(82).'/grants'), 200);
    expect(Wire::canonical($fetched))->toBe(Wire::canonical($accepted));
    expect(data(send('GET', '/session', actor: 82), 200)['accountId'])->toBe(uid(82));
});

test('M2 grant replacement replays only while the administrator keeps current authority', function (): void {
    accessFixture(80, 'grant-admin');
    accessFixture(81, 'revocation-admin');
    accessFixture(82, 'grant-subject');
    accessGrant(uid(80), 'manage_grants');
    accessGrant(uid(81), 'manage_grants');
    $key = ['Idempotency-Key' => uid(995)];
    $body = ['accountId' => uid(82), 'grants' => [['name' => 'read', 'placeId' => null, 'mode' => 'direct']]];
    $saved = data(send('PUT', '/admin/grants', $body, headers: $key), 200);
    $retry = send('PUT', '/admin/grants', $body, headers: $key);
    expect(Wire::canonical(data($retry, 200)))->toBe(Wire::canonical($saved));
    expect(array_map('strtolower', $retry[2]))->toContain('idempotency-replayed: true');
    data(send('PUT', '/admin/grants', ['accountId' => uid(80), 'grants' => []], actor: 81), 200);
    expect(data(send('GET', '/session'), 200)['accountId'])->toBe(uid(80));
    assertError(send('PUT', '/admin/grants', $body, headers: $key), 403, 'FORBIDDEN');
    assertError(send('PUT', '/admin/grants', array_replace($body, ['grants' => []]), headers: $key), 403, 'FORBIDDEN');
    $fetched = data(send('GET', '/admin/accounts/'.uid(82).'/grants', actor: 81), 200);
    expect(Wire::canonical($fetched))->toBe(Wire::canonical($saved));
});

test('C1 the operator creates an ungranted account with a normalized login and commits one audit', function (): void {
    $password = ' '.bin2hex(random_bytes(16)).' ';
    expect(collectAccountCreate(launchAccountCreate('Synthetic-User', $password, firstAdmin: false, operator: false)))
        ->toBe([1, '', 'FORBIDDEN']);
    expect(collectAccountCreate(launchAccountCreate('Synthetic-User', 'short', firstAdmin: false)))
        ->toBe([1, '', 'INVALID_FIELD']);
    [$status, $account, $error] = collectAccountCreate(launchAccountCreate('Synthetic-User', $password, firstAdmin: false));
    expect($status)->toBe(0)->and($error)->toBe('')->and($account)->toMatch('/\A[0-9a-f-]{36}\z/');
    expect(collectAccountCreate(launchAccountCreate('SYNTHETIC-USER', $password, firstAdmin: false)))
        ->toBe([1, '', 'IDENTITY_CONFLICT']);
    $db = fixtureDb();
    $row = $db->query('SELECT login,password_hash FROM kufang.account')->fetch(PDO::FETCH_ASSOC);
    expect($row['login'])->toBe('synthetic-user')
        ->and(password_get_info($row['password_hash']))->toBe([
            'algo' => 'argon2id', 'algoName' => 'argon2id', 'options' => ['memory_cost' => 19456, 'time_cost' => 2, 'threads' => 1],
        ]);
    expect($db->query('SELECT count(*) FROM kufang.capability')->fetchColumn())->toBe(0);
    $audit = $db->query('SELECT actor_id,object_type,object_key,action,evidence FROM kufang.audit')->fetchAll(PDO::FETCH_ASSOC);
    expect($audit)->toHaveCount(1);
    expect($audit[0])->toMatchArray([
        'actor_id' => null, 'object_type' => 'account', 'object_key' => $account, 'action' => 'account_create',
    ]);
    expect(json_decode($audit[0]['evidence'], true))->toBe(['reason' => 'Synthetic provisioning', 'operator' => 'kufang_operator']);
    $headers = accessLogin('SYNTHETIC-User', $password, $account);
    assertError(send('GET', '/admin/accounts', headers: $headers), 403, 'FORBIDDEN');
});

test('D-059 two first-admin commands serialize and the winner logs in, grants and posts', function (): void {
    $password = bin2hex(random_bytes(16));
    $db = fixtureDb();
    $lock = fixtureDb();
    $lock->beginTransaction();
    $lock->exec('LOCK TABLE kufang.account IN SHARE ROW EXCLUSIVE MODE');
    $children = [];
    try {
        $children[] = launchAccountCreate('admin-first', $password, firstAdmin: true);
        $children[] = launchAccountCreate('admin-second', $password, firstAdmin: true);
        awaitAccountLockWaiters($db, 2);
    } finally {
        $lock->rollBack();
        $results = array_map(collectAccountCreate(...), $children);
    }
    [$winner, $loser] = $results[0][0] === 0 ? [0, 1] : [1, 0];
    [$status, $admin, $error] = $results[$winner];
    expect($status)->toBe(0)->and($error)->toBe('');
    $denied = [1, '', 'First administrator requires an empty account table'];
    expect($results[$loser])->toBe($denied);
    expect(collectAccountCreate(launchAccountCreate('admin-late', $password, firstAdmin: true)))->toBe($denied);

    $login = $winner === 0 ? 'admin-first' : 'admin-second';
    $headers = accessLogin($login, $password, $admin);
    $grants = array_map(static fn ($name) => ['name' => $name, 'placeId' => null, 'mode' => 'direct'],
        [...Wire::GLOBAL_GRANTS, ...Wire::SCOPED_GRANTS]);
    expect(data(send('GET', "/admin/accounts/$admin/grants", headers: $headers), 200)['grants'])->toEqualCanonicalizing($grants);
    expect($db->query('SELECT count(*) FROM kufang.account')->fetchColumn())->toBe(1)
        ->and($db->query("SELECT count(*) FROM kufang.audit WHERE action='account_create' AND evidence->>'operator'='kufang_operator'")
            ->fetchColumn())->toBe(1);

    [$status, $account, $error] = collectAccountCreate(launchAccountCreate('admin-subject', $password, firstAdmin: false));
    expect($status)->toBe(0)->and($error)->toBe('');
    expect(data(send('PUT', '/admin/grants', [
        'accountId' => $account, 'grants' => [['name' => 'read', 'placeId' => null, 'mode' => 'direct']],
    ], headers: $headers), 200)['accountId'])->toBe($account);

    $db->exec("INSERT INTO kufang.unit VALUES ('ea','Each',0) ON CONFLICT DO NOTHING");
    $temple = uid(996);
    $room = uid(997);
    $item = uid(998);
    $db->prepare("INSERT INTO kufang.place (id,code,label,kind,storable) VALUES (?,'ADMIN-T','Fixture temple','temple',false)")->execute([$temple]);
    $db->prepare("INSERT INTO kufang.place (id,parent_id,room_id,code,label,kind,storable,phase,live_at)
        VALUES (?,?,?,'ADMIN-R','Fixture room','room',true,'live','2026-09-01Z')")->execute([$room, $temple, $room]);
    $db->prepare("INSERT INTO kufang.item (id,name,base_unit,tracking) VALUES (?,'Fixture item','ea','none')")->execute([$item]);
    $db->prepare("INSERT INTO kufang.item_code (code, item_id, canonical) VALUES ('ADMIN-I', ?, true)")->execute([$item]);
    $receipt = data(send('POST', '/receipts', ['lines' => [[
        'to' => $room, 'itemId' => $item, 'entryUnit' => 'ea', 'qty' => '1',
        'allocations' => [['lotId' => null, 'unitId' => null, 'qty' => '1']],
    ]]], headers: $headers));
    $event = $db->prepare('SELECT actor_id FROM kufang.event WHERE id = ?');
    $event->execute([$receipt['eventId']]);
    expect($event->fetchColumn())->toBe($admin);
});

test('D-059 first-admin waits for ordinary account insertion and observes its commit', function (): void {
    $db = fixtureDb();
    $operator = new PDO(testDsn(), 'kufang_operator', (string) getenv('KUFANG_TEST_OPERATOR_DB_PASSWORD'));
    $password = bin2hex(random_bytes(16));
    $operator->beginTransaction();
    $operator->prepare('INSERT INTO kufang.account (id, login, password_hash) VALUES (?,?,?)')
        ->execute([uid(82), 'ordinary-first', Session::hash($password)]);
    $child = launchAccountCreate('first-admin-too-late', $password, firstAdmin: true);
    try {
        awaitAccountLockWaiters($db, 1);
    } finally {
        $operator->commit();
        $result = collectAccountCreate($child);
    }
    expect($result)->toBe([1, '', 'First administrator requires an empty account table']);
    expect($db->query('SELECT id FROM kufang.account')->fetchAll(PDO::FETCH_COLUMN))->toBe([uid(82)]);
    expect($db->query('SELECT count(*) FROM kufang.capability')->fetchColumn())->toBe(0);
});

test('C1 and D-059 restrict database privileges at the runtime and operator entry points', function (): void {
    $db = fixtureDb();
    accessFixture(82, 'database-subject');
    $web = new PDO(testDsn(), 'kufang_runtime', (string) getenv('DB_PASSWORD'));
    $web->exec('SET ROLE kufang_app');
    foreach ([
        "INSERT INTO kufang.account (id,login,password_hash) VALUES (gen_random_uuid(),'denied','fixture')",
        'UPDATE kufang.account SET enabled = false',
        "UPDATE kufang.account SET password_hash = 'denied'",
        "SELECT kufang.create_first_admin(gen_random_uuid(),'denied','fixture','fixture')",
    ] as $sql) {
        expect(fn () => $web->exec($sql))->toThrow(PDOException::class, '42501');
    }

    $operator = new PDO(testDsn(), 'kufang_operator', (string) getenv('KUFANG_TEST_OPERATOR_DB_PASSWORD'));
    foreach ([
        "INSERT INTO kufang.capability VALUES (gen_random_uuid(),'manage_grants',NULL,'direct')",
        "UPDATE kufang.capability SET mode = 'direct'",
        'DELETE FROM kufang.capability',
        'SET ROLE kufang_migration',
    ] as $sql) {
        expect(fn () => $operator->exec($sql))->toThrow(PDOException::class, '42501');
    }
    expect($db->query("SELECT pg_get_userbyid(proowner), prosecdef, proconfig
        FROM pg_proc WHERE oid = 'kufang.create_first_admin(uuid,text,text,text)'::regprocedure")->fetch(PDO::FETCH_NUM))
        ->toBe(['kufang_migration', true, '{"search_path=pg_catalog, pg_temp"}']);
});
