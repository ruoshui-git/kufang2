<?php

namespace App\Domain\Print;

use App\Domain\Access\Access;
use App\Domain\Audit\EventRecords;
use App\Domain\Drafts\Drafts;
use App\Domain\Places\Places;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use App\Domain\Stock\WriteScope;
use DateTimeImmutable;
use DateTimeZone;

final class PrintRecords
{
    public function __construct(private readonly Store $store, private readonly Access $access, private readonly string $now) {}

    /** @return array<array-key, mixed> */
    public function read(string $kind, string $id): array
    {
        $events = new EventRecords($this->store, $this->access, $this->now);
        $details = $rows = [];
        $version = $digest = null;
        if ($kind === 'event') {
            $record = $events->read($id);
            $state = $record['state'];
            $type = $record['posted']['kind'];
            $time = $record['posted']['effectiveAt'];
            $places = array_column($record['places'], 'path', 'id');
            foreach ($record['attribution'] as $role => $value) {
                $label = ['activity' => '活动', 'recorder' => '记录人', 'handler' => '经手人', 'witness' => '见证人'][$role];
                $details[$label] = $value['label'] ?? null;
            }
            $details += ['原因' => $record['reason'], '备注' => $record['note'], '来源' => $record['source'],
                '用途' => $record['receiptPurpose'], '捐赠人' => $record['donorId'], '操作人' => $record['actorId'],
                '审批人' => $record['approverId'], '记录时间' => self::time($record['posted']['recordedAt'])];
            if ($record['declared'] !== null) {
                $details['申报金额'] = implode(' ', [$record['declared']['amount'], $record['declared']['currency']]);
            }
            if ($record['count'] !== null) {
                $rows = $this->countRows($record['count']['rows'], $places);
            } else {
                foreach ($record['lines'] as $line) {
                    $entry = $line['entryQty'].' '.$line['entryUnit'].' × '.$line['factor'];
                    foreach ($line['allocations'] as $index => $allocation) {
                        $from = $to = [];
                        foreach ($allocation['legs'] as $leg) {
                            $formatted = $this->place($leg['placeId'], $places).' · '.self::condition($leg['condition']);
                            if (str_starts_with($leg['delta'], '-')) {
                                $from[] = $formatted;
                            } else {
                                $to[] = $formatted;
                            }
                        }
                        if ($from === [] && $allocation['loan'] !== null && $allocation['loan']['outcome'] !== 'checkout') {
                            $from[] = $this->place($allocation['loan']['sourcePlaceId'], $places);
                        }
                        $trace = self::trace($allocation);
                        if ($allocation['loan'] !== null) {
                            $trace = [...$trace, '借用明细 '.$allocation['loan']['allocationId'], '借用人 '.$allocation['loan']['borrowerId']];
                        }
                        $rows[] = [$index === 0 ? $line['itemName'] : '', implode(' / ', $from), implode(' / ', $to),
                            $index === 0 ? $entry : '',
                            $allocation['qty'].' '.$line['baseUnit'], implode(' · ', $trace)];
                    }
                }
            }
        } elseif ($kind === 'count') {
            (new WriteScope($this->store, $this->access))->wholeCount($id);
            $count = $this->store->table('count_session')->where('id', $id)->first();
            $review = $events->count($count);
            $type = 'count';
            $state = $count->event_id === null ? 'draft' : 'posted';
            $digest = $count->review_digest;
            $time = $review['observedAt'];
            $rows = $this->countRows($review['rows'], []);
        } else {
            $draft = (new Drafts($this->store, $this->access))->read($id);
            $input = $draft['input'];
            $type = $draft['kind'];
            $state = $draft['status'];
            $version = $draft['version'];
            $time = $input['effectiveAt'] ?? $input['observedAt'] ?? $input['correction']['effectiveAt'] ?? null;
            $details = ['备注' => $input['note'] ?? $input['correction']['note'] ?? null,
                '来源' => $input['source'] ?? null, '用途' => $input['receiptPurpose'] ?? $input['purpose'] ?? null,
                '捐赠人' => $input['donorId'] ?? null, '借用人' => $input['memberId'] ?? null,
                '原因' => $input['correction']['reason'] ?? null, '原始凭证' => $input['originalId'] ?? null];
            if ($type === 'count') {
                foreach ($input['observations'] as $row) {
                    $item = $this->item($row['key']['itemId']);
                    $rows[] = [$item->name, $this->place($row['key']['placeId']), '', '',
                        $row['qty'].' '.$item->base_unit, implode(' · ', self::trace($row['key']))];
                }
            } elseif ($type === 'correction') {
                foreach ($input['correction']['adjustments'] as $row) {
                    $item = $this->item($row['key']['itemId']);
                    $rows[] = [$item->name, $this->place($row['key']['placeId']), '', '',
                        $row['delta'].' '.$item->base_unit, implode(' · ', self::trace($row['key']))];
                }
            } else {
                $rows = $this->draftLines($input['lines']);
            }
        }

        return ['id' => $id, 'kind' => $kind, 'type' => $type, 'state' => $state,
            'title' => self::title($type), 'stateLabel' => ['draft' => '草稿', 'posted' => '已入账', 'corrected' => '已更正', 'cancelled' => '已撤销'][$state],
            'version' => $version, 'reviewDigest' => $digest, 'effectiveAt' => self::time($time),
            'details' => (object) array_filter($details, static fn ($value) => $value !== null && $value !== ''),
            'headings' => ['物品', '来源库位', '目标库位', '录入数量', '基本数量', '批次、单件及借用明细'],
            'rows' => $rows];
    }

