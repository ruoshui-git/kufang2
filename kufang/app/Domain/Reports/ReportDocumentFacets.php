<?php

namespace App\Domain\Reports;

final class ReportDocumentFacets
{
    /** @var array<string,array<string,true>> */
    private array $documents = [];

    public function __construct(private readonly string $view) {}

    /** @param array<string,mixed> $row */
    public function add(array $row): void
    {
        if (isset($row['_facet'])) {
            $this->documents[$row['_facet']][$row['recordId']] = true;
        }
    }

    /** @return array<string,list<array{key:string,count:string}>>|object */
    public function result(): array|object
    {
        $keys = match ($this->view) {
            'movements' => ['kinds', explode('|', ReportColumns::KINDS)],
            'loans' => ['states', ['outstanding', 'settled']],
            default => null,
        };
        if ($keys === null) {
            return (object) [];
        }
        [$name, $options] = $keys;

        return [$name => array_map(fn (string $key): array => [
            'key' => $key, 'count' => (string) count($this->documents[$key] ?? []),
        ], $options)];
    }
}
