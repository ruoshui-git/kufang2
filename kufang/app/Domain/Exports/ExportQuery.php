<?php

namespace App\Domain\Exports;

use App\Domain\Access\Access;
use App\Domain\Reports\ReportAccess;
use App\Domain\Reports\ReportBrowse;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Store;
use App\Domain\Stock\WriteScope;

final class ExportQuery
{
    public const VIEWS = 'stock|expiry|locations|damage|loans|movements|counts|activities|reconciliation';

    public const OPERATOR_PROJECTION = 2;

    private const DISPLAY_ONLY_COLUMNS = ['remainingDays'];

    /** @param array<string,mixed> $raw
     * @return array<string,mixed>
     */
    public static function normalize(string $view, array $raw, bool $http = false, string $path = ''): array
    {
        try {
            $query = $http ? ReportBrowse::httpQuery($view, $raw) : ReportBrowse::normalize($view, $raw);
        } catch (ApiError $error) {
            throw new ApiError($error->error, $error->field === null && $path === '' ? null : $path.$error->field);
        }
        if (($query['profile'] ?? null) === 'operator') {
            $displayOnly = array_intersect($query['columns'], self::DISPLAY_ONLY_COLUMNS);
            if ($displayOnly !== []) {
                ApiError::require(! isset($raw['columns']), 'INVALID_FIELD', $path.'/columns/'.array_key_first($displayOnly));
                $query['columns'] = array_values(array_diff_key($query['columns'], $displayOnly));
            }
        }

        return $query;
    }

    /** @param array<string,mixed> $query
     * @return array<string,mixed>
     */
    public static function singleRoot(array $query, string $path = ''): array
    {
        if (isset($query['placeIds'])) {
            ApiError::require(count($query['placeIds']) === 1, 'INVALID_FIELD', $path.'/placeIds');
            [$query['placeId']] = $query['placeIds'];
            unset($query['placeIds']);
        }

        return $query;
    }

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
            foreach ($query['categoryIds'] ?? [] as $category) {
                $scope->master('category', $category);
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
        $operator = ($input['query']['profile'] ?? null) === 'operator';
        $dependencies = null;
        if ($all) {
            $scope['maxRows'] = $admission ? self::maxRows('csv') : self::maxRows($input['format']);
            $scope['rowMode'] = $admission ? 'sources' : 'export';
            $scope['collectItems'] = $input['archive']['includeAttachments'] ?? false;
            $scope['textLimit'] = $input['format'] === 'pdf' ? ExportFiles::PDF_BYTES : ExportFiles::TABLE_BYTES;
            if ($operator || ExportReadDependencies::needsSearchEvidence($input['view'], $input['query'])
                || ExportReadDependencies::needsTraceProjection($input['view'], $input['query'])) {
                $dependencies = new ExportReadDependencies($store, $access, $input['view'], $input['query']);
                $scope['observeRow'] = $dependencies->observe(...);
            }
        }
        $result = ReportBrowse::result($store, $access, $input['view'], $input['query'], $now, $scope, $all, $spillPath);
        if ($dependencies !== null) {
            $result['catalogDependency'] = $dependencies->catalogRead();
            $result['readPlaceDependencies'] = $dependencies->readPlaces();
            if (! $operator && ExportReadDependencies::needsSearchEvidence($input['view'], $result['query'])) {
                $result['readPlacesTracked'] = true;
            }
            if (ExportReadDependencies::tracksSearchRequirements($input['view'], $result['query'])) {
                $result['searchRequirementsTracked'] = true;
                $result['searchRequirements'] = $dependencies->searchRequirements();
            }
            if (ExportReadDependencies::needsTraceProjection($input['view'], $result['query'])) {
                $result['traceProjection'] = $dependencies->traceProjection();
            }
            if (ExportReadDependencies::needsTraceEvidence($result['query'])) {
                // Keep the D-087 presence check for text trace searches.
                $result['traceTargets'] = ['lots' => [], 'units' => []];
            }
        }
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
        if ($operator && ! $all) {
            $result['formatLimits'] = ['xlsx' => self::maxRows('xlsx'), 'csv' => self::maxRows('csv'), 'pdf' => self::maxRows('pdf')];
            $result['scopeNarrower'] = self::scopeNarrower($store, $access, $input['view'], $result, $scope, $now);
        }

        return $result;
    }

    /** @param array<string, mixed> $result
     * @param  array<string, mixed>  $scope
     */
    private static function scopeNarrower(Store $store, Access $access, string $view, array $result, array $scope, string $now): bool
    {
        $query = $result['query'];
        $readable = new ReportAccess($store, $access, $now);
        if (array_diff($readable->places($query), $scope['places']) !== []) {
            return true;
        }
        if (! in_array($view, ['movements', 'loans', 'counts', 'activities'], true)) {
            return false;
        }
        $restrictedDocuments = array_diff($readable->eligiblePlaces(null), $scope['documentPlaces']) !== [];
        $restrictedActivities = ! $scope['globalReport'] && $access->mode('manage_people') === 'direct';
        if (! $restrictedDocuments && ! $restrictedActivities) {
            return false;
        }

        $export = new ReportAccess($store, $access, $now, $scope);

        return ReportBrowse::exceedsExportScope($store, $access, $readable, $export, $view, $query, $result['asOf'], $result['totals']);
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
