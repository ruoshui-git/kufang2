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
    } elseif ($command === 'password-reset' && count($argv) === 6 && $argv[2] === '--account' && $argv[4] === '--reason') {
        $account = Wire::normalize($argv[3], 'uuid');
        $reason = Wire::normalize($argv[5], 'reason');
        $helper = new QuestionHelper;
        $input = new ArgvInput([]);
        $output = new ConsoleOutput;
        $prompt = static function (string $label) use ($helper, $input, $output): string {
            $question = (new Question($label))->setHidden(true)->setHiddenFallback(false)->setTrimmable(false);

            return (string) $helper->ask($input, $output, $question);
        };
        ApiError::require(stream_isatty(STDIN), 'FORBIDDEN');
        $password = $prompt('New password: ');
        ApiError::require(hash_equals($password, $prompt('Repeat password: ')), 'INVALID_FIELD', '/password');
        $hash = Session::hash($password);
        $store = new Store('operator');
        $store->db->transaction(function () use ($store, $account, $reason, $hash): void {
            ApiError::require($store->table('account')->where('id', $account)->lockForUpdate()->first() !== null, 'NOT_FOUND');
            $store->table('auth_session')->where('account_id', $account)->orderBy('token_digest')->lockForUpdate()->get();
            $operator = $store->db->scalar('SELECT session_user');
            $store->table('account')->where('id', $account)->increment('auth_rev', 1, ['password_hash' => $hash]);
            $store->table('auth_session')->where('account_id', $account)->delete();
            $store->table('audit')->insert([
                'actor_id' => null, 'at' => $store->db->raw('clock_timestamp()'),
                'object_type' => 'account', 'object_key' => $account, 'action' => 'password_reset',
                'evidence' => Wire::canonical(['operator' => $operator, 'reason' => $reason]),
            ]);
            Harness::cli($store, 'P3B_RESET_GATE_BEFORE_COMMIT', true);
        });
        fwrite(STDOUT, "Password reset\n");
    } else {
        fwrite(STDERR, "Invalid command or arguments\n");
        exit(2);
    }
} catch (ApiError $error) {
    fwrite(STDERR, $error->error.PHP_EOL);
    exit(1);
}
