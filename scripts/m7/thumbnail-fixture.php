<?php

declare(strict_types=1);

use App\Domain\Access\Access;
use App\Domain\Access\Session;
use App\Domain\Intake\IntakeEvidence;
use App\Domain\Jobs\Worker;
use App\Domain\Media\Media;
use App\Domain\Reports\ReportBrowse;
use App\Domain\Shared\Store;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Random\Engine\Mt19937;
use Random\Randomizer;

const CLOCK = '2026-12-01T17:00:00.000000Z';
const SEED = 7;
const PHOTO_COUNT = 1300;

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (getenv('P3B_PROFILE') !== 'production-test' || getenv('KUFANG_DISPOSABLE') !== '1') {
    throw new RuntimeException('The thumbnail fixture requires a disposable production-test stack.');
}

function fixtureId(int $space, int $index): string
{
    return sprintf('00000000-0000-4000-8000-%04x%08x', $space, $index);
}

function picture(int $index): string
{
    $image = imagecreatetruecolor(1600, 1200);
    $rng = new Randomizer(new Mt19937(SEED * 10000 + $index));
    $rgb = [$rng->getInt(24, 140), $rng->getInt(24, 140), $rng->getInt(24, 140)];
    for ($y = 0; $y < 1200; $y += 4) {
        $shade = intdiv($y, 12);
        $color = imagecolorallocate($image, $rgb[0] + $shade, $rgb[1] + $shade, $rgb[2] + $shade);
        imagefilledrectangle($image, 0, $y, 1599, $y + 3, $color);
    }
    for ($shape = 0; $shape < 6; $shape++) {
        $color = imagecolorallocatealpha($image, $rng->getInt(30, 240), $rng->getInt(30, 240), $rng->getInt(30, 240), 66);
        imagefilledellipse($image, $rng->getInt(140, 1450), $rng->getInt(100, 1100), $rng->getInt(160, 850), $rng->getInt(150, 620), $color);
    }
    imagestring($image, 5, 60, 60, sprintf('Synthetic M7 %04d', $index), imagecolorallocate($image, 255, 255, 255));
    ob_start();
    imagejpeg($image, null, 80);

    return (string) ob_get_clean();
}

function seedMedia(Store $store): array
{
    $actor = fixtureId(1, 0);
    $checksums = [];
    for ($index = 0; $index < PHOTO_COUNT; $index++) {
        $bytes = picture($index);
        $admitted = Media::upload(Request::create('/api/v1/uploads', 'POST', server: [
            'CONTENT_TYPE' => 'image/jpeg', 'CONTENT_LENGTH' => (string) strlen($bytes),
        ], content: $bytes));
        $digest = hash('sha256', $admitted['bytes']);
        $scoped = $index >= 560 && $index < 660;
        $item = match (true) {
            $scoped => $index - 560,
            $index < 560 => $index,
            default => ($index - 660) % 560,
        };
        $role = $index < 660 ? 'cover' : 'gallery';
        $placeId = $scoped ? fixtureId(3, $item % 48) : null;
        $store->db->transaction(function () use ($store, $actor, $digest, $admitted, $role, $item, $placeId, $index): void {
            $store->db->statement('SET LOCAL ROLE kufang_app');
            $access = Access::principal($store, $actor);
            $access->visibleCatalogReference(fixtureId(5, $item));
            $access->action('attach', $placeId === null ? [] : [$placeId]);
            (new Media($store))->stage($digest, $admitted['type'], $admitted['bytes'], $access, CLOCK);
            (new IntakeEvidence($store, $access))->associate([
                'itemId' => fixtureId(5, $item), 'placeId' => $placeId, 'digest' => $digest,
                'role' => $role, 'filename' => sprintf('synthetic-%04d.jpg', $index),
            ], $admitted['type'], CLOCK);
        });
        $checksums[] = ['index' => $index, 'original' => $digest, 'bytes' => strlen($bytes)];
    }
    if (count(array_unique(array_column($checksums, 'original'))) !== PHOTO_COUNT) {
        throw new RuntimeException('Synthetic JPEG digests must be distinct.');
    }

    return ['encoder' => gd_info(), 'php' => PHP_VERSION, 'checksums' => $checksums];
}

function derive(Store $store): array
{
    putenv('P3B_WORKER_CLOCK='.CLOCK);
    $worker = new Worker(explicit: true);
    $jobs = $worker->transaction(fn () => $store->table('outbox')->where('state', 'ready')->orderBy('id')->pluck('id'), read: true);
    foreach ($jobs as $id) {
        if (! $worker->once((string) $id)) {
            throw new RuntimeException('A fixture derivation did not publish.');
        }
    }
    [$rows, $unfinished] = $worker->transaction(fn () => [
        $store->table('derivative')->where('profile', Media::PROFILE)->orderBy('original_digest')->get(['original_digest', 'digest']),
        $store->table('outbox')->where('state', '<>', 'done')->exists(),
    ], read: true);
    if ($rows->count() !== PHOTO_COUNT || $unfinished) {
        throw new RuntimeException('Unexpected fixture thumbnail count or terminal state.');
    }
    $manifest = [];
    foreach ($rows as $row) {
        $bytes = Media::read($row->digest);
        $dimensions = $bytes === null ? false : getimagesizefromstring($bytes);
        if ($dimensions === false || max($dimensions[0], $dimensions[1]) !== 256 || Media::read($row->original_digest) === null) {
            throw new RuntimeException('A fixture original or thumbnail failed byte verification.');
        }
        $manifest[$row->original_digest] = ['thumbnail' => $row->digest, 'thumbnailBytes' => strlen($bytes)];
    }

    return $manifest;
}

function countSql(Store $store): array
{
    return $store->db->transaction(function () use ($store): array {
        $store->db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
        $store->db->statement('SET LOCAL ROLE kufang_app');
        $access = Access::principal($store, fixtureId(1, 0));
        $store->db->enableQueryLog();
        $counts = [];
        foreach ([
            'stock' => [], 'locations' => ['groupBy' => ['place', 'baseUnit']], 'expiry' => [],
            'damage' => ['locationDetail' => true], 'movements' => ['layout' => 'lines'], 'loans' => ['layout' => 'lines'],
        ] as $view => $query) {
            foreach ([1, 10, 50] as $limit) {
                $pair = [];
                foreach ([false, true] as $with) {
                    $store->db->flushQueryLog();
                    ReportBrowse::result($store, $access, $view, $query + ['profile' => 'operator', 'limit' => $limit], CLOCK, thumbnails: $with);
                    $pair[] = count($store->db->getQueryLog());
                }
                $counts[$view][$limit] = ['without' => $pair[0], 'with' => $pair[1], 'extra' => $pair[1] - $pair[0]];
                if ($pair[1] - $pair[0] > 3) {
                    throw new RuntimeException('The page cover batch exceeded three SQL statements.');
                }
            }
        }

        return $counts;
    });
}

$store = new Store;
$mode = $argv[1] ?? '';
if ($mode === 'password-hash') {
    echo Session::hash(trim((string) stream_get_contents(STDIN))).PHP_EOL;
    exit;
}
$result = match ($mode) {
    'seed-media' => seedMedia($store),
    'derive' => derive($store),
    'sql-counts' => countSql($store),
    default => throw new InvalidArgumentException('Unknown fixture action.'),
};
echo json_encode($result, JSON_THROW_ON_ERROR).PHP_EOL;
