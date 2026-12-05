<?php

namespace App\Testing;

use App\Domain\Media\Media;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Wire;
use Illuminate\Console\Command;

final class TestMediaCommand extends Command
{
    protected $signature = 'kufang:test-media {path : read, remove, or restore} {digest}';

    protected $description = 'Control staged bytes in a disposable test profile';

    public function handle(): int
    {
        try {
            $digest = Wire::normalize($this->argument('digest'), 'digest');
            $path = Media::ROOT.'/'.$digest;
            match ($this->argument('path')) {
                'read' => ApiError::require(is_file($path) && readfile($path) !== false, 'NOT_FOUND'),
                'remove' => ApiError::require(is_file($path) && unlink($path), 'NOT_FOUND'),
                'restore' => $this->restore($digest),
                default => throw new ApiError('INVALID_FIELD'),
            };

            return self::SUCCESS;
        } catch (ApiError $error) {
            fwrite(STDERR, $error->error.PHP_EOL);

            return self::FAILURE;
        }
    }

    private function restore(string $digest): void
    {
        $bytes = stream_get_contents(STDIN, 16 * 1024 * 1024 + 1);
        ApiError::require($bytes !== false && strlen($bytes) <= 16 * 1024 * 1024
            && hash_equals($digest, hash('sha256', $bytes)), 'INVALID_FIELD');
        Media::durable($bytes, $digest);
    }
}
