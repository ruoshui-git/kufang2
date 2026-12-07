<?php

namespace App\Domain\Shared;

use RuntimeException;

final class BoundedProcess
{
    /**
     * Run blocking work in a separate process group. PHP 8.5 releases a proc
     * resource with WNOHANG unless proc_close() is called explicitly.
     *
     * @param  list<string>  $command
     * @return array{status:int, output:string}|null Null means deadline expired.
     */
    public static function run(array $command, int $expires, int $outputLimit, ?callable $tick = null): ?array
    {
        if (hrtime(true) >= $expires) {
            return null;
        }
        $process = proc_open(['/usr/bin/setsid', ...$command],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        if ($process === false) {
            throw new RuntimeException('Cannot start bounded process');
        }
        $pipe = $pipes[1];
        stream_set_blocking($pipe, false);
        $output = '';
        $finished = false;
        try {
            while (($left = $expires - hrtime(true)) > 0) {
                if ($tick !== null) {
                    $tick();
                }
                $status = proc_get_status($process);
                $chunk = fread($pipe, 65536);
                if ($chunk === false) {
                    throw new RuntimeException('Cannot read bounded process result');
                }
                $output .= $chunk;
                if (strlen($output) > $outputLimit) {
                    throw new ApiError('LIMIT');
                }
                if (! $status['running'] && feof($pipe)) {
                    $finished = true;

                    return hrtime(true) < $expires ? ['status' => $status['signaled'] ? 128 + $status['termsig'] : $status['exitcode'],
                        'output' => $output] : null;
                }
                if ($chunk === '') {
                    usleep((int) max(1, min(5000, $left / 1000)));
                }
            }

            return null;
        } finally {
            if (! $finished) {
                $status = proc_get_status($process);
                // A format task may outlive its leader.
                @posix_kill(-$status['pid'], 9);
                if ($status['running']) {
                    proc_terminate($process, 9);
                }
            }
            fclose($pipe);
            // Do not wait for a child stuck in uninterruptible I/O.
        }
    }
}
