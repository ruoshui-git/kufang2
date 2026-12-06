<?php

namespace App\Domain\Media;

use GdImage;
use RuntimeException;

final class ImageOrientation
{
    public static function read(string $bytes, string $type): int
    {
        $tiff = match ($type) {
            'image/jpeg' => self::jpegExif($bytes),
            'image/png' => self::pngExif($bytes),
            'image/webp' => self::webpExif($bytes),
            default => null,
        };
        if ($tiff === null || strlen($tiff) < 8) {
            return 1;
        }
        $order = substr($tiff, 0, 2);
        if ($order !== 'II' && $order !== 'MM') {
            return 1;
        }
        [$short, $long] = $order === 'II' ? ['v', 'V'] : ['n', 'N'];
        $offset = unpack($long, $tiff, 4)[1];
        if (unpack($short, $tiff, 2)[1] !== 42 || $offset < 8 || $offset > strlen($tiff) - 2) {
            return 1;
        }
        $count = unpack($short, $tiff, $offset)[1];
        $start = $offset + 2;
        for ($index = 0; $index < $count && $start <= strlen($tiff) - 12; $index++, $start += 12) {
            if (unpack($short, $tiff, $start)[1] === 274 && unpack($short, $tiff, $start + 2)[1] === 3
                && unpack($long, $tiff, $start + 4)[1] === 1) {
                $value = unpack($short, $tiff, $start + 8)[1];

                return $value >= 1 && $value <= 8 ? $value : 1;
            }
        }

        return 1;
    }

    private static function jpegExif(string $bytes): ?string
    {
        $offset = 2;
        while ($offset <= strlen($bytes) - 4 && $bytes[$offset] === "\xff") {
            $type = ord($bytes[$offset + 1]);
            if ($type === 0xFF) {
                $offset++;

                continue;
            }
            if ($type === 0xDA || $type === 0xD9) {
                return null;
            }
            $length = unpack('n', $bytes, $offset + 2)[1];
            if ($length < 2 || $length > strlen($bytes) - $offset - 2) {
                return null;
            }
            if ($type === 0xE1 && $length >= 8 && substr($bytes, $offset + 4, 6) === "Exif\0\0") {
                return substr($bytes, $offset + 10, $length - 8);
            }
            $offset += $length + 2;
        }

        return null;
    }

    private static function pngExif(string $bytes): ?string
    {
        $offset = 8;
        while ($offset <= strlen($bytes) - 12) {
            $length = unpack('N', $bytes, $offset)[1];
            if ($length > strlen($bytes) - $offset - 12) {
                return null;
            }
            if (substr($bytes, $offset + 4, 4) === 'eXIf') {
                return substr($bytes, $offset + 8, $length);
            }
            $offset += $length + 12;
        }

        return null;
    }

    private static function webpExif(string $bytes): ?string
    {
        $offset = 12;
        while ($offset <= strlen($bytes) - 8) {
            $length = unpack('V', $bytes, $offset + 4)[1];
            if ($length > strlen($bytes) - $offset - 8) {
                return null;
            }
            if (substr($bytes, $offset, 4) === 'EXIF') {
                $tiff = substr($bytes, $offset + 8, $length);

                return str_starts_with($tiff, "Exif\0\0") ? substr($tiff, 6) : $tiff;
            }
            $offset += 8 + $length + $length % 2;
        }

        return null;
    }

    public static function apply(GdImage $image, int $orientation): GdImage
    {
        if (in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($image, $orientation === 4 ? IMG_FLIP_VERTICAL : IMG_FLIP_HORIZONTAL);
        }
        $angle = match ($orientation) {
            3 => 180,
            5, 8 => 90,
            6, 7 => -90,
            default => 0,
        };
        if ($angle === 0) {
            return $image;
        }
        $rotated = imagerotate($image, $angle, 0x7F000000);
        if ($rotated === false) {
            throw new RuntimeException('Unable to orient preview');
        }
        imagesavealpha($rotated, true);

        return $rotated;
    }
}
