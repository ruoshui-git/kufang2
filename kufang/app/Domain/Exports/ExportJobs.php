<?php

namespace App\Domain\Exports;

use App\Domain\Access\Access;
use App\Domain\Places\Places;
use App\Domain\Reports\ReportQuery;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\PageCursor;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use App\Domain\Stock\CommandResult;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use PDOException;
use stdClass;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class ExportJobs
{
    public function __construct(private readonly Store $store, private readonly Access $access) {}

    /** @return array<string, mixed> */
    public static function decode(string $value): array
    {
        return json_decode($value, true, 512, JSON_THROW_ON_ERROR);
    }

    public function visible(string $id, bool $guard = false): stdClass
    {
        if ($guard) {
            $this->access->lockTopology();
        }
        $row = $this->owned()->where('j.id', $id)->first();
        ApiError::require($row !== null, 'NOT_FOUND');
        $this->authorize($row, $guard);

        return $row;
    }

    private function owned(): Builder
    {
        return $this->store->table('m4_export_job as j')->join('outbox as o', 'o.id', '=', 'j.outbox_id')
            ->where('j.owner_id', $this->access->actor)->select('j.*', 'o.state', 'o.tries', 'o.error_code');
    }

    private function authorize(stdClass $row, bool $guard = false): void
    {
        $input = self::decode($row->request);
        $admission = ExportDependencies::filterTraceProjection($input, self::decode($row->admission));
        $sets = [$admission];
        $published = $row->published_dependencies === null ? null : ExportDependencies::filterTraceProjection($input, self::decode($row->published_dependencies));
        if ($published !== null) {
            $sets[] = $published;
        }
        ExportDependencies::check($this->store, $this->access, self::decode($row->scope), $input['view'], $sets, $guard);
        // A ready artifact must prove which readable search facts were used.
        ApiError::require($row->state !== 'done' || ($published['searchFacts'] ?? false)
            || ! ExportReadDependencies::needsSearchEvidence($input['view'], $input['query']), 'NOT_FOUND');
        ApiError::require($row->state !== 'done' || isset($published['traceTargets'])
            || ! ExportReadDependencies::needsTraceEvidence($input['query']), 'NOT_FOUND');
        ApiError::require($row->state !== 'done' || isset($published['traceProjection']['lots'], $published['traceProjection']['units'])
            || ! ExportReadDependencies::needsTraceProjection($input['view'], $input['query']), 'NOT_FOUND');
        if ($row->state === 'done' && (($admission['readPlacesTracked'] ?? false) || ($published['readPlacesTracked'] ?? false))) {
            ApiError::require(is_array($published['readPlaces'] ?? null) && array_is_list($published['readPlaces']), 'NOT_FOUND');
        }
        if ($row->state === 'done' && (($admission['searchRequirementsTracked'] ?? false) || ($published['searchRequirementsTracked'] ?? false))) {
            ApiError::require(is_array($published['searchRequirements'] ?? null) && array_is_list($published['searchRequirements']), 'NOT_FOUND');
        }
        if (($input['query']['profile'] ?? null) === 'operator') {
            ApiError::require($row->state !== 'done' || ($published['operatorFacts'] ?? false)
                || ! ExportReadDependencies::needsProjectionEvidence($input['query']), 'NOT_FOUND');
            ExportQuery::authorize($this->store, $this->access, $input);
        }
    }

    /** @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    public function listing(array $query, bool $forPage = false): array
    {
        foreach (array_keys($query) as $key) {
            ApiError::require(in_array($key, ['cursor', 'limit'], true), 'INVALID_FIELD', '/'.$key);
        }
        $rawLimit = $query['limit'] ?? '50';
        ApiError::require(is_string($rawLimit) && preg_match('/\A[1-9][0-9]{0,2}\z/', $rawLimit) === 1
            && (int) $rawLimit <= 200, 'INVALID_FIELD', '/limit');
        $limit = (int) $rawLimit;
        $filter = ['limit' => $limit, 'cursor' => Wire::normalize($query['cursor'] ?? null, '?text', '/cursor')];
        $position = PageCursor::position($this->access, 'm4_exports', $filter);
        $rows = [];
        $next = null;
        do {
            $owned = $this->owned();
            if ($position !== null) {
                $owned->where(static fn (Builder $q) => $q->where('j.requested_at', '<', $position[0])
                    ->orWhere(static fn (Builder $q) => $q->where('j.requested_at', $position[0])->where('j.id', '>', $position[1])));
            }
            $batch = $owned->orderByDesc('j.requested_at')->orderBy('j.id')->limit(100)->get();
            foreach ($batch as $row) {
                $position = [Wire::instant($row->requested_at), $row->id];
                try {
                    $this->authorize($row);
                } catch (ApiError $denied) {
                    if ($denied->error !== 'NOT_FOUND') {
                        throw $denied;
                    }

                    continue;
                }
                if (count($rows) === $limit) {
                    return ['rows' => $rows, 'nextCursor' => PageCursor::token($this->access, 'm4_exports', $filter, $next)];
                }
                $next = $position;
                $data = self::present($row);
                if ($forPage) {
                    $data['presentation'] = $this->pagePresentation($row);
                }
                $rows[] = $data;
            }
        } while ($batch->count() === 100);

        return ['rows' => $rows, 'nextCursor' => null];
    }

    /** @return array{createdAt: string, view: string, scopeLabel: string, format: string} */
    private function pagePresentation(stdClass $row): array
    {
        $input = self::decode($row->request);
        $root = $input['query']['placeId'] ?? null;
        $scope = '可导出库位';
        if ($root !== null) {
            $scope = '指定库位';
            if ($this->access->placeVisible($root)) {
                $place = (new Places($this->store, $this->access))->summary($root);
                $scope = $place['label'].' · '.$place['codePath'];
            }
        }

        return ['createdAt' => Wire::instant($row->requested_at), 'view' => $input['view'],
            'scopeLabel' => $scope, 'format' => $input['format']];
    }

    /** @return array<string, mixed> */
    public static function present(stdClass $row): array
    {
        $status = match ($row->state) {
            'ready' => 'queued',
            'leased' => 'running',
            'done' => 'ready',
            'failed' => 'failed',
            default => throw new ApiError('INTERNAL'),
        };
        $url = '/api/v1/exports/'.$row->id;
        $request = self::decode($row->request);

        return [
            'id' => $row->id, 'status' => $status, 'attempt' => (int) $row->tries,
            'progress' => (int) $row->tries !== (int) $row->progress_attempt ? 0 : (int) $row->progress,
            'errorCode' => $row->error_code,
            'manifest' => $row->manifest === null ? null : self::decode($row->manifest),
            'totals' => $row->totals === null ? null : self::decode($row->totals),
            'downloadUrl' => $status === 'ready' ? $url.'/download' : null,
            'summaryUrl' => $status === 'ready' && $request['format'] === 'csv' ? $url.'/summary' : null,
            'retryOf' => $row->retry_of,
        ];
    }

    public function download(stdClass $row, bool $summary): BinaryFileResponse
    {
        $request = self::decode($row->request);
        ApiError::require($row->state !== 'failed' && (! $summary || $request['format'] === 'csv'), 'NOT_FOUND');
        ApiError::require($row->state === 'done', 'FILE_PENDING');
        $manifest = self::decode($row->manifest);
        $digest = $summary ? $row->summary_digest : $manifest['digest'];
        $size = (int) ($summary ? $row->summary_size : $row->primary_size);
        $path = ExportFiles::publishedPath($row->id, $digest, $row->storage_generation);
        ExportFiles::check($path, $digest, $size);
        $extension = $summary ? 'csv' : ($request['archive'] === null ? $request['format'] : 'zip');

        return new BinaryFileResponse($path, 200, [
            'Content-Type' => ExportFiles::mime($extension),
            'Content-Disposition' => 'attachment; filename="'.($summary ? 'summary' : 'report').'.'.$extension.'"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ], public: false, autoLastModified: false);
    }

    /** @param array<string, mixed> $input */
    public function queue(array $input, string $now, string $session): CommandResult
    {
        $scope = ExportQuery::scope($this->access, $input['query']['placeId'] ?? null);
        if (($input['query']['profile'] ?? null) === 'operator') {
            $cutoff = ReportQuery::cutoff($input['query'], $now, '/query');
            $pinned = array_replace($input['query'], ['asOf' => $cutoff, 'asOfDay' => null]);
            $input['query'] = ReportQuery::period($input['view'], $pinned, $cutoff, '/query');
            $input['projectionVersion'] = ExportQuery::OPERATOR_PROJECTION;
        }
        // The command owns the current account and topology guards. A sibling
        // connection can read one consistent relation without changing the
        // receipt transaction's READ COMMITTED write and lock semantics.
        $snapshot = new Store('export_snapshot');
        try {
            $admission = $snapshot->db->transaction(function () use ($snapshot, $input, $scope, $now): array {
                $snapshot->db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
                $snapshot->db->statement('SET LOCAL ROLE kufang_app');
                $snapshot->db->statement("SET LOCAL statement_timeout = '10s'");
                $access = Access::principal($snapshot, $this->access->actor);
                $report = ExportQuery::result($snapshot, $access, $input, $scope, $now, true, admission: true);

                return ExportDependencies::collect($snapshot, $access, $report, $scope, $input['archive']['includeAttachments'] ?? false);
            });
        } catch (ApiError $error) {
            throw $error->field === null ? $error : new ApiError($error->error, '/query'.$error->field);
        } catch (PDOException $error) {
            if ((string) $error->getCode() === '57014') {
                throw new ApiError('LIMIT');
            }

            throw $error;
        }
        $this->access->clearItemVisibility();
        ExportQuery::authorize($this->store, $this->access, $input);

        return $this->enqueue($scope, $admission, $input, $now, $session, null);
    }

    public function retry(string $parentId, string $now, string $session): CommandResult
    {
        $parent = $this->visible($parentId);
        ApiError::require($parent->state === 'failed', 'DEPENDENCY');
        $input = self::decode($parent->request);
        ExportQuery::authorize($this->store, $this->access, $input);
        $scope = self::decode($parent->scope);
        $admission = self::decode($parent->admission);

        return $this->enqueue($scope, $admission, $input, $now, $session, $parentId);
    }

    /**
     * @param  array<string, mixed>  $scope
     * @param  array<string, mixed>  $admission
     * @param  array<string, mixed>  $input
     */
    private function enqueue(array $scope, array $admission, array $input, string $now, string $session, ?string $retryOf): CommandResult
    {
        $admission = ExportDependencies::filterTraceProjection($input, $admission);
        ExportDependencies::check($this->store, $this->access, $scope, $input['view'], [$admission], guard: true);
        $id = (string) Str::uuid();
        $payload = ['exportId' => $id, 'sessionDigest' => $session];
        if (isset($input['projectionVersion'])) {
            $payload['projectionVersion'] = $input['projectionVersion'];
        }
        $outbox = $this->store->enqueue('m4_export', $id, $this->access->actor, $now, $payload);
        $input['query'] = (object) $input['query'];
        $this->store->table('m4_export_job')->insert([
            'id' => $id, 'owner_id' => $this->access->actor, 'requested_at' => $now, 'request' => Wire::canonical($input),
            'scope' => Wire::canonical($scope), 'admission' => Wire::canonical($admission), 'retry_of' => $retryOf, 'outbox_id' => $outbox,
        ]);
        ExportDependencies::pin($this->store, $id, $admission['attachments']);

        return new CommandResult(['id' => $id, 'status' => 'queued'], 202);
    }
}
