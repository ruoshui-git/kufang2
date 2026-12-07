<?php

$root = $_SERVER['argv'][1];
$mounts = @file('/proc/self/mountinfo');
if ($mounts === false || ! array_any($mounts, static fn (string $line): bool => (explode(' ', $line, 6)[4] ?? null) === $root)
    || ! is_readable($root)) {
    exit(1);
}
$cutoff = time() - 60;
foreach (glob($root.'/.ready-*', GLOB_NOSORT) ?: [] as $stale) {
    if (preg_match('/\A\.ready-[0-9a-f]{32}\z/', basename($stale)) !== 1) {
        continue;
    }
    $stat = @lstat($stale);
    if ($stat !== false && ($stat['mode'] & 0170000) === 0100000 && $stat['mtime'] < $cutoff) {
        @unlink($stale);
    }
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
