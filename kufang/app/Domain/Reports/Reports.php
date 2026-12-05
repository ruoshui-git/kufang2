<?php

namespace App\Domain\Reports;

use App\Domain\Access\Access;
use App\Domain\Media\Media;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use App\Domain\Stock\InventoryRead;
use Illuminate\Support\Str;
use stdClass;

final class Reports
{
    public function __construct(private readonly Store $store, private readonly Access $access) {}

    /**
     * @param  array<array-key, mixed>  $filter
     * @param  list<string>  $visiblePlaces
     * @return array<array-key, mixed>
     */
    public function request(array $filter, array $visiblePlaces, string $now): array
    {
        if ($filter['placeId'] !== null) {
            $this->access->action('report', [$filter['placeId']]);
        }
        $places = array_values(array_filter($visiblePlaces, fn ($id) => $this->access->mode('report', $id) === 'direct'));
        ApiError::require($places !== [] || array_any($this->access->descendants(null),
            fn ($id) => $this->access->mode('report', $id) === 'direct'), 'FORBIDDEN');
        $id = (string) Str::uuid();
        $this->store->table('report')->insert([
            'id' => $id, 'actor_id' => $this->access->actor,
            'query' => Wire::canonical($filter), 'scope' => '{'.implode(',', $places).'}', 'state' => 'queued',
        ]);
        $this->store->enqueue('holdings_csv', $id, $this->access->actor, $now, ['reportId' => $id], report: $id);

        return ['id' => $id, 'status' => 'queued'];
    }

    /** @return list<string> */
    public static function places(stdClass $report): array
    {
        return $report->scope === '{}' ? [] : explode(',', trim($report->scope, '{}'));
    }

    public function visible(string $id): stdClass
    {
        $report = $this->store->table('report')->where('id', $id)->where('actor_id', $this->access->actor)->first();
        ApiError::require($report !== null, 'NOT_FOUND');
        foreach (self::places($report) as $place) {
            $this->access->visiblePlace($place);
            ApiError::require($this->access->mode('report', $place) === 'direct', 'NOT_FOUND');
        }

        return $report;
    }

    /** @return array<array-key, mixed> */
    public function report(string $id): array
    {
        $row = $this->visible($id);
        $attachment = $row->state === 'ready' ? $this->store->table('attachment')->where('report_id', $id)
            ->where('detached', false)->value('id') : null;

        return [
            'id' => $id, 'status' => $row->state, 'attachmentId' => $attachment,
            'manifest' => $row->state !== 'ready' ? null : [
                'query' => json_decode($row->query, true, 512, JSON_THROW_ON_ERROR), 'asOf' => Wire::instant($row->as_of),
                'rowCount' => (string) $row->row_count, 'digest' => $row->result_digest,
            ],
        ];
    }

    /** @return array<array-key, mixed> */
    public function generate(string $id, string $now): array
    {
        $report = $this->visible($id);
        $query = json_decode($report->query, true, 512, JSON_THROW_ON_ERROR);
        $asOf = $query['asOf'] ?? $now;
        $rows = (new InventoryRead($this->store, $this->access, $now))
            ->browsePlaces(array_replace($query, ['asOf' => $asOf]), self::places($report))['rows'];
        $columns = ['placeId', 'itemId', 'lotId', 'unitId', 'condition', 'qty', 'baseUnit', 'itemCode', 'itemName', 'expiry'];
        $bytes = self::csvRow($columns);
        foreach ($rows as $row) {
            foreach (['baseUnit', 'itemCode', 'itemName'] as $field) {
                if (preg_match('/\A *[=+@\-\t\r\n]/', $row[$field]) === 1) {
                    $row[$field] = "'".$row[$field];
                }
            }
            $bytes .= self::csvRow(array_map(static fn ($column) => $row[$column], $columns));
        }
        $digest = hash('sha256', $bytes);
        $snapshot = $this->store->db->scalar('SELECT pg_current_snapshot()');

        return ['bytes' => $bytes, 'digest' => $digest, 'asOf' => $asOf, 'count' => count($rows), 'snapshot' => $snapshot];
    }

    /** @param array<array-key, mixed> $cells */
    private static function csvRow(array $cells): string
    {
        return implode(',', array_map(static fn ($cell) => '"'.str_replace('"', '""', $cell ?? '').'"', $cells))."\n";
    }

    /** @param array<array-key, mixed> $artifact */
    public function publish(string $id, array $artifact, string $now): string
    {
        (new Media($this->store))->record($artifact['digest'], $artifact['bytes'], 'text/csv', $now);
        $attachment = (string) Str::uuid();
        $this->store->table('attachment')->insert([
            'id' => $attachment, 'digest' => $artifact['digest'], 'report_id' => $id, 'role' => 'report',
            'required' => true, 'filename' => 'holdings.csv',
        ]);
        $this->store->table('report')->where('id', $id)->update([
            'state' => 'ready', 'snapshot' => $artifact['snapshot'], 'as_of' => $artifact['asOf'],
            'row_count' => $artifact['count'], 'result_digest' => $artifact['digest'],
        ]);

        return $attachment;
    }
}
