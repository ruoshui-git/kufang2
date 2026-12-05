<?php

namespace App\Domain\Commissioning;

use App\Domain\Access\Access;
use App\Domain\Places\Places;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Store;

final class GoLiveQueries
{
    public function __construct(private readonly Store $store, private readonly Access $access) {}

    /** @return array{room: array<array-key, mixed>, hasOpening: bool, canGoLive: bool} */
    public function status(string $id): array
    {
        $scope = $this->scope($id);
        ApiError::require($this->readable($scope) && $this->access->places[$id]->kind === 'room', 'NOT_FOUND');

        $places = new Places($this->store, $this->access);

        return [
            'room' => $places->place($id) + ['codePath' => $places->codePath($id)],
            'hasOpening' => $this->store->table('opening_revision')->where('room_id', $id)->exists(),
            'canGoLive' => $this->permitted($id, $scope),
        ];
    }

    /** @return list<string> */
    public function linkIds(): array
    {
        $ids = [];
        foreach ($this->access->places as $id => $place) {
            if ($place->phase !== 'commissioning') {
                continue;
            }
            $scope = $this->scope($id);
            if ($this->readable($scope) && $this->permitted($id, $scope)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /** @return list<string> */
    private function scope(string $id): array
    {
        return array_values(array_unique([$id, ...$this->access->descendants($id, storable: true, eligible: true)]));
    }

    /** @param list<string> $scope */
    private function readable(array $scope): bool
    {
        return array_all($scope, $this->access->placeVisible(...));
    }

    /** @param list<string> $scope */
    private function permitted(string $id, array $scope): bool
    {
        return $this->access->places[$id]->phase === 'commissioning' && $this->access->active($id)
            && array_all($scope, fn (string $place) => $this->access->mode('commission', $place) === 'direct');
    }
}
