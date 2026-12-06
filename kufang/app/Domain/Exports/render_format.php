<?php

use App\Domain\Exports\ExportFormat;
use App\Domain\Shared\ApiError;

require dirname(__DIR__, 3).'/vendor/autoload.php';

// Leave enough space to report a PHP memory-limit exit to the parent.
$reserve = str_repeat(' ', 128 * 1024);
register_shutdown_function(static function () use (&$reserve): void {
    $reserve = '';
    $error = error_get_last();
    if (($error['type'] ?? null) === E_ERROR && str_contains($error['message'], 'Allowed memory size')) {
        exit(42);
    }
});

$arguments = $_SERVER['argv'] ?? [];
try {
    match ($arguments[2] ?? null) {
        'xlsx' => ExportFormat::workbook($arguments[1], ($arguments[3] ?? null) === '1'),
        'zip' => ExportFormat::archive($arguments[1]),
        default => throw new RuntimeException('Unknown export format process'),
    };
} catch (ApiError $error) {
    exit(match ($error->error) {
        'LIMIT' => 42,
        'FILE_REQUIRED' => 43,
        default => 1,
    });
}
