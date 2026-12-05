<?php

namespace App\Console;

use App\Domain\Access\AccountLifecycle;
use App\Domain\Access\Session;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Wire;
use Illuminate\Console\Command;
use Symfony\Component\Console\Question\Question;
use Throwable;

final class AccountLifecycleCommand extends Command
{
    public function __construct(private readonly string $operation)
    {
        $this->signature = "kufang:$operation {--account=} {--reason=}";
        $this->description = 'Manage an account through the operator database connection';
        parent::__construct();
    }

    public function handle(AccountLifecycle $lifecycle): int
    {
        try {
            ApiError::require(config('database.connections.pgsql.username') === 'kufang_operator'
                && (string) config('database.connections.pgsql.password') !== '', 'FORBIDDEN');
            $account = Wire::normalize($this->option('account'), 'uuid');
            $reason = Wire::normalize($this->option('reason'), 'reason');
            $hash = $this->operation === 'password-reset' ? $this->promptPasswordHash() : null;
            $lifecycle->execute($this->operation, $account, $reason, $hash);
            $this->line(match ($this->operation) {
                'password-reset' => 'Password reset',
                'account-disable' => 'Account disabled',
                'account-enable' => 'Account enabled',
            });

            return self::SUCCESS;
        } catch (ApiError $error) {
            fwrite(STDERR, $error->error.PHP_EOL);
        } catch (Throwable) {
            fwrite(STDERR, "Operation failed\n");
        }

        return self::FAILURE;
    }

    private function promptPasswordHash(): string
    {
        ApiError::require(stream_isatty(STDIN), 'FORBIDDEN');
        $terminal = exec('stty -g < /dev/tty 2>/dev/null', result_code: $status);
        ApiError::require($status === 0 && $terminal !== false && $terminal !== '', 'FORBIDDEN');
        // Disable echo before displaying the first prompt for fast PTY clients.
        exec('stty -echo < /dev/tty 2>/dev/null', result_code: $status);
        ApiError::require($status === 0, 'FORBIDDEN');
        try {
            $password = $this->readSecret('New password: ');
            $confirmation = $this->readSecret('Repeat password: ');
        } finally {
            exec('stty '.escapeshellarg($terminal).' < /dev/tty 2>/dev/null');
        }
        ApiError::require(hash_equals($password, $confirmation), 'INVALID_FIELD', '/password');

        return Session::hash($password);
    }

    private function readSecret(string $prompt): string
    {
        $question = (new Question($prompt))->setHidden(true)->setHiddenFallback(false)->setTrimmable(false);
        $answer = (string) $this->output->askQuestion($question);

        return str_ends_with($answer, "\n") ? substr($answer, 0, -1) : $answer;
    }
}
