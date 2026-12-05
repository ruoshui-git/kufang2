<?php

namespace App\Console;

use App\Domain\Intake\Token;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Wire;
use Illuminate\Console\Command;
use Throwable;

final class IntakeTokenCommand extends Command
{
    public function __construct(private readonly bool $create)
    {
        $this->signature = $create
            ? 'kufang:intake-token-create {--account=} {--reason=} {--expires-at=}'
            : 'kufang:intake-token-revoke {--id=} {--reason=}';
        $this->description = 'Manage intake credentials through the operator database connection';
        parent::__construct();
    }

    public function handle(Token $tokens): int
    {
        try {
            ApiError::require(config('database.connections.pgsql.username') === 'kufang_operator'
                && (string) config('database.connections.pgsql.password') !== '', 'FORBIDDEN');
            $reason = Wire::normalize($this->input->getOption('reason'), 'reason');
            if ($this->create) {
                $account = Wire::normalize($this->input->getOption('account'), 'uuid');
                $expiry = Wire::normalize($this->input->getOption('expires-at'), '?instant');
                $this->line(Wire::canonical($tokens->issue($account, $reason, $expiry)));
            } else {
                $tokens->revoke(Wire::normalize($this->input->getOption('id'), 'uuid'), $reason);
                $this->line('Intake token revoked');
            }

            return self::SUCCESS;
        } catch (ApiError $error) {
            fwrite(STDERR, $error->error.PHP_EOL);
        } catch (Throwable) {
            fwrite(STDERR, "Operation failed\n");
        }

        return self::FAILURE;
    }
}
