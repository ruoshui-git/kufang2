<?php

use App\Domain\Intake\IntakeInput;
use App\Domain\Shared\Wire;
use Tests\Feature\M5Backend\Fixture;

test('M5 token CLI issues hashed credentials and revokes once across disable and enable', function (): void {
    $f = new Fixture;
    $bytes = Wire::decode64($f->token['token']);
    expect(strlen($bytes))->toBe(32)->and($f->token['expiresAt'])->toBe('2026-11-14T16:00:00.000000Z');
    expect($f->run('SELECT digest FROM intake_token WHERE id = ?', [$f->token['id']])->fetchColumn())->toBe(hash('sha256', $bytes));
    assertError(send('POST', '/intake/basis', Fixture::basis(), Fixture::ACTOR,
        ['X-P3A-Source-IP' => '198.18.254.88']), 401, 'UNAUTHENTICATED');
    assertError($f->send('/basis', Fixture::basis(), ['Authorization' => 'Bearer malformed, '.$f->token['token']]), 401, 'UNAUTHENTICATED');
    $short = $f->issue('2026-10-15T16:00:30Z');
    $f->token = $short;
    data($f->send('/basis', Fixture::basis(), ['X-P3A-Clock' => '2026-10-15T16:00:29.999999Z']), 200);
    assertError($f->send('/basis', Fixture::basis(), ['X-P3A-Clock' => '2026-10-15T16:00:30.000000Z']), 401, 'UNAUTHENTICATED');
    expect($f->operator('intake-token-create', ['--account', uid(Fixture::ACTOR), '--expires-at', '2027-01-14T16:00:00Z'])->getErrorOutput())
        ->toContain('INVALID_TIME');
    expect($f->operator('intake-token-revoke', ['--id', $short['id']])->getExitCode())->toBe(0);
    expect($f->operator('intake-token-revoke', ['--id', $short['id']])->getExitCode())->toBe(0);
    expect($f->run("SELECT count(*) FROM audit WHERE object_key = ? AND action = 'intake_token_revoke'", [$short['id']])->fetchColumn())->toBe(1);
    $f->token = $f->issue();
    expect($f->operator('account-disable', ['--account', uid(Fixture::ACTOR)])->getExitCode())->toBe(0);
    expect($f->operator('intake-token-create', ['--account', uid(Fixture::ACTOR)])->getErrorOutput())->toContain('NOT_FOUND');
    expect($f->operator('account-enable', ['--account', uid(Fixture::ACTOR)])->getExitCode())->toBe(0);
    assertError($f->send('/basis', Fixture::basis()), 401, 'UNAUTHENTICATED');
    $f->token = $f->issue();
    data($f->send('/basis', Fixture::basis()), 200);
});

test('M5 validates projected patches and uses native topology and catalog revisions inside a room write', function (): void {
    $f = new Fixture;
    $plan = Fixture::plan();
    $plan['catalog'][] = Fixture::change(operation: 'update', values: (object) [
        'name' => " \t ", 'description' => null, 'code' => 'SYNTHETIC-RENAMED', 'aliases' => ['SYNTHETIC-ALIAS'],
        'barcodes' => ['synthetic-barcode'],
    ]);
    $plan['catalog'][] = ['changeId' => uid(621), 'entity' => 'place', 'id' => uid(Fixture::ROOM), 'operation' => 'update',
        'expected' => 0, 'values' => (object) ['label' => 'Synthetic changed room']];
    $plan['rooms'][] = Fixture::room(targets: [Fixture::row()]);
    $result = data($f->send('/apply', $f->approve($plan), key: 633));
    expect($result['rooms'][0]['revision'])->toBe(2)
        ->and($f->run('SELECT basis_revision FROM opening_revision WHERE event_id = ?', [$result['rooms'][0]['eventId']])->fetchColumn())->toBe(1)
        ->and($f->run('SELECT storable FROM place WHERE id = ?', [uid(Fixture::ROOM)])->fetchColumn())->toBeTrue();
    $basis = Fixture::basis();
    $basis['catalog'] = [['entity' => 'item', 'code' => 'SYNTHETIC-ITEM']];
    $item = data($f->send('/basis', $basis), 200)['catalog'][0]['values'];
    expect($item['name'])->toBe('Synthetic item')->and($item['description'])->toBe('')
        ->and($item['aliases'])->toBe(['SYNTHETIC-ALIAS', 'SYNTHETIC-ITEM'])->and($item['barcodes'])->toBe(['synthetic-barcode']);
    $assert = Fixture::plan(521);
    $assert['catalog'][] = Fixture::change(operation: 'update', expected: 2, values: (object) ['retired' => true]);
    $approved = $f->approve($assert);
    $effects = $f->effects();
    assertError($f->send('/apply', $approved, key: 634), 409, 'REFERENCE_IN_USE');
    expect($f->effects())->toBe($effects);
    $assert['rooms'][] = Fixture::room(revision: 2, previous: $result['rooms'][0]['eventId']);
    data($f->send('/apply', $f->approve($assert), key: 634));
    expect($f->run('SELECT retired FROM item WHERE id = ?', [uid(Fixture::ITEM)])->fetchColumn())->toBeTrue();
});

