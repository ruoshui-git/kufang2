<?php

use App\ApiError;
use App\Harness;
use App\Media;
use App\Session;
use App\Store;
use App\Wire;
use App\Worker;
use Illuminate\Contracts\Console\Kernel;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\ConsoleOutput;
use Symfony\Component\Console\Question\Question;

require __DIR__.'/../vendor/autoload.php';
(require __DIR__.'/../bootstrap/app.php')->make(Kernel::class)->bootstrap();

try {
    $command = $argv[1] ?? '';
    if ($command === 'test-media' && count($argv) === 4) {
        ApiError::require((bool) config('kufang.test_hooks'), 'FORBIDDEN');
        Media::inspect($argv[2], Wire::normalize($argv[3], 'digest'));
    } elseif ($command === 'worker-once' && count($argv) === 3) {
        (new Worker)->once(Wire::normalize($argv[2], 'event'));
    } elseif ($command === 'worker-heartbeat' && count($argv) === 4) {
        (new Worker)->heartbeat(Wire::normalize($argv[2], 'event'), Wire::normalize($argv[3], 'uuid'));
    } elseif (in_array($command, ['password-reset', 'account-disable', 'account-enable'], true)
        && count($argv) === 6 && $argv[2] === '--account' && $argv[4] === '--reason') {
        ApiError::require((string) config('database.connections.operator.password') !== '', 'FORBIDDEN');
        $account = Wire::normalize($argv[3], 'uuid');
        $reason = Wire::normalize($argv[5], 'reason');
        if ($command === 'password-reset') {
            $values = ['password_hash' => promptPasswordHash()];
        } else {
            $values = ['enabled' => $command === 'account-enable'];
        }
        $store = new Store('operator');
        $store->db->transaction(function () use ($store, $account, $reason, $command, $values): void {
            ApiError::require($store->table('account')->where('id', $account)->lockForUpdate()->first(['id']) !== null, 'NOT_FOUND');
            $sessions = $store->table('auth_session')->where('account_id', $account);
            if ($command !== 'account-enable') {
                $sessions->orderBy('token_digest')->lockForUpdate()->get(['token_digest']);
            }
            $store->table('account')->where('id', $account)->increment('auth_rev', 1, $values);
            if ($command !== 'account-enable') {
                $store->table('auth_session')->where('account_id', $account)->delete();
            }
            $store->table('audit')->insert([
                'actor_id' => null, 'at' => $store->db->raw('clock_timestamp()'),
                'object_type' => 'account', 'object_key' => $account, 'action' => str_replace('-', '_', $command),
                'evidence' => Wire::canonical(['operator' => $store->db->scalar('SELECT session_user'), 'reason' => $reason]),
            ]);
            if ($command === 'password-reset') {
                Harness::cli($store, 'P3B_RESET_GATE_BEFORE_COMMIT', true);
            }
        });
        fwrite(STDOUT, match ($command) {
            'password-reset' => "Password reset\n",
            'account-disable' => "Account disabled\n",
            'account-enable' => "Account enabled\n",
        });
    } else {
        fwrite(STDERR, "Invalid command or arguments\n");
        exit(2);
    }
} catch (ApiError $error) {
    fwrite(STDERR, $error->error.PHP_EOL);
    exit(1);
} catch (Throwable) {
    fwrite(STDERR, "Operation failed\n");
    exit(1);
}

function promptPasswordHash(): string
{
    $helper = new QuestionHelper;
    $input = new ArgvInput([]);
    $output = new ConsoleOutput;
    $prompt = static function (string $label) use ($helper, $input, $output): string {
        $question = (new Question($label))->setHidden(true)->setHiddenFallback(false)->setTrimmable(false);
        $answer = (string) $helper->ask($input, $output, $question);

        // The untrimmed response retains the terminal's line delimiter.
        return str_ends_with($answer, "\n") ? substr($answer, 0, -1) : $answer;
    };
    ApiError::require(stream_isatty(STDIN), 'FORBIDDEN');
    $terminal = exec('stty -g < /dev/tty 2>/dev/null', result_code: $status);
    ApiError::require($status === 0 && $terminal !== false && $terminal !== '', 'FORBIDDEN');
    // Disable echo before printing a prompt. Symfony can print it before
    // setting the TTY mode, and a fast PTY caller may answer immediately.
    exec('stty -echo < /dev/tty 2>/dev/null', result_code: $status);
    ApiError::require($status === 0, 'FORBIDDEN');
    try {
        $password = $prompt('New password: ');
        $confirmation = $prompt('Repeat password: ');
    } finally {
        exec('stty '.escapeshellarg($terminal).' < /dev/tty 2>/dev/null');
    }
    ApiError::require(hash_equals($password, $confirmation), 'INVALID_FIELD', '/password');
    unset($confirmation);

    return Session::hash($password);
}
