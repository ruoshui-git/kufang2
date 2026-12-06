<?php

namespace App\Domain\Print;

use RuntimeException;
use Symfony\Component\Process\Process;

final class PdfRenderer
{
    /** @param array<array-key, mixed> $document */
    public static function render(array $document): string
    {
        $process = new Process(['/usr/bin/python3', __DIR__.'/render.py']);
        $process->setTimeout(75);
        $process->setInput(json_encode($document, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $written = 0;
        $process->run(static function (string $type, string $chunk) use ($process, &$written): void {
            if ($type === Process::OUT) {
                $written += strlen($chunk);
            }
            if ($written > 24 * 1024 * 1024) {
                $process->stop(0);
                throw new RuntimeException('PDF output exceeded worker limit');
            }
        });
        $bytes = $process->getOutput();
        if (! $process->isSuccessful() || ! str_starts_with($bytes, '%PDF-')) {
            throw new RuntimeException('PDF rendering failed');
        }

        return $bytes;
    }
}
