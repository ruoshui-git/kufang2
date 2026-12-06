<?php

namespace App\Console;

use App\Domain\Shared\Wire;
use Illuminate\Console\Command;
use Minishlink\WebPush\VAPID;
use Throwable;

final class PushKeysGenerateCommand extends Command
{
    protected $signature = 'kufang:push-keys-generate {--output= : New private key-pair file}';

    protected $description = 'Generate a VAPID key pair in a new mode-0600 file';

    public function handle(): int
    {
        $path = $this->option('output');
        if (! is_string($path) || $path === '' || str_contains($path, "\0") || str_contains($path, '://')) {
            $this->error('Provide a new local path using --output.');

            return self::FAILURE;
        }
        // Exclusive creation handles symlinks, existing files and concurrent invocations.
        $mask = umask(0077);
        try {
            $file = @fopen($path, 'xb');
        } finally {
            umask($mask);
        }
        if ($file === false) {
            $this->error('Unable to create a new key file.');

            return self::FAILURE;
        }
        try {
            $metadata = fstat($file);
            if ($metadata === false || ($metadata['mode'] & 0777) !== 0600) {
                throw new \RuntimeException('The key file must be accessible only to its owner');
            }
            $bytes = Wire::canonical(VAPID::createVapidKeys()).PHP_EOL;
            if (fwrite($file, $bytes) !== strlen($bytes) || ! fflush($file) || ! fsync($file)) {
                throw new \RuntimeException('Incomplete key write');
            }
        } catch (Throwable) {
            fclose($file);
            @unlink($path);
            $this->error('Unable to write the key file.');

            return self::FAILURE;
        }
        fclose($file);
        $this->info('VAPID key file created.');

        return self::SUCCESS;
    }
}