    /** @param list<array<array-key, mixed>> $lines
     * @return list<list<string>>
     */
    private function draftLines(array $lines): array
    {
        $rows = [];
        foreach ($lines as $line) {
            $loan = isset($line['loanAllocationId']) ? $this->store->loan()->where('la.id', $line['loanAllocationId'])->first() : null;
            $item = $this->item($line['itemId'] ?? $loan->item_id);
            $unit = $line['entryUnit'] ?? $item->base_unit;
            $factor = $unit === $item->base_unit ? '1' : $this->store->table('conversion')
                ->where(['item_id' => $item->id, 'entry_unit' => $unit])->value('factor');
            $entry = $line['qty'].' '.$unit.($factor === null ? '' : ' × '.Wire::decimal($factor));
            $from = $this->place($line['from'] ?? $loan?->source_place_id);
            $to = $this->place($line['to'] ?? null);
            foreach ($line['allocations'] ?? [$line] as $index => $allocation) {
                $trace = self::trace($allocation);
                if (isset($line['loanAllocationId'])) {
                    $trace[] = '借用明细 '.$line['loanAllocationId'];
                }
                $rows[] = [$index === 0 ? $item->name : '', $from, $to, $index === 0 ? $entry : '',
                    $allocation['qty'].' '.$item->base_unit, implode(' · ', $trace)];
            }
        }

        return $rows;
    }

    /** @param list<array<array-key, mixed>> $rows
     * @param  array<string, list<string>>  $places
     * @return list<list<string>>
     */
    private function countRows(array $rows, array $places): array
    {
        return array_map(fn ($row) => [$row['itemName'], $this->place($row['key']['placeId'], $places), '',
            '账面 '.$row['baseline'].' / 实存 '.($row['observed'] ?? '—'),
            ($row['difference'] ?? '—').' '.$row['baseUnit'],
            implode(' · ', array_filter([...self::trace($row['key']), self::condition($row['key']['condition']), $row['reason']]))], $rows);
    }

    private function item(string $id): \stdClass
    {
        return $this->store->table('item')->where('id', $id)->first();
    }

    /** @param array<string, list<string>> $saved */
    private function place(?string $id, array $saved = []): string
    {
        if ($id === null) {
            return '';
        }

        return isset($saved[$id]) ? implode(' / ', $saved[$id]) : (new Places($this->store, $this->access))->summary($id)['codePath'];
    }

    /** @param array<array-key, mixed> $allocation
     * @return list<string>
     */
    private static function trace(array $allocation): array
    {
        $trace = [];
        if (isset($allocation['lotId'])) {
            $trace[] = '批次 '.($allocation['lotCode'] ?? $allocation['lotId']);
        }
        if (isset($allocation['lotRevision'])) {
            $trace[] = '版本 '.$allocation['lotRevision'];
        }
        if (isset($allocation['expiryLast'])) {
            $trace[] = '到期 '.($allocation['expiryFirst'] === $allocation['expiryLast']
                ? $allocation['expiryLast'] : $allocation['expiryFirst'].' 至 '.$allocation['expiryLast']);
        }
        if (isset($allocation['unitId'])) {
            $trace[] = '单件 '.($allocation['assetTag'] ?? $allocation['unitId']);
        }

        return $trace;
    }

    private static function condition(string $condition): string
    {
        return $condition === 'damaged' ? '损坏' : '完好';
    }

    private static function time(?string $instant): ?string
    {
        return $instant === null ? null : (new DateTimeImmutable($instant))
            ->setTimezone(new DateTimeZone('America/New_York'))->format('Y-m-d H:i:s T');
    }

    private static function title(string $kind): string
    {
        return match ($kind) {
            'receipt' => '入库凭证', 'issue' => '出库凭证', 'transfer' => '调拨凭证', 'checkout' => '借用凭证',
            'settle', 'settlement' => '结算凭证', 'damage' => '报损凭证', 'repair' => '修复凭证', 'count' => '盘点凭证',
            'reverse' => '撤销凭证', 'correction' => '更正凭证', 'provenance' => '补充说明',
            'opening', 'opening_declaration' => '期初凭证', default => '业务凭证',
        };
    }
}
