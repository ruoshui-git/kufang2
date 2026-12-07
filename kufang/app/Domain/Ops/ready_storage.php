<?php

$root = $_SERVER['argv'][1];
$mounts = @file('/proc/self/mountinfo');
if ($mounts === false || ! array_any($mounts, static fn (string $line): bool => (explode(' ', $line, 6)[4] ?? null) === $root)
    || ! is_readable($root)) {
    exit(1);
}
$probe = $root.'/.ready-'.bin2hex(random_bytes(16));
$handle = @fopen($probe, 'x+b');
if ($handle === false) {
    exit(1);
}
try {
    $writable = @fwrite($handle, 'ready') === 5 && @fflush($handle)
        && @rewind($handle) && @fread($handle, 5) === 'ready';
} finally {
    @fclose($handle);
    $removed = @unlink($probe);
}
exit($writable && $removed ? 0 : 1);