test('M5 staged PDFs stay private and reference-only bytes can be reused by the same account after stage expiry', function (): void {
    $f = new Fixture;
    $pdf = "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF\n";
    $png = Fixture::png();
    assertError(send('POST', '/uploads', $pdf, Fixture::ACTOR, ['Content-Type' => 'application/pdf',
        'X-Content-Sha256' => hash('sha256', $pdf)]), 415, 'UNSUPPORTED_MEDIA');
    assertError(send('POST', '/uploads', $png, Fixture::ACTOR, ['Cookie' => '', 'Authorization' => 'Bearer '.$f->token['token'],
        'Content-Type' => 'image/png', 'X-Content-Sha256' => hash('sha256', $png)]), 401, 'UNAUTHENTICATED');
    data(send('POST', '/uploads', $png, Fixture::ACTOR,
        ['Content-Type' => 'image/png', 'X-Content-Sha256' => hash('sha256', $png)]));
    assertError($f->send('/evidence', "%PDF-1.4\ntruncated", ['Content-Type' => 'application/pdf']), 415, 'UNSUPPORTED_MEDIA');
    $document = $f->stage($pdf, 'application/pdf');
    $photo = $f->stage($png, 'image/png');
    $plan = Fixture::plan();
    $plan['rooms'][] = Fixture::room(action: 'verify');
    $plan['evidence'] = [['digest' => $document, 'bytes' => strlen($pdf), 'mediaType' => 'application/pdf'],
        ['digest' => $photo, 'bytes' => strlen($png), 'mediaType' => 'image/png']];
    $plan['media'][] = ['itemId' => uid(Fixture::ITEM), 'placeId' => uid(Fixture::ROOM), 'digest' => $document,
        'filename' => 'synthetic.pdf', 'role' => 'manual'];
    $plan['evidenceLinks'][] = ['digest' => $photo, 'filename' => 'reference.png', 'roomId' => uid(Fixture::ROOM)];
    $applied = data($f->send('/apply', $f->approve($plan)));
    $id = $applied['media'][0]['attachmentId'];
    [$status, $bytes, $headers] = sendRaw('GET', '/api/v1/attachments/'.$id.'/original', actor: Fixture::ACTOR);
    expect($status)->toBe(200)->and($bytes)->toBe($pdf)
        ->and(implode("\n", $headers))->toContain('X-Content-Type-Options: nosniff', 'attachment; filename="manual.pdf"');
    assertError(send('GET', '/attachments/'.$id.'/thumbnail', actor: Fixture::ACTOR), 404, 'NOT_FOUND');
    assertError(send('GET', '/attachments/'.$id.'/original', actor: 52), 401, 'UNAUTHENTICATED');
    expect($f->run('SELECT count(*) FROM attachment WHERE digest = ?', [$photo])->fetchColumn())->toBe(0)
        ->and($f->run("SELECT count(*) FROM outbox WHERE topic = 'thumbnail'")->fetchColumn())->toBe(0);
    $plan['version'] = 2;
    data($f->send('/apply', $f->approve($plan), ['X-P3A-Clock' => '2026-10-16T16:00:00.000000Z']));
    expect($f->run('SELECT count(*) FROM attachment WHERE digest = ?', [$document])->fetchColumn())->toBe(1);
});

test('M5 enforces rate windows and reports the exact reset interval', function (): void {
    $f = new Fixture;
    $clock = ['X-P3A-Clock' => '2026-10-15T16:04:45.000000Z'];
    $invalid = $clock + ['Authorization' => 'Bearer invalid', 'X-P3A-Source-IP' => '2001:db8:100:44::8'];
    for ($attempt = 0; $attempt < 10; $attempt++) {
        assertError($f->send('/basis', Fixture::basis(), $invalid), 401, 'UNAUTHENTICATED');
    }
    $limited = $f->send('/basis', Fixture::basis(), array_replace($invalid, ['X-P3A-Source-IP' => '2001:db8:100:44::9']));
    assertError($limited, 429, 'THROTTLED');
    expect($limited[2])->toContain('Retry-After: 15');
    $clock['X-P3A-Clock'] = '2026-10-15T16:05:00.000000Z';
    assertError($f->send('/basis', Fixture::basis(), $clock + $invalid), 401, 'UNAUTHENTICATED');
    for ($attempt = 0; $attempt < 120; $attempt++) {
        data($f->send('/basis', Fixture::basis(), $clock), 200);
    }
    $limited = $f->send('/basis', Fixture::basis(), $clock + ['X-P3A-Source-IP' => '198.19.0.24']);
    assertError($limited, 429, 'THROTTLED');
    expect($limited[2])->toContain('Retry-After: 60');
});

