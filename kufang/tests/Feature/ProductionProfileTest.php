<?php

use App\Domain\Access\Session;
use App\Domain\Shared\Wire;
use Illuminate\Support\Str;
use PHPUnit\Framework\Assert;

test('R1-01 production startup rejects the presence of hooks and accepts an unset flag', function (): void {
    foreach ([null, '', '0', '1'] as $hooks) {
        $setting = $hooks === null ? ['-u', 'KUFANG_P3A_TEST_HOOKS'] : ['KUFANG_P3A_TEST_HOOKS='.$hooks];
        $command = ['env', ...$setting, 'P3B_PROFILE=production', PHP_BINARY, 'artisan', 'list', '--raw'];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $output = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        expect(proc_close($process))->toBe($hooks === null ? 0 : 1);
        if ($hooks !== null) {
            expect($output)->toContain('production refuses KUFANG_P3A_TEST_HOOKS');
        }
    }
})->group('production');

test('R2-08 production has no test command registered', function (): void {
    $command = ['env', '-u', 'KUFANG_P3A_TEST_HOOKS', 'P3B_PROFILE=production', PHP_BINARY, 'artisan', 'list', '--raw'];
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $output = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    expect(proc_close($process))->toBe(0);
    expect($output)->toContain('kufang:worker-once');
    Assert::assertStringNotContainsString('kufang:test-media', $output);
})->group('production');

test('R1-01 hooks-off production ignores source, clock, fault and gate headers', function (): void {
    $db = fixtureDb();
    $password = bin2hex(random_bytes(16));
    $account = uid(589);
    $db->exec('TRUNCATE kufang.auth_limit');
    $db->prepare('INSERT INTO kufang.account (id, login, password_hash) VALUES (?, ?, ?) ON CONFLICT (id) DO UPDATE SET password_hash=EXCLUDED.password_hash')
        ->execute([$account, 'production-smoke', Session::hash($password)]);
    $db->prepare('DELETE FROM kufang.auth_session WHERE account_id=?')->execute([$account]);
    $origin = ['Origin' => testOrigin(), 'Cookie' => ''];
    $overrides = ['X-P3A-Clock' => 'not a clock', 'X-P3A-Source-IP' => '198.51.100.79',
        'X-P3A-Fault' => 'rollback-before-commit', 'X-P3A-Gate-Before-Account-Lock' => 'not a gate',
        'X-P3A-Gate-After-Commit' => 'not a gate', 'X-P3A-Gate-Before-Commit' => 'not a gate'];
    assertError(send('POST', '/session', ['login' => 'production-smoke', 'password' => 'wrong password'], headers: $origin + $overrides),
        401, 'UNAUTHENTICATED');
    expect($db->query("SELECT bucket FROM kufang.auth_limit WHERE bucket LIKE 'network:%'")->fetchAll(PDO::FETCH_COLUMN))->toBe(['network:7f0000']);
    $login = send('POST', '/session', ['login' => 'production-smoke', 'password' => $password], headers: $origin + $overrides);
    $session = data($login, 200);
    expect(abs(strtotime($session['expiresAt']) - time() - 8 * 3600))->toBeLessThan(10);
    $cookieHeader = current(array_filter($login[2], static fn ($header) => str_starts_with(strtolower($header), 'set-cookie: ')));
    $cookie = explode(';', substr($cookieHeader, strlen('set-cookie: ')), 2)[0];
    $headers = ['Cookie' => $cookie, 'X-CSRF-Token' => $session['csrfToken']];
    expect(data(send('GET', '/session', headers: $headers + $overrides), 200)['accountId'])->toBe($account);
    $body = ['code' => 'SMOKE-ITEM', 'name' => 'Synthetic equipment', 'description' => '', 'baseUnit' => 'ea',
        'tracking' => 'none', 'isSet' => false, 'aliases' => [], 'conversions' => []];
    $db->exec("INSERT INTO kufang.unit VALUES ('ea', 'Each', 0) ON CONFLICT DO NOTHING");
    $db->prepare('INSERT INTO kufang.capability VALUES (?, ?, NULL, ?) ON CONFLICT DO NOTHING')->execute([$account, 'catalog_write', 'direct']);
    $id = (string) Str::uuid();
    data(send('POST', '/items', ['id' => $id] + $body, headers: $headers + $overrides));
    $token = Wire::decode64(substr($cookie, strlen('kufang_session=')));
    $db->prepare("UPDATE kufang.auth_session SET expires_at=clock_timestamp()-'1 second'::interval WHERE token_digest=?")
        ->execute([hash('sha256', $token)]);
    assertError(send('GET', '/session', headers: ['X-P3A-Clock' => '2026-01-01T00:00:00.000000Z'] + $headers + $overrides), 401, 'UNAUTHENTICATED');
})->group('production');
