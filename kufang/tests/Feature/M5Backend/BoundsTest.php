<?php

use App\Domain\Intake\IntakeInput;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Wire;
use Tests\Feature\M5Backend\Fixture;

test('M5 rejects over-limit aggregate declarations at the submitted list pointer', function (string $kind, int $low, int $high, string $path): void {
    $valid = static function (int $count) use ($kind): array {
        $plan = Fixture::plan();
        $rows = $kind === 'bytes' && $count === 15 ? 16 : $count;
        for ($index = 0; $index < $rows; $index++) {
            $id = 1000 + $index;
            if ($kind === 'catalog') {
                $plan['catalog'][] = Fixture::change($id);
            } elseif ($kind === 'skips') {
                $plan['skips'][] = ['rowId' => uid($id), 'reason' => 'Synthetic skip'];
            } elseif ($kind === 'source rows') {
                if ($index === 0) {
                    $plan['collections'][] = ['id' => uid($id), 'sourceRef' => 'synthetic-collection', 'name' => 'Synthetic collection',
                        'sourceRevision' => '1', 'placeId' => uid(Fixture::ROOM)];
                } else {
                    $plan['observations'][] = ['id' => uid($id), 'collectionId' => uid(1000), 'sourceRef' => 'synthetic-'.$index,
                        'sourceRevision' => '1', 'sourceText' => (object) [], 'status' => 'photo-only', 'reviewedTargets' => []];
                }
            } elseif ($kind === 'media links') {
                $digest = str_repeat('d', 64);
                if ($index === 0) {
                    $plan['rooms'][] = Fixture::room(action: 'verify');
                    $plan['evidence'][] = ['digest' => $digest, 'bytes' => 1, 'mediaType' => 'image/png'];
                }
                if ($index < 500) {
                    $plan['evidenceLinks'][] = ['digest' => $digest, 'filename' => 'synthetic-'.$index.'.png', 'roomId' => uid(Fixture::ROOM)];
                } else {
                    $plan['media'][] = ['itemId' => uid($id), 'digest' => $digest, 'filename' => 'synthetic.png', 'role' => 'gallery'];
                }
            } elseif ($kind === 'targets across rooms') {
                $slot = intdiv($index, 600);
                $room = $slot === 0 ? Fixture::ROOM : Fixture::SECOND;
                $item = $id - $slot * 600;
                $row = Fixture::row($room);
                $row['key']['itemId'] = uid($item);
                $plan['rooms'][$slot] ??= Fixture::room($room);
                $plan['rooms'][$slot]['targets'][] = $row;
                if ($slot === 0) {
                    $plan['catalog'][] = Fixture::change($item);
                }
            } elseif ($kind === 'targets') {
                $row = Fixture::row();
                $row['key']['itemId'] = uid($id);
                $plan['rooms'][0] ??= Fixture::room();
                $plan['rooms'][0]['targets'][] = $row;
                // Keep catalog basis within its own bound so the room limit wins.
                if ($index < 1000) {
                    $plan['catalog'][] = Fixture::change($id);
                }
            } else {
                $digest = str_pad(dechex($index), 64, '0', STR_PAD_LEFT);
                $plan['rooms'][0] ??= Fixture::room(action: 'verify');
                $plan['evidence'][] = ['digest' => $digest, 'bytes' => $kind === 'bytes'
                    ? ($index < 16 ? 16 * 1024 * 1024 - ($count === 15 && $index === 15 ? 1 : 0) : 1)
                    : 1, 'mediaType' => 'image/png'];
                $plan['evidenceLinks'][] = ['digest' => $digest, 'filename' => 'synthetic.png', 'roomId' => uid(Fixture::ROOM)];
            }
        }

        return $plan;
    };
    foreach ([$low, $high] as $count) {
        $object = Wire::parse(Wire::canonical($valid($count)));
        expect(IntakeInput::parse($object, false))->toBeInstanceOf(IntakeInput::class);
    }
    expect(fn () => IntakeInput::parse(Wire::parse(Wire::canonical($valid($high + 1))), false))
        ->toThrow(function (ApiError $error) use ($path): void {
            expect($error->error)->toBe('LIMIT')->and($error->field)->toBe($path);
        });
})->with([
    'catalog' => ['catalog', 999, 1000, '/catalog'],
    'targets' => ['targets', 999, 1000, '/rooms/0/targets'],
    'targets across rooms' => ['targets across rooms', 999, 1000, '/rooms/1/targets'],
    'source rows' => ['source rows', 999, 1000, '/observations'],
    'media links' => ['media links', 999, 1000, '/media'],
    'skips' => ['skips', 999, 1000, '/skips'],
    'evidence' => ['evidence', 255, 256, '/evidence'],
    'summed bytes' => ['bytes', 15, 16, '/evidence'],
]);

test('M5 validates the inclusive image pixel ceiling before decoding', function (): void {
    $f = new Fixture;
    $chunk = static fn (string $name, string $bytes): string => pack('N', strlen($bytes)).$name.$bytes.pack('N', crc32($name.$bytes));
    foreach ([4999, 5000, 5001] as $height) {
        // A 1-bit grayscale raster exercises actual decoding below and at the
        // limit without needing an uncompressed fixture on disk.
        $image = "\x89PNG\r\n\x1a\n".$chunk('IHDR', pack('NNCCCCC', 10000, $height, 1, 0, 0, 0, 0))
            .$chunk('IDAT', gzcompress(str_repeat("\0", 1251 * $height))).$chunk('IEND', '');
        $result = $f->send('/evidence', $image, ['Content-Type' => 'image/png', 'X-Content-Sha256' => hash('sha256', $image)]);
        if ($height <= 5000) {
            expect(data($result)['bytes'])->toBe(strlen($image));
        } else {
            assertError($result, 413, 'LIMIT');
        }
    }
});

test('M5 applies the network quota across multiple valid tokens with an independent minute reset', function (): void {
    $f = new Fixture;
    $headers = ['X-P3A-Source-IP' => '198.19.254.55', 'X-P3A-Clock' => '2026-10-15T16:07:01.000000Z'];
    for ($credential = 0; $credential < 3; $credential++) {
        if ($credential > 0) {
            $f->token = $f->issue();
        }
        for ($request = 0; $request < 100; $request++) {
            data($f->send('/basis', Fixture::basis(), $headers), 200);
        }
    }
    $full = $f->send('/basis', Fixture::basis(), array_replace($headers, ['X-P3A-Source-IP' => '198.19.254.182']));
    assertError($full, 429, 'THROTTLED');
    expect($full[2])->toContain('Retry-After: 59');
    data($f->send('/basis', Fixture::basis(), array_replace($headers, ['X-P3A-Clock' => '2026-10-15T16:08:00.000000Z'])), 200);
    data($f->send('/basis', Fixture::basis(), array_replace($headers, ['X-P3A-Source-IP' => '198.19.255.55'])), 200);
});
