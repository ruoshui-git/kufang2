<?php

use Tests\Feature\M5Backend\Fixture;

/** @param list<int> $parameters */
function awaitIntakeWriter(Fixture $fixture, string $statement, array $parameters): int
{
    $deadline = hrtime(true) + 8_000_000_000;
    do {
        $pid = $fixture->run($statement, $parameters)->fetchColumn();
        if ($pid !== false) {
            return (int) $pid;
        }
        usleep(20_000);
    } while (hrtime(true) < $deadline);

    throw new RuntimeException('Intake writer failed to reach the expected PostgreSQL lock.');
}

/**
 * @param  array<string,mixed>  $body
 * @return resource
 */
function dispatchIntakeApply(Fixture $fixture, array $body, ?int $gate): mixed
{
    $socket = stream_socket_client(testSocket(), timeout: 5);
    if ($socket === false) {
        throw new RuntimeException('Disposable intake HTTP server did not accept a connection.');
    }
    stream_set_timeout($socket, 15);
    $raw = json_encode($body, JSON_THROW_ON_ERROR);
    $headers = ['POST /api/v1/intake/apply HTTP/1.0', 'Host: '.testHost(), 'Connection: close', 'Content-Type: application/json',
        'Content-Length: '.strlen($raw), 'Idempotency-Key: '.uid(675), 'Authorization: Bearer '.$fixture->token['token']];
    if ($gate !== null) {
        $headers[] = 'X-P3A-Gate-Before-Commit: '.$gate;
    }
    $request = implode("\r\n", $headers)."\r\n\r\n".$raw;
    if (fwrite($socket, $request) !== strlen($request)) {
        fclose($socket);
        throw new RuntimeException('Disposable intake HTTP server did not receive the complete plan.');
    }

    return $socket;
}

test('M5 app and operator share account-before-token lock order', function (bool $applyFirst): void {
    for ($iteration = 0; $iteration < 5; $iteration++) {
        $f = new Fixture;
        $plan = Fixture::plan();
        $plan['rooms'][] = Fixture::room();
        $body = $f->approve($plan);
        $gate = 8700 + $iteration;
        $gateNamespace = 1345536257;
        $locker = fixtureDb();
        $locker->exec("SELECT pg_advisory_lock($gateNamespace, $gate)");
        $revoke = $f->operatorProcess('intake-token-revoke', ['--id', $f->token['id']],
            $applyFirst ? [] : ['KUFANG_INTAKE_REVOKE_BEFORE_COMMIT' => (string) $gate]);
        $socket = null;
        try {
            if ($applyFirst) {
                $socket = dispatchIntakeApply($f, $body, $gate);
            } else {
                $revoke->start();
            }
            $held = awaitIntakeWriter($f, "SELECT pid FROM pg_locks WHERE locktype = 'advisory'
                AND classid = ? AND objid = ? AND NOT granted", [$gateNamespace, $gate]);
            if ($applyFirst) {
                $revoke->start();
            } else {
                $socket = dispatchIntakeApply($f, $body, null);
            }
            awaitIntakeWriter($f, 'SELECT pid FROM pg_stat_activity WHERE ? = ANY(pg_blocking_pids(pid))', [$held]);
            assertError($f->send(Fixture::status($plan)), 404, 'NOT_FOUND');
            expect($f->run('SELECT count(*) FROM event')->fetchColumn())->toBe(0);
        } finally {
            $locker->exec("SELECT pg_advisory_unlock($gateNamespace, $gate)");
        }
        try {
            $response = stream_get_contents($socket);
            expect(preg_match('~\AHTTP/1\.[01] '.($applyFirst ? '201' : '401').' ~', (string) $response))->toBe(1);
            expect($revoke->wait())->toBe(0);
        } finally {
            fclose($socket);
            $revoke->stop();
        }
        assertError($f->send(Fixture::status($plan)), 401, 'UNAUTHENTICATED');
        expect($f->run('SELECT count(*) FROM event')->fetchColumn())->toBe($applyFirst ? 1 : 0)
            ->and($f->run('SELECT count(*) FROM request_receipt')->fetchColumn())->toBe($applyFirst ? 1 : 0);
        $f->token = $f->issue();
        if ($applyFirst) {
            $replayed = $f->send('/apply', $body, key: 675);
            data($replayed);
            expect($replayed[2])->toContain('Idempotency-Replayed: true');
        } else {
            assertError($f->send(Fixture::status($plan)), 404, 'NOT_FOUND');
            data($f->send('/apply', $body, key: 675));
        }
    }
})->with(['apply first' => [true], 'revoke first' => [false]]);
