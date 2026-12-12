<?php

namespace App\Http\M4;

use App\Domain\Access\Access;
use App\Domain\Places\OperatorPlaces;
use App\Domain\Reports\OperatorActivityDetail;
use App\Domain\Reports\OperatorDashboard;
use App\Domain\Reports\OperatorLoanHistory;
use App\Domain\Reports\ReportAccess;
use App\Domain\Reports\ReportBrowse;
use App\Domain\Reports\ReportDashboard;
use App\Domain\Reports\SavedViews;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use App\Domain\Stock\CommandResult;
use App\Http\InventoryQueries;
use Illuminate\Http\Request;

final class ReportEndpoints
{
    public const READS = [
        'GET /dashboard', 'GET /browse/stock', 'GET /browse/expiry', 'GET /browse/locations',
        'GET /browse/damage', 'GET /browse/loans', 'GET /browse/movements', 'GET /browse/counts',
        'GET /browse/activities', 'GET /browse/reconciliation', 'GET /saved-views', 'GET /saved-views/{id}',
        'GET /saved-views/{id}/run', 'GET /operator/places',
        'GET /operator/loans/{E}/history', 'GET /operator/activities/{id}', 'GET /operator/dashboard-list',
    ];

    public const WRITES = ['POST /saved-views', 'PUT /saved-views/{id}', 'DELETE /saved-views/{id}'];

    public const PAGES = [
        '/dashboard' => ['dashboard', 'Dashboard', 'GET /dashboard'],
        '/dashboard/lists' => ['dashboard.lists', 'DashboardList', 'GET /operator/dashboard-list'],
        '/browse/stock' => ['browse.stock', 'ReportBrowse', 'GET /browse/stock'],
        '/browse/expiry' => ['browse.expiry', 'ReportBrowse', 'GET /browse/expiry'],
        '/browse/locations' => ['browse.locations', 'ReportBrowse', 'GET /browse/locations'],
        '/browse/damage' => ['browse.damage', 'ReportBrowse', 'GET /browse/damage'],
        '/browse/loans' => ['browse.loans', 'ReportBrowse', 'GET /browse/loans'],
        '/browse/movements' => ['browse.movements', 'ReportBrowse', 'GET /browse/movements'],
        '/browse/counts' => ['browse.counts', 'ReportBrowse', 'GET /browse/counts'],
        '/browse/activities' => ['browse.activities', 'ReportBrowse', 'GET /browse/activities'],
        '/activities/{id}' => ['activities.show', 'OperatorActivity', 'GET /operator/activities/{id}'],
        '/browse/reconciliation' => ['browse.reconciliation', 'ReportBrowse', 'GET /browse/reconciliation'],
        '/saved-views' => ['saved-views', 'SavedViews', 'GET /saved-views'],
    ];

    /** @param array<string,string> $target
     * @param  array<string,mixed>|null  $pageQuery
     * @return array<string,mixed>
     */
    public static function read(Store $store, Access $access, string $command, array $target, Request $request, string $now, bool $forPage = false, ?array $pageQuery = null): array
    {
        $query = $pageQuery ?? InventoryQueries::query($request);
        if (str_starts_with($command, 'GET /browse/')) {
            $view = basename($command);
            $filters = ReportBrowse::httpQuery($view, $query);
            // The first browser page already needs the registry's default fields in every layout.
            if ($forPage && ($filters['profile'] ?? null) === 'operator' && ! isset($query['columns']) && ! isset($filters['cursor'])) {
                $displayFields = match ($view) {
                    'movements' => $filters['layout'] === 'lines'
                        ? ['sourcePlace', 'destinationPlace']
                        : ['sourcePlace', 'destinationPlace', 'itemCount'],
                    'loans' => $filters['layout'] === 'lines'
                        ? ['activity', 'origin']
                        : ['activity', 'origin', 'itemCount'],
                    default => [],
                };
                $filters['columns'] = array_values(array_unique([...$filters['columns'], ...$displayFields]));
            }

            return ReportBrowse::result($store, $access, $view, $filters, $now);
        }
        if ($command === 'GET /operator/places') {
            return (new OperatorPlaces($store, $access))->browse($query);
        }
        if ($command === 'GET /operator/loans/{E}/history') {
            return (new OperatorLoanHistory($store, $access, new ReportAccess($store, $access, $now)))->read($target['E'], $query);
        }
        if ($command === 'GET /operator/activities/{id}') {
            return (new OperatorActivityDetail($store, $access, new ReportAccess($store, $access, $now), $now))->read($target['id'], $query);
        }
        if ($command === 'GET /operator/dashboard-list') {
            return (new OperatorDashboard($store, $access, $now))->list($query);
        }
        if ($command === 'GET /dashboard' && array_key_exists('profile', $query)) {
            return (new OperatorDashboard($store, $access, $now))->read($query);
        }
        $saved = new SavedViews($store, $access, $now);

        return match ($command) {
            'GET /dashboard' => ReportDashboard::read($store, $access, Wire::normalize((object) $query, ['placeId' => '?uuid'])['placeId'], $now),
            'GET /saved-views' => $saved->list($query),
            'GET /saved-views/{id}' => self::savedDetail($saved, $target['id'], $query),
            'GET /saved-views/{id}/run' => $saved->run($target['id'], $query),
            default => throw new ApiError('NOT_FOUND'),
        };
    }

    /** @param array<string,mixed> $query
     * @return array<string,mixed>
     */
    private static function savedDetail(SavedViews $saved, string $id, array $query): array
    {
        Wire::normalize((object) $query, []);

        return $saved->read($id);
    }

    /** @return array<string,mixed> */
    public static function normalize(string $command, mixed $body): array
    {
        return SavedViews::normalize($command, $body);
    }

    /** @param array<string,string> $target
     * @param  array<string,mixed>  $input
     * @param  array<string,mixed>|null  $retained
     * @return array<string,mixed>
     */
    public static function targets(Store $store, Access $access, string $command, array $target, array $input, string $now, ?array $retained): array
    {
        return (new SavedViews($store, $access, $now))->targets($target['id'] ?? null, $input, $retained);
    }

    /** @param array<string,string> $target
     * @param  array<string,mixed>  $input
     */
    public static function write(Store $store, Access $access, string $command, array $target, array $input, string $now, ?string $session, ?string $upload): CommandResult
    {
        return (new SavedViews($store, $access, $now))->write($target['id'] ?? null, $input);
    }
}
