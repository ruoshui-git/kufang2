<?php

namespace App\Http\M4;

use App\Domain\Access\Access;
use App\Domain\Exports\ExportJobs;
use App\Domain\Exports\ExportQuery;
use App\Domain\Exports\ExportTable;
use App\Domain\Reports\ReportBrowse;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use App\Domain\Stock\CommandResult;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class ExportEndpoints
{
    public const READS = [
        'GET /exports', 'GET /exports/preview', 'GET /exports/{id}', 'GET /exports/{id}/download', 'GET /exports/{id}/summary',
    ];

    public const WRITES = ['POST /exports', 'POST /exports/{id}/retry'];

    public const PAGES = [
        '/exports' => ['exports', 'ExportList', 'GET /exports'],
        '/exports/{id}' => ['exports.show', 'ExportDetail', 'GET /exports/{id}'],
    ];

    /** @param array<string, string> $target
     * @return array<string, mixed>|Response
     */
    public static function read(Store $store, Access $access, string $command, array $target, Request $request, string $now): array|Response
    {
        $jobs = new ExportJobs($store, $access);
        $query = $request->query();
        if ($command === 'GET /exports') {
            return $jobs->listing($query);
        }
        if ($command === 'GET /exports/preview') {
            ExportQuery::linked();
            $view = Wire::normalize($query['view'] ?? null, ExportQuery::VIEWS, '/view');
            unset($query['view']);
            self::noPaging($query);
            $input = ['view' => $view, 'query' => ReportBrowse::httpQuery($view, $query)];
            ExportQuery::authorize($store, $access, $input);
            $scope = ExportQuery::scope($access, $input['query']['placeId'] ?? null);

            return ExportTable::preview(ExportQuery::result($store, $access, $input, $scope, $now, all: false));
        }
        ApiError::require($query === [], 'INVALID_FIELD', $query === [] ? null : '/'.array_key_first($query));
        $row = $jobs->visible(Wire::normalize($target['id'], 'uuid', '/id'));

        return match ($command) {
            'GET /exports/{id}' => ExportJobs::present($row),
            'GET /exports/{id}/download' => $jobs->download($row, summary: false),
            'GET /exports/{id}/summary' => $jobs->download($row, summary: true),
            default => throw new ApiError('INTERNAL'),
        };
    }

    /** @return array<string, mixed> */
    public static function normalize(string $command, mixed $body): array
    {
        if ($command === 'POST /exports/{id}/retry') {
            return Wire::normalize($body, []);
        }
        $input = Wire::normalize($body, [
            'view' => ExportQuery::VIEWS, 'query' => 'body', 'format' => 'xlsx|csv|pdf',
            'paper' => ['nullable', ['size' => 'letter|a4', 'orientation' => 'portrait|landscape']],
            'archive' => ['nullable', ['includeAttachments' => 'bool']],
        ]);
        ApiError::require($input['paper'] === null || $input['format'] === 'pdf', 'INVALID_FIELD', '/paper');
        if ($input['format'] === 'pdf') {
            $input['paper'] ??= ['size' => 'letter', 'orientation' => 'portrait'];
        }
        $query = (array) $input['query'];
        self::noPaging($query, '/query');
        ExportQuery::linked();
        try {
            $input['query'] = ReportBrowse::normalize($input['view'], $query);
        } catch (ApiError $error) {
            throw new ApiError($error->error, $error->field === null ? '/query' : '/query'.$error->field);
        }
        unset($input['query']['limit'], $input['query']['cursor']);
        if ($input['format'] === 'csv') {
            foreach ($input['query']['groupBy'] ?? [] as $group) {
                $keys = match ($group) {
                    'item' => ['itemCode', 'itemName'],
                    'day', 'siteDay' => ['siteDay'],
                    'due', 'dueState' => ['dueState'],
                    default => [$group],
                };
                ApiError::require(array_intersect($keys, $input['query']['columns'] ?? []) !== [], 'INVALID_FIELD', '/query/columns');
            }
        }

        return $input;
    }

    /**
     * @param  array<string, string>  $target
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>|null  $retained
     * @return array<string, mixed>
     */
    public static function targets(Store $store, Access $access, string $command, array $target, array $input, string $now, ?array $retained): array
    {
        $jobs = new ExportJobs($store, $access);
        $originals = [];
        if ($command === 'POST /exports/{id}/retry') {
            $originals[] = $jobs->visible(Wire::normalize($target['id'], 'uuid', '/id'));
        }
        if (isset($retained['exportId'])) {
            $originals[] = $jobs->visible($retained['exportId']);
        }
        $queries = $command === 'POST /exports' ? [$input] : [];
        foreach ($originals as $original) {
            $queries[] = ExportJobs::decode($original->request);
        }
        ExportQuery::lockSelectors($store, $access, $queries);
        foreach ($queries as $query) {
            ExportQuery::authorize($store, $access, $query);
        }
        foreach ($originals as $original) {
            $jobs->visible($original->id, guard: true);
        }

        return [];
    }

    /** @param array<string, string> $target
     * @param  array<string, mixed>  $input
     */
    public static function write(Store $store, Access $access, string $command, array $target, array $input, string $now, ?string $session, ?string $upload): CommandResult
    {
        ApiError::require($session !== null, 'UNAUTHENTICATED');
        $jobs = new ExportJobs($store, $access);
        if ($command === 'POST /exports/{id}/retry') {
            return $jobs->retry($target['id'], $now, $session);
        }

        return $jobs->queue($input, $now, $session);
    }

    /** @param array<string, mixed> $query */
    private static function noPaging(array $query, string $prefix = ''): void
    {
        foreach (['cursor', 'limit', 'collapse', 'collapsedGroups'] as $field) {
            ApiError::require(! array_key_exists($field, $query), 'INVALID_FIELD', $prefix.'/'.$field);
        }
    }
}
