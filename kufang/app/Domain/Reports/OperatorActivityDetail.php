<?php

namespace App\Domain\Reports;

use App\Domain\Access\Access;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;

final class OperatorActivityDetail
{
    public function __construct(
        private readonly Store $store,
        private readonly Access $access,
        private readonly ReportAccess $visibility,
        private readonly string $now,
    ) {}

    /** @param array<string,mixed> $raw
     * @return array<string,mixed>
     */
    public function read(string $id, array $raw): array
    {
        $filter = Wire::normalize((object) $raw, ['placeId' => '?uuid', 'from' => '?date', 'through' => '?date'] + ReportQuery::CUTOFF_SELECTORS);
        ReportQuery::validateCutoffSelectors($filter);
        ApiError::require(! isset($filter['from'], $filter['through']) || $filter['from'] <= $filter['through'], 'INVALID_FIELD', '/through');
        $this->visibility->authorize('activities', $filter + ['activityId' => $id]);
        $scope = $this->visibility->activity($id);
        ApiError::require($scope !== null && $this->visibility->activityInPlaces($scope, $filter), 'NOT_FOUND');
        $activity = $this->store->table('activity as a')->join('activity_type as t', 't.id', '=', 'a.type_id')
            ->where('a.id', $id)->first(['a.*', 't.label as type_label']);
        ApiError::require($activity !== null && (! isset($filter['from'], $activity->ends_on) || $activity->ends_on >= $filter['from'])
            && (! isset($filter['through'], $activity->starts_on) || $activity->starts_on <= $filter['through']), 'NOT_FOUND');

        $asOf = ReportQuery::cutoff($filter, $this->now);
        $pin = ReportQuery::navigationCutoff($filter, $asOf);
        $query = array_diff_key($filter, ReportQuery::CUTOFF_SELECTORS) + ['profile' => 'operator', 'activityId' => $id] + $pin;
        $loans = $query + ['state' => 'outstanding'];
        $movements = ReportBrowse::result($this->store, $this->access, 'movements', $query + ['limit' => 1], $this->now, thumbnails: false);
        $outstanding = ReportBrowse::result($this->store, $this->access, 'loans', $loans + ['limit' => 1], $this->now, thumbnails: false);
        $kinds = [];
        foreach ($movements['operator']['facets']['kinds'] as $facet) {
            $kinds[] = ['kind' => $facet['key'], 'count' => $facet['count'], 'href' => self::href('movements', $query + ['kind' => $facet['key']])];
        }

        return [
            'activity' => ['id' => $id, 'version' => $activity->version, 'label' => $activity->label,
                'typeId' => $activity->type_id, 'typeLabel' => $activity->type_label,
                'startsOn' => $activity->starts_on, 'endsOn' => $activity->ends_on, 'archived' => $activity->archived],
            'asOf' => $asOf,
            'restrictions' => ReportRestrictions::list($this->store, $this->access, 'activities',
                $filter + ['activityId' => $id], $asOf, $pin !== [], false),
            'movementKinds' => $kinds,
            'outstandingLoans' => [
                'recordCount' => $outstanding['totals']['recordCount'], 'totals' => $outstanding['totals'],
                'href' => self::href('loans', $loans),
            ],
            'links' => [
                ['label' => '查看流动记录', 'href' => self::href('movements', $query)],
                ['label' => '查看借用记录', 'href' => self::href('loans', $query + ['state' => 'all'])],
            ],
        ];
    }

    /** @param array<string,mixed> $query */
    private static function href(string $view, array $query): string
    {
        if (! isset($query['from']) && ! isset($query['through'])) {
            $query['periodMode'] = 'explicit';
        }

        return '/browse/'.$view.'?'.http_build_query($query, encoding_type: PHP_QUERY_RFC3986);
    }
}
