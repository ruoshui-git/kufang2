<?php

namespace App\Domain\Intake;

use App\Domain\Shared\ApiError;
use App\Domain\Shared\Wire;
use App\Domain\Stock\Ledger;
use App\Http\CommandInput;
use stdClass;

final class TransactionInput
{
    public const BASIS = [
        'roomBasis' => ['list', ['roomId' => 'uuid', 'expectedRevision' => 'integer'], 32],
        'placeBasis' => ['list', ['placeId' => 'uuid', 'roomId' => 'uuid', 'expectedRevision' => 'integer'], 1000],
        'operations' => ['list', ['id' => 'uuid', 'kind' => 'recount|transfer|lot_issue', 'input' => 'body',
            'basisDigest' => '?digest'], 1000],
    ];

    public const COMMANDS = ['recount' => 'POST /counts', 'transfer' => 'POST /transfers', 'lot_issue' => 'POST /issues'];

    /** @param array<array-key, mixed> $plan
     * @return array<array-key, mixed>
     */
    public static function normalize(array &$plan, stdClass $body, string $base): array
    {
        $details = $seen = $places = [];
        $lines = $allocations = 0;
        ApiError::require($plan['operations'] !== [], 'INVALID_FIELD', $base.'/operations');
        foreach ($plan['operations'] as $index => &$operation) {
            $path = "$base/operations/$index";
            $id = $operation['id'];
            ApiError::require(! isset($seen[$id]), 'INVALID_FIELD', $path.'/id');
            $seen[$id] = true;
            ApiError::require($base === '' || $operation['basisDigest'] !== null, 'INVALID_FIELD', $path.'/basisDigest');
            $raw = $operation['input'];
            $command = self::COMMANDS[$operation['kind']];
            $schema = Wire::schema($command);
            if ($operation['kind'] === 'recount') {
                unset($schema['id']);
            }
            $operation['input'] = Wire::normalize($raw, $schema, $path.'/input');
            $input = $operation['input'];
            if ($operation['kind'] === 'lot_issue') {
                ApiError::require($input['purpose'] === 'distribution', 'INVALID_FIELD', $path.'/input/purpose');

            }
            $rowField = $operation['kind'] === 'recount' ? 'observations' : 'lines';
            $lines += count($input[$rowField]);
            ApiError::require($lines <= 1000, 'LIMIT', "$path/input/$rowField");
            foreach ($input['lines'] ?? [] as $lineIndex => $line) {
                $allocations += count($line['allocations']);
                ApiError::require($allocations <= 5000, 'LIMIT', "$path/input/lines/$lineIndex/allocations");
            }
            $operationPlaces = self::places($operation);
            $places += array_fill_keys($operationPlaces, true);
            $details[$id] = [
                'observations' => CommandInput::submittedIndices($command, $raw),
                'damage' => CommandInput::damageIndices($raw),
                'places' => $operationPlaces,
            ];
            foreach ($raw->observations ?? [] as $observationIndex => $row) {
                foreach ($row->damageFrom ?? [] as $damageIndex => $source) {
                    $details[$id]['damage']["/observations/$observationIndex/damageFrom"][$source->deltaId] = $damageIndex;
                }
            }
        }
        unset($operation);
        $leaves = array_fill_keys(array_column($plan['placeBasis'], 'placeId'), true);
        $rooms = array_fill_keys(array_column($plan['roomBasis'], 'roomId'), true);
        $owners = array_fill_keys(array_column($plan['placeBasis'], 'roomId'), true);
        ApiError::require($leaves == $places, 'INVALID_FIELD', $base.'/placeBasis');
        ApiError::require($rooms == $owners, 'INVALID_FIELD', $base.'/roomBasis');

        return $details;
    }

    /** @param array<array-key, mixed> $operation
     * @return list<string>
     */
    public static function places(array $operation): array
    {
        $input = $operation['input'];
        if ($operation['kind'] === 'recount') {
            return $input['placeIds'];
        }
        $places = array_values(array_unique(array_filter([...array_column($input['lines'], 'from'), ...array_column($input['lines'], 'to')])));
        sort($places, SORT_STRING);

        return $places;
    }

    /** @param array<array-key, mixed> $operation
     * @return list<array<array-key, mixed>>
     */
    public static function keys(array $operation): array
    {
        if ($operation['kind'] === 'recount') {
            return array_column($operation['input']['observations'], 'key');
        }
        $keys = [];
        foreach ($operation['input']['lines'] as $line) {
            foreach ($line['allocations'] as $allocation) {
                foreach (array_intersect_key($line, ['from' => true, 'to' => true]) as $place) {
                    $keys[] = Ledger::key($place, $line['itemId'], $allocation['lotId'], $allocation['unitId'], $line['condition']);
                }
            }
        }

        return $keys;
    }
}
