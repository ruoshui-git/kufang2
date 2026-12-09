<?php

namespace App\Domain\Reports;

use App\Domain\Access\Access;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\PageCursor;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use App\Domain\Stock\CommandResult;
use App\Domain\Stock\WriteScope;
use Illuminate\Support\Str;
use stdClass;

final class SavedViews
{
    public function __construct(private readonly Store $store, private readonly Access $access, private readonly string $now) {}

    /** @return array<string,mixed> */
    public static function normalize(string $command, mixed $body): array
    {
        if ($command === 'DELETE /saved-views/{id}') {
            return Wire::normalize($body, ['expectedVersion' => 'version']);
        }
        $schema = [
            'name' => 'nonempty', 'view' => implode('|', ReportColumns::VIEWS), 'query' => 'body',
            'relativePeriod' => ['nullable', ['days' => 'integer']],
        ];
        if ($command === 'PUT /saved-views/{id}') {
            $schema['expectedVersion'] = 'version';
        }
        $input = Wire::normalize($body, $schema);
        ApiError::require(mb_strlen($input['name']) <= 120 && preg_match('/[^\p{Z}\s]/u', $input['name']) === 1, 'INVALID_FIELD', '/name');
        $raw = (array) $input['query'];
        foreach (['cursor', 'limit'] as $paging) {
            ApiError::require(! array_key_exists($paging, $raw), 'INVALID_FIELD', '/query/'.$paging);
        }
        if ($input['relativePeriod'] !== null) {
            $days = $input['relativePeriod']['days'];
            ApiError::require($days >= 1 && $days <= 366, 'INVALID_FIELD', '/relativePeriod/days');
            ApiError::require(in_array($input['view'], ReportColumns::PERIOD, true)
                && ! isset($raw['from']) && ! isset($raw['through']) && ! isset($raw['asOf']) && ! isset($raw['asOfDay']),
                'INVALID_FIELD', '/relativePeriod');
        }
        $input['query'] = array_key_exists('profile', $raw)
            ? OperatorReportQuery::normalize($input['view'], $raw, path: '/query')
            : ReportQuery::normalize($input['view'], $raw, '/query');

        return $input;
    }

    private function owned(string $id): ?stdClass
    {
        return $this->store->table('saved_view')->where(['id' => $id, 'owner_id' => $this->access->actor])->first();
    }

    /** @return array<string,mixed> */
    private function definition(stdClass $row): array
    {
        return [
            'id' => $row->id, 'name' => $row->name, 'version' => (int) $row->version, 'view' => $row->view,
            'query' => json_decode($row->query, true, 512, JSON_THROW_ON_ERROR),
            'relativePeriod' => $row->relative_period === null ? null : ['days' => (int) $row->relative_period],
        ];
    }

    /** @param array<string,mixed> $definition */
    private function authorize(array $definition): void
    {
        (new ReportAccess($this->store, $this->access, $this->now))->authorize($definition['view'], $definition['query']);
    }

    /** @return array<string,mixed> */
    public function read(string $id): array
    {
        $row = $this->owned($id);
        ApiError::require($row !== null && ! $row->removed, 'NOT_FOUND');
        $view = $this->definition($row);
        $this->authorize($view);

        return $view;
    }

    /** @param array<string,mixed> $paging
     * @return array<string,mixed>
     */
    public function list(array $paging): array
    {
        $filter = self::paging($paging);
        $after = PageCursor::position($this->access, 'm4-saved-views', $filter);
        $query = $this->store->table('saved_view')->where(['owner_id' => $this->access->actor, 'removed' => false]);
        if ($after !== null) {
            $query->whereRaw('(name, id) > (?, ?)', $after);
        }
        $rows = [];
        $next = null;
        foreach ($query->orderBy('name')->orderBy('id')->lazy(100) as $row) {
            $definition = $this->definition($row);
            try {
                $this->authorize($definition);
            } catch (ApiError $error) {
                if ($error->error === 'NOT_FOUND') {
                    continue;
                }
                throw $error;
            }
            if (count($rows) === $filter['limit']) {
                $last = end($rows);
                $next = PageCursor::token($this->access, 'm4-saved-views', $filter, [$last['name'], $last['id']]);
                break;
            }
            $rows[] = $definition;
        }

        return ['rows' => $rows, 'nextCursor' => $next];
    }

