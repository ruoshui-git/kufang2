<?php

test('M2R-07 validates populated M1 place codes before backfilling paths', function (string $legacyCode, string $message, string $hint): void {
    $db = fixtureDb();
    $db->beginTransaction();
    try {
        // Exercise the actual M1 business schema and M2 migration SQL. The enclosing
        // transaction restores the suite's migrated schema even after a failure.
        $db->exec('SET LOCAL ROLE kufang_migration');
        $db->exec('ALTER SCHEMA kufang RENAME TO kufang_m2_fixture');
        $sql = __DIR__.'/../../../database/migrations/sql';
        $db->exec(file_get_contents($sql.'/000003_business_schema.sql'));
        $insert = $db->prepare(<<<'SQL'
            INSERT INTO place (id,parent_id,code,label,kind,storable)
            VALUES (?,?,?,'Synthetic upgrade place',?,false)
            SQL);
        $insert->execute([uid(20), null, 'A', 'temple']);
        $insert->execute([uid(21), uid(20), 'B', 'area']);
        $insert->execute([uid(22), null, $legacyCode, 'temple']);

        $m2 = file_get_contents($sql.'/000006_inventory_master_data.sql');
        $db->exec('SAVEPOINT before_m2');
        expect(fn () => $db->exec($m2))->toThrow(function (PDOException $error) use ($message, $hint): void {
            expect($error->getCode())->toBe('23514')->and($error->getMessage())->toContain($message, $hint);
        });
        $db->exec('ROLLBACK TO SAVEPOINT before_m2');
        expect($db->query("SELECT to_regclass('kufang.scan_identifier')")->fetchColumn())->toBeNull();
        $db->prepare("UPDATE place SET code = 'C', revision = revision + 1 WHERE id = ?")->execute([uid(22)]);
        $db->exec($m2);
        expect($db->query("SELECT code FROM scan_identifier WHERE kind = 'place_path' ORDER BY code")->fetchAll(PDO::FETCH_COLUMN))
            ->toBe(['A', 'A/B', 'C']);
    } finally {
        $db->rollBack();
    }
})->with([
    'slash alone' => ['A/C', "M2 local place code 'A/C' contains /", 'Rename M1 local place codes containing /'],
    'flattened collision' => ['A/B', "M2 place path collision for 'A/B'", 'Rename the conflicting M1 local place codes'],
]);
