<?php

namespace App\Domain\Places;

use App\Domain\Access\Access;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;

final class DisplayPreferences
{
    public function __construct(private readonly Store $store, private readonly Access $access) {}

    /** @return array{density:string,textSize:string} */
    public function read(): array
    {
        $row = $this->row();

        return ['density' => $row->density ?? 'comfortable', 'textSize' => (int) ($row->text_size ?? 100) === 100 ? 'normal' : 'large'];
    }

    /** @return array{displayDensity:string,textSize:int} */
    public function operator(): array
    {
        $row = $this->row();

        return [
            'displayDensity' => $row->display_density ?? (($row->density ?? null) === 'compact' ? 'compact' : 'balanced'),
            'textSize' => (int) ($row->text_size ?? 100),
        ];
    }

    /**
     * @param  array{density:string,textSize:string}  $input
     * @return array{density:string,textSize:string}
     */
    public function save(array $input, string $now): array
    {
        $this->upsert(['density' => $input['density'], 'text_size' => $input['textSize'] === 'normal' ? 100 : 125], $input, $now);

        return $input;
    }

    /**
     * @param  array{displayDensity:string,textSize:int}  $input
     * @return array{displayDensity:string,textSize:int}
     */
    public function saveOperator(array $input, string $now): array
    {
        $this->upsert(['text_size' => $input['textSize'], 'display_density' => $input['displayDensity']], $input, $now);

        return $input;
    }

    /** @return array{defaultDateRange:array<string,mixed>|null} */
    public function dateRange(): array
    {
        $json = $this->row()?->default_date_range;

        return ['defaultDateRange' => $json === null ? null : json_decode($json, true, 512, JSON_THROW_ON_ERROR)];
    }

    /**
     * @param  array{defaultDateRange:array<string,mixed>|null}  $input
     * @return array{defaultDateRange:array<string,mixed>|null}
     */
    public function saveDateRange(array $input, string $now): array
    {
        $range = $input['defaultDateRange'];
        $this->upsert(['default_date_range' => $range === null ? null : Wire::canonical($range)], $input, $now);

        return $input;
    }

    private function row(): ?\stdClass
    {
        return $this->store->table('display_preference')->where('account_id', $this->access->actor)->first();
    }

    /** @param array<string,int|string|null> $values
     * @param  array<string,mixed>  $input
     */
    private function upsert(array $values, array $input, string $now): void
    {
        $this->store->table('display_preference')->upsert(
            $values + ['account_id' => $this->access->actor, 'density' => 'comfortable'],
            ['account_id'], array_keys($values),
        );
        $this->store->audit($this->access->actor, $now, 'display_preference', $this->access->actor, 'edit', $input);
    }
}
