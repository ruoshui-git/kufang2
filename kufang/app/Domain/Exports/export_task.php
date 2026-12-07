<?php

use App\Domain\Exports\ExportDeadline;
use App\Domain\Exports\ExportFiles;
use App\Domain\Exports\ExportWork;
use App\Domain\Jobs\Worker;
use App\Domain\Shared\ApiError;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\LostConnectionException;

require dirname(__DIR__, 3).'/vendor/autoload.php';

// A hard PHP memory ceiling must leave enough reserve to report LIMIT.
$reserve = str_repeat(' ', 128 * 1024);
register_shutdown_function(static function () use (&$reserve): void {
    $reserve = '';
    $error = error_get_last();
    if (($error['type'] ?? null) === E_ERROR && str_contains($error['message'], 'Allowed memory size')) {
        exit(42);
    }
});

$app = require dirname(__DIR__, 3).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
[, $expires, $action, $id, $generation] = $_SERVER['argv'];
$deadline = new ExportDeadline(expires: (int) $expires);
try {
    $deadline->remaining();
    $result = match ($action) {
        'prepare' => ExportWork::prepare(new Worker(explicit: $_SERVER['argv'][7] === '1'),
            $_SERVER['argv'][5], $_SERVER['argv'][6], $id, $generation, $deadline),
        'durable' => ExportWork::durable($id, $generation, $deadline),
        'cleanup' => ExportFiles::discard($id, $generation, $deadline, $_SERVER['argv'][5] === '1'),
        default => throw new LogicException('Unknown export task'),
    };
    echo json_encode(['result' => $result], JSON_THROW_ON_ERROR);
} catch (ApiError $error) {
    echo json_encode(['error' => $error->error], JSON_THROW_ON_ERROR);
} catch (PDOException|LostConnectionException $error) {
    $code = match (true) {
        $deadline->wasExceeded($error), ($error->errorInfo[1] ?? null) === 13 => 'LIMIT', // SQLITE_FULL
        default => 'RETRYABLE',
    };
    echo json_encode(['error' => $code], JSON_THROW_ON_ERROR);
} catch (Throwable) {
    echo '{"error":"INTERNAL"}';
}
