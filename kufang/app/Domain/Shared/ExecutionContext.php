<?php

namespace App\Domain\Shared;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Http\Request;

class ExecutionContext
{
    public function __construct(protected readonly Store $store, protected readonly ?Request $request = null) {}

    public static function for(Store $store, ?Request $request = null): self
    {
        return app()->makeWith(self::class, ['store' => $store, 'request' => $request]);
    }

    public function now(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(Wire::INSTANT);
    }

    public function sourceAddress(): string
    {
        return (string) $this->request?->server('REMOTE_ADDR');
    }

    public function option(string $name): ?string
    {
        return null;
    }

    public function gate(string $checkpoint): void {}

    public function cliGate(string $name, bool $inside = false): void {}

    public function fault(int $attempt): void {}
}
