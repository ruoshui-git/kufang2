<?php

namespace App\Domain\Reports;

use App\Domain\Access\Access;
use App\Domain\Places\OperatorPlaces;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use stdClass;

final class ReportEndpointsProjection
{
    private readonly OperatorPlaces $places;

    public function __construct(Store $store, private readonly Access $access)
    {
        $this->places = new OperatorPlaces($store, $access);
    }

    /** @return array{role:string,placeId:?string,codePath:?string,label:?string,conditionFrom:?string,conditionTo:?string} */
    public function endpoint(string $role, ?string $place = null, ?string $from = null, ?string $to = null): array
    {
        return [
            'role' => $role, 'placeId' => $place, 'codePath' => $place === null ? null : $this->places->codePath($place),
            'label' => $place === null ? null : $this->access->places[$place]->label,
            'conditionFrom' => $from, 'conditionTo' => $to,
        ];
    }

    /** @param list<array{placeId:string,condition:string,incoming:bool}> $legs
     * @return array{sourcePlace:list<array<string,mixed>>,destinationPlace:list<array<string,mixed>>}
     */
    public function movement(stdClass $event, array $legs, ?stdClass $loan): array
    {
        $source = array_values(array_filter($legs, static fn ($leg) => ! $leg['incoming']));
        $destination = array_values(array_filter($legs, static fn ($leg) => $leg['incoming']));
        $from = $source[0]['condition'] ?? null;
        $to = $destination[0]['condition'] ?? null;
        $transition = count($source) === 1 && count($destination) === 1 && $from !== $to;
        $physical = fn (array $leg): array => $this->endpoint('place', $leg['placeId'],
            $transition ? $from : null, $transition ? $to : null);

        return [
            'sourcePlace' => $source === [] ? [$this->endpoint($this->missing($event, $loan, false))] : array_map($physical, $source),
            'destinationPlace' => $destination === [] ? [$this->endpoint($this->missing($event, $loan, true))] : array_map($physical, $destination),
        ];
    }

    private function missing(stdClass $event, ?stdClass $loan, bool $destination): string
    {
        if ($loan !== null && $loan->incoming === $destination) {
            return 'custody';
        }
        $reverse = $event->kind === 'reverse';
        $kind = $reverse ? $event->original_kind : $event->kind;
        $originalDestination = $reverse ? ! $destination : $destination;

        return match ($kind) {
            'receipt', 'opening_declaration', 'custody_recovery' => $originalDestination ? 'none' : 'outside',
            'issue', 'settle' => $originalDestination ? 'outside' : 'none',
            default => 'none',
        };
    }

    /** @param array<string,mixed> $endpoint
     * @return list<?string>
     */
    public static function identity(array $endpoint): array
    {
        return [$endpoint['role'], $endpoint['placeId'], $endpoint['conditionFrom'], $endpoint['conditionTo']];
    }

    /** @param list<array<string,mixed>> $endpoints
     * @return list<array<string,mixed>>
     */
    public static function ordered(array $endpoints): array
    {
        $distinct = [];
        foreach ($endpoints as $endpoint) {
            $distinct[Wire::canonical(self::identity($endpoint))] = $endpoint;
        }
        ksort($distinct, SORT_STRING);

        return array_values($distinct);
    }

    /** @param list<array<string,mixed>> $endpoints */
    public static function label(array $endpoints): string
    {
        $condition = ['fit' => '完好', 'damaged' => '损坏'];

        return implode('；', array_map(static function (array $endpoint) use ($condition): string {
            $label = match ($endpoint['role']) {
                'place' => implode(' ', array_unique([$endpoint['codePath'], $endpoint['label']])),
                'custody' => '借用保管',
                'outside' => '库外',
                default => '—',
            };
            if ($endpoint['conditionFrom'] !== null) {
                $label .= '（'.$condition[$endpoint['conditionFrom']].' → '.$condition[$endpoint['conditionTo']].'）';
            }

            return $label;
        }, $endpoints));
    }
}
