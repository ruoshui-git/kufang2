<?php

namespace App\Domain\Stock;

use stdClass;

final readonly class CommandResult
{
    /** @param array<string, mixed>|stdClass $data */
    public function __construct(public array|stdClass $data, public int $status, public bool $replayed = false) {}
}
