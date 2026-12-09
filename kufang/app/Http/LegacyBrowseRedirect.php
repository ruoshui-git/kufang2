<?php

namespace App\Http;

use App\Domain\Reports\OperatorReportQuery;
use App\Domain\Reports\ReportColumns;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Wire;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\RedirectResponse;

final class LegacyBrowseRedirect
{
    /** @param  'stock'|'movements'|'loans'|'damage'  $view */
    public static function to(Request $request, string $view): RedirectResponse
    {
        $raw = InventoryQueries::query($request);
        $rules = ['placeId' => 'uuid'] + match ($view) {
            'stock' => ['itemId' => 'uuid', 'lotId' => 'uuid', 'unitId' => 'uuid', 'asOf' => 'instant',
                'sort' => 'itemCode|itemName', 'direction' => 'asc|desc', 'q' => 'text'],
            'movements' => ['kind' => ReportColumns::KINDS],
            'loans' => ['memberId' => 'uuid', 'activityId' => 'uuid', 'status' => 'outstanding|settled|all'],
            'damage' => ['itemId' => 'uuid'],
        };
        $query = ['profile' => 'operator'];
        foreach ($rules as $key => $rule) {
            if (! is_string($raw[$key] ?? null)) {
                continue;
            }
            try {
                $value = Wire::normalize($raw[$key], $rule);
                if ($key === 'q') {
                    $value = OperatorReportQuery::search($value, '/q');
                }
            } catch (ApiError) {
                continue;
            }
            if ($value !== null) {
                $query[$key === 'status' ? 'state' : $key] = $value;
            }
        }
        if ($view === 'stock') {
            if (! isset($query['sort'])) {
                unset($query['direction']);
            }
            if (isset($query['q'])) {
                $query['searchFields'] = 'item';
            }
            foreach (['placeId' => 'locationDetail', 'lotId' => 'lotDetail', 'unitId' => 'serialDetail'] as $key => $detail) {
                if (isset($query[$key])) {
                    $query[$detail] = 'true';
                }
            }
        } elseif ($view === 'damage') {
            $query += ['locationDetail' => 'true', 'lotDetail' => 'true'];
        } else {
            $query['layout'] = 'records';
        }

        return new RedirectResponse('/browse/'.$view.'?'.http_build_query($query, encoding_type: PHP_QUERY_RFC3986));
    }
}
