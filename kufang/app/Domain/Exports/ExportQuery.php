<?php

namespace App\Domain\Exports;

use App\Domain\Access\Access;
use App\Domain\Reports\ReportBrowse;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Store;
use App\Domain\Stock\WriteScope;

final class ExportQuery
{
    public const VIEWS = 'stock|expiry|locations|damage|loans|movements|counts|activities|reconciliation';

    /** @return array{places: list<string>, documentPlaces: list<string>, globalReport: bool} */
    public static function scope(Access $access, ?string $root): array
    {
        if ($root !== null) {
            $access->visiblePlace($root);
            ApiError::require($access->mode('report', $root) === 'direct', 'FORBIDDEN');
        }
        $places = array_values(array_filter($access->descendants($root), static fn (string $id): bool => self::canReport($access, $id)));
        ApiError::require($places !== [], 'FORBIDDEN');

        return [
            'places' => $places,
            'documentPlaces' => array_values(array_filter($access->descendants(null, storable: false),
                static fn (string $id): bool => self::canReport($access, $id))),
            'globalReport' => $access->mode('report') === 'direct',
        ];
    }

    public static function canReport(Access $access, string $place): bool
    {
        return $access->placeVisible($place) && $access->mode('report', $place) === 'direct';
    }

    public static function linked(): void
    {
        ApiError::require(class_exists(ReportBrowse::class), 'RETRYABLE');
    }

    /** @param list<array<string, mixed>> $inputs */
    public static function lockSelectors(Store $store, Access $access, array $inputs): void
    {
        $scope = new WriteScope($store, $access);
        $records = [];
        foreach ($inputs as $input) {
            $query = $input['query'];
            foreach (['itemId' => 'item', 'lotId' => 'lot', 'unitId' => 'tracked_unit',
                'memberId' => 'member', 'activityId' => 'activity', 'typeId' => 'activity_type'] as $field => $table) {
                $scope->master($table, $query[$field] ?? null);
            }
            if (isset($query['recordId'])) {
                $records[(string) $query['recordId']] = true;
            }
        }
        $scope->guardMasters();
        $records = array_keys($records);
        sort($records, SORT_NATURAL);
        foreach ($records as $id) {
            $store->guard('event', (string) $id, shared: true);
        }
    }

    /** @param array<string, mixed> $input */
    public static function authorize(Store $store, Access $access, array $input): void
    {
        self::linked();
        ReportBrowse::authorize($store, $access, $input['view'], $input['query']);
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $scope
     * @return array<string, mixed>
     */
    public static function result(Store $store, Access $access, array $input, array $scope, string $now, bool $all, bool $admission = false, ?string $spillPath = null): array
    {
        self::linked();
        if ($all) {
            $scope['maxRows'] = $admission ? self::maxRows('csv') : self::maxRows($input['format']);
            $scope['rowMode'] = $admission ? 'sources' : 'export';
            $scope['collectItems'] = $input['archive']['includeAttachments'] ?? false;
            $scope['textLimit'] = $input['format'] === 'pdf' ? ExportFiles::PDF_BYTES : ExportFiles::TABLE_BYTES;
        }
        $result = ReportBrowse::result($store, $access, $input['view'], $input['query'], $now, $scope, $all, $spillPath);
        if ($admission) {
            return $result;
        }
        if ($all) {
            ApiError::require(count($result['rows']) <= $scope['maxRows'] && (int) $result['totals']['rowCount'] <= $scope['maxRows'], 'LIMIT');
        }
        $restrictions = array_column($result['restrictions'], null, 'key');
        $scopeBytes = 0;
        $scopeLabels = [];
        foreach ($scope['places'] as $place) {
            $label = $access->places[$place]->label;
            $scopeBytes += strlen($label) + strlen('、');
            ApiError::require(! $all || $scopeBytes <= ExportFiles::PDF_BYTES, 'LIMIT');
            $scopeLabels[] = $label;
        }
        $restrictions['exportScope'] = ['key' => 'exportScope', 'label' => '可导出范围', 'value' => implode('、', $scopeLabels)];
        $result['restrictions'] = array_values($restrictions);

        return $result;
    }

    public static function maxRows(string $format): int
    {
        return match ($format) {
            'xlsx' => 5_000,
            'csv' => 50_000,
            'pdf' => 250,
            default => throw new ApiError('INTERNAL'),
        };
    }
}
