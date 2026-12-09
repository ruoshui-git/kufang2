<?php

namespace App\Domain\Places;

use App\Domain\Access\Access;
use App\Domain\Shared\Store;

final class DisplayPreferences
{
    public function __construct(private readonly Store $store, private readonly Access $access) {}

    /** @return array{density:string,textSize:string} */
    public function read(): array
    {
        $row = $this->store->table('display_preference')->where('account_id', $this->access->actor)->first();

        return ['density' => $row->density ?? 'comfortable', 'textSize' => $row->text_size ?? 'normal'];
    }

    /** @return array{displayDensity:string,textSize:string} */
    public function operator(): array
    {
        $row = $this->store->table('display_preference')->where('account_id', $this->access->actor)->first();

        return [
            'displayDensity' => $row->display_density ?? (($row->density ?? null) === 'compact' ? 'compact' : 'balanced'),
            'textSize' => $row->text_size ?? 'normal',
        ];
    }

    /**
     * @param  array{density:string,textSize:string}  $input
     * @return array{density:string,textSize:string}
     */
    public function save(array $input, string $now): array
    {
        $this->store->table('display_preference')->upsert([
            'account_id' => $this->access->actor, 'density' => $input['density'], 'text_size' => $input['textSize'],
        ], ['account_id'], ['density', 'text_size']);
        $this->store->audit($this->access->actor, $now, 'display_preference', $this->access->actor, 'edit', $input);

        return $input;
    }

    /**
     * @param  array{displayDensity:string,textSize:string}  $input
     * @return array{displayDensity:string,textSize:string}
     */
    public function saveOperator(array $input, string $now): array
    {
        $this->store->table('display_preference')->upsert([
            'account_id' => $this->access->actor, 'density' => 'comfortable',
            'text_size' => $input['textSize'], 'display_density' => $input['displayDensity'],
        ], ['account_id'], ['text_size', 'display_density']);
        $this->store->audit($this->access->actor, $now, 'display_preference', $this->access->actor, 'edit', $input);

        return $input;
    }
}