    /** @param array<string,mixed> $paging
     * @return array<string,mixed>
     */
    public function run(string $id, array $paging): array
    {
        $queryPage = self::paging($paging);
        $saved = $this->read($id);
        $query = $saved['query'];
        if ($saved['relativePeriod'] !== null) {
            $siteDay = Wire::siteDate($this->now);
            $query = array_replace($query, [
                'from' => ReportQuery::shift($siteDay, 1 - $saved['relativePeriod']['days']),
                'through' => $siteDay,
            ]);
            $query = ReportBrowse::resolvePeriod($saved['view'], $query, $this->now);
        }

        return ReportBrowse::result($this->store, $this->access, $saved['view'], $query + $queryPage, $this->now);
    }

    /** @param array<string,mixed> $raw
     * @return array{cursor:?string,limit:int}
     */
    private static function paging(array $raw): array
    {
        return Wire::normalize((object) ($raw + ['limit' => '50']), ['cursor' => '?nonempty', 'limit' => 'pageLimit']);
    }

    /** @param array<string,mixed> $input
     * @param  array<string,mixed>|null  $retained
     * @return array<string,mixed>
     */
    public function targets(?string $id, array $input, ?array $retained): array
    {
        $this->store->guard('saved_view_owner', $this->access->actor);
        $resource = null;
        if ($id !== null) {
            $row = $this->owned($id);
            ApiError::require($row !== null && (! $row->removed || ($retained['id'] ?? null) === $id), 'NOT_FOUND');
            $resource = $this->definition($row);
        }
        $submitted = isset($input['view']) ? array_intersect_key($input, ['view' => true, 'query' => true]) : null;
        $definitions = array_values(array_filter([
            $resource, $submitted, ...($retained['definitions'] ?? []),
        ]));
        $lock = new WriteScope($this->store, $this->access);
        foreach ($definitions as $definition) {
            foreach (['itemId' => 'item', 'lotId' => 'lot', 'unitId' => 'tracked_unit', 'memberId' => 'member',
                'activityId' => 'activity', 'typeId' => 'activity_type'] as $name => $table) {
                $lock->master($table, $definition['query'][$name] ?? null);
            }
            foreach ($definition['query']['categoryIds'] ?? [] as $category) {
                $lock->master('category', $category);
            }
        }
        $lock->guardMasters();
        $this->access->clearItemVisibility();
        foreach ($definitions as $definition) {
            $this->authorize($definition);
        }

        return ['id' => $id, 'definitions' => array_map(static fn ($definition) => array_intersect_key($definition,
            ['view' => true, 'query' => true]), $definitions)];
    }

    /** @param array<string,mixed> $input */
    public function write(?string $id, array $input): CommandResult
    {
        $create = $id === null;
        $id ??= (string) Str::uuid();
        $existing = $create ? null : $this->owned($id);
        $remove = ! isset($input['view']);
        if (! $create) {
            ApiError::require($existing !== null && ! $existing->removed, 'NOT_FOUND');
            ApiError::require((int) $existing->version === $input['expectedVersion'] && ($remove || $existing->version < 2147483647),
                'STALE_VERSION');
        }
        if ($remove) {
            $this->store->table('saved_view')->where('id', $id)->update(['removed' => true]);

            return new CommandResult(['id' => $id, 'deleted' => true], 200);
        }

        $definition = ['name' => $input['name'], 'view' => $input['view'], 'query' => $input['query']];
        if ($input['relativePeriod'] === null) {
            ReportQuery::period($input['view'], $input['query'], ReportQuery::cutoff($input['query'], $this->now, '/query'), '/query');
        }
        $nameTaken = $this->store->table('saved_view')->where([
            'owner_id' => $this->access->actor, 'removed' => false, 'name' => $input['name'],
        ])->where('id', '<>', $id)->exists();
        ApiError::require(! $nameTaken, 'IDENTITY_CONFLICT', '/name');
        $version = ($existing->version ?? 0) + 1;
        $values = $definition + ['relative_period' => $input['relativePeriod']['days'] ?? null, 'version' => $version];
        $values['query'] = Wire::canonical((object) $definition['query']);
        if ($create) {
            $this->store->table('saved_view')->insert($values + ['id' => $id, 'owner_id' => $this->access->actor]);
        } else {
            $this->store->table('saved_view')->where('id', $id)->update($values);
        }

        return new CommandResult(['id' => $id, 'version' => $version, 'relativePeriod' => $input['relativePeriod']] + $definition,
            $create ? 201 : 200);
    }
}
