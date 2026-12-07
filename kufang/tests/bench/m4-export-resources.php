<?php

use App\Domain\Exports\ExportFiles;
use Tests\Feature\M2Blackbox\Fixture;
use Tests\Feature\M4Exports\ResourceFixture;

require dirname(__DIR__, 2).'/vendor/autoload.php';
require dirname(__DIR__).'/Pest.php';

$arguments = $_SERVER['argv'] ?? [];
if (($arguments[1] ?? null) === 'queue') {
    $format = $arguments[2];
    $rows = match ($format) {
        'csv' => 50_000,
        'xlsx' => 5_000,
        default => throw new RuntimeException('Expected csv or xlsx'),
    };
    $fixtureCase = $arguments[3] ?? 'maximum-notes';
    $short = $fixtureCase !== 'maximum-notes';
    $fixture = ResourceFixture::seed($rows, longestRequestNote: ! $short, shortNotes: $short);
    [$id, $job, $admission] = ResourceFixture::queue($fixture, $format, grouped: $fixtureCase !== 'short-ungrouped');
    printf("%s %s %.3f\n", $id, $job, $admission);
    exit;
}

[, , $id, $rowCount, $before, $fixtureCase] = $arguments;
$headers = ['X-P3A-Clock' => Fixture::NOW];
[$status, $json] = send('GET', '/exports/'.$id, actor: Fixture::WEST, headers: $headers);
if ($status !== 200) {
    throw new RuntimeException('Export status request failed');
}
$result = $json['data'];
$published = dirname(ExportFiles::publishedPath($id, str_repeat('0', 64)));
$staging = glob(dirname($published).'/staging/*');
if (hash('sha256', serialize($staging)) !== $before) {
    throw new RuntimeException('Export stage leaked');
}
printf("status=%s error=%s progress=%d manifest_rows=%s\n",
    $result['status'], $result['errorCode'] ?? 'none', $result['progress'], $result['manifest']['rowCount'] ?? 'none');
if ($result['status'] === 'failed') {
    if ($fixtureCase !== 'maximum-notes') {
        throw new RuntimeException('Expected short-note export to succeed at the frozen row cap');
    }
    [$download] = send('GET', '/exports/'.$id.'/download', actor: Fixture::WEST, headers: $headers);
    [$summary] = send('GET', '/exports/'.$id.'/summary', actor: Fixture::WEST, headers: $headers);
    if ($result['errorCode'] !== 'LIMIT' || $result['manifest'] !== null || $result['downloadUrl'] !== null
        || $result['summaryUrl'] !== null || $download !== 404 || $summary !== 404 || is_dir($published)) {
        throw new RuntimeException('Expected clean LIMIT with no artifact');
    }
    echo "LIMIT verified with both download routes returning 404 and no staged or published files\n";
} elseif ($result['status'] !== 'ready' || $result['manifest']['rowCount'] !== $rowCount
    || $result['totals']['byUnit'][0]['quantities']['available'] !== $rowCount || ! is_dir($published)) {
    throw new RuntimeException('Expected all matching rows and exact totals');
}
