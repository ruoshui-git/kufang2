<?php

namespace App\Console;

use App\Domain\Access\AccountLifecycle;
use App\Domain\Access\Session;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Wire;
use Illuminate\Console\Command;
use Throwable;

final class AccountCreateCommand extends Command
{
    protected $signature = 'kufang:account-create {--login=} {--reason=} {--first-admin : Bootstrap the first administrator on an empty installation}';

    protected $description = 'Create an account with a password supplied as one line on stdin';

    public function handle(AccountLifecycle $lifecycle): int
    {
        try {
            ApiError::require(config('database.connections.pgsql.username') === 'kufang_operator'
                && (string) config('database.connections.pgsql.password') !== '', 'FORBIDDEN');
            $login = Wire::normalize($this->option('login'), 'query', '/login');
            $reason = Wire::normalize($this->option('reason'), 'reason');
            // A 128-scalar UTF-8 password is at most 512 bytes, plus the line delimiter.
            $line = fgets(STDIN, 514);
            ApiError::require($line !== false, 'INVALID_FIELD', '/password');
            $password = str_ends_with($line, "\n") ? substr($line, 0, -1) : $line;
            $hash = Session::hash(Wire::normalize($password, 'text', '/password'));
            $account = $lifecycle->create($login, $reason, $hash, (bool) $this->option('first-admin'));
            if ($account === null) {
                fwrite(STDERR, "First administrator requires an empty account table\n");

                return self::FAILURE;
            }
            $this->line($account);

            return self::SUCCESS;
        } catch (ApiError $error) {
            fwrite(STDERR, $error->error.PHP_EOL);
        } catch (Throwable) {
            fwrite(STDERR, "Operation failed\n");
        }

        return self::FAILURE;
    }
}