test('M5 bounds are inclusive, preserve submitted pointers and reject compressed and duplicate JSON', function (): void {
    $f = new Fixture;
    $plan = Fixture::plan();
    for ($i = 0; $i < 32; $i++) {
        $plan['rooms'][] = Fixture::room(900 + $i);
    }
    expect(IntakeInput::parse((object) Wire::parse(Wire::canonical($plan)), false)->plan['rooms'])->toHaveCount(32);
    $plan['rooms'][] = Fixture::room(999);
    assertError($f->send('/preview', $plan), 413, 'LIMIT', '/rooms');
    assertError($f->send('/apply', ['plan' => $plan]), 413, 'LIMIT', '/plan/rooms');
    assertError($f->send('/preview', '{"schemaVersion":1,"schemaVersion":1}'), 422, 'INVALID_FIELD', '/schemaVersion');
    assertError($f->send('/preview', 'broken JSON'), 400, 'BAD_JSON');
    assertError($f->send('/plans/malformed/versions/1'), 422, 'INVALID_FIELD', '/planId');
    assertError($f->send('/plans/'.uid(520).'/versions/0'), 422, 'INVALID_FIELD', '/version');
    assertError($f->send('/preview', '{}', ['Content-Encoding' => 'gzip']), 415, 'UNSUPPORTED_MEDIA');
    foreach ([16 * 1024 * 1024 - 1, 16 * 1024 * 1024, 16 * 1024 * 1024 + 1] as $size) {
        $result = $f->send('/preview', str_repeat(' ', $size - 1).'{');
        $size > 16 * 1024 * 1024 ? assertError($result, 413, 'LIMIT') : assertError($result, 400, 'BAD_JSON');
    }
});

test('M5 rollback and exhausted retry publish no effects and rotated credentials replay across keys', function (): void {
    $f = new Fixture;
    $plan = Fixture::plan();
    $plan['catalog'][] = Fixture::change();
    $plan['rooms'] = [Fixture::room(targets: [Fixture::row()]), Fixture::room(Fixture::SECOND, [Fixture::row(Fixture::SECOND)])];
    $body = $f->approve($plan);
    $before = $f->effects();
    foreach (['rollback-before-commit', 'serialization-always-before-commit'] as $fault) {
        assertError($f->send('/apply', $body, ['X-P3A-Fault' => $fault], 650), 503, 'RETRYABLE');
        assertError($f->send(Fixture::status($plan)), 404, 'NOT_FOUND');
        expect($f->effects())->toBe($before);
    }
    $first = data($f->send('/apply', $body, ['X-P3A-Fault' => 'serialization-once-before-commit'], 650));
    $f->token = $f->issue();
    $post = $f->effects();
    $replayed = $f->send('/apply', $body, key: 651);
    expect(data($replayed))->toEqual($first)->and($replayed[2])->toContain('Idempotency-Replayed: true')
        ->and(data($f->send(Fixture::status($plan)), 200))->toEqual($first)->and($f->effects())->toBe($post);
});

test('M5 seals immutable lineage and limits operator and runtime PostgreSQL privileges', function (): void {
    $f = new Fixture;
    $plan = Fixture::plan();
    $plan['rooms'][] = Fixture::room();
    data($f->send('/apply', $f->approve($plan)));
    $permissions = [
        ['kufang_app', 'intake_token', 'INSERT', false],
        ['kufang_app', 'intake_plan_version', 'INSERT', true],
        ['kufang_app', 'intake_plan_version', 'UPDATE', false],
        ['kufang_app', 'intake_plan_approval', 'DELETE', false],
        ['kufang_app', 'intake_opening', 'UPDATE', false],
        ['kufang_worker', 'intake_token', 'SELECT', false],
        ['kufang_worker', 'intake_plan_version', 'INSERT', false],
        ['kufang_operator', 'intake_plan_version', 'INSERT', false],
        ['kufang_backup', 'intake_evidence_link', 'SELECT', true],
    ];
    foreach ($permissions as [$role, $table, $permission, $allowed]) {
        expect($f->run('SELECT has_table_privilege(?, ?, ?)', [$role, 'kufang.'.$table, $permission])->fetchColumn())->toBe($allowed);
    }
    foreach ([
        ['kufang_app', 'intake_collection', 'revision', 'UPDATE', true],
        ['kufang_app', 'intake_collection', 'source_ref', 'UPDATE', false],
        ['kufang_operator', 'intake_token', 'revoked_at', 'UPDATE', true],
        ['kufang_operator', 'intake_token', 'digest', 'SELECT', false],
        ['kufang_operator', 'intake_token', 'digest', 'UPDATE', false],
    ] as [$role, $table, $column, $permission, $allowed]) {
        expect($f->run('SELECT has_column_privilege(?, ?, ?, ?)', [$role, 'kufang.'.$table, $column, $permission])->fetchColumn())->toBe($allowed);
    }
    $f->db->beginTransaction();
    try {
        $f->db->exec('SET LOCAL ROLE kufang_app');
        expect(fn () => $f->run('DELETE FROM intake_plan_version'))->toThrow(PDOException::class, 'permission denied');
    } finally {
        $f->db->rollBack();
    }
});
