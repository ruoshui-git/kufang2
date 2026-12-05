<?php

namespace App\Domain\Access;

use App\Domain\Shared\ApiError;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;

final class GrantReplacement
{
    public function __construct(private readonly Store $store, private readonly Access $access) {}

    /**
     * @param  array<array-key, mixed>  $input
     * @param  array<string, int>  $submittedIndices
     * @return array<array-key, mixed>
     */
    public function grants(array $input, string $now, array $submittedIndices): array
    {
        ApiError::require($this->access->mode('manage_grants') === 'direct', 'FORBIDDEN');
        foreach ($input['grants'] as $grant) {
            $index = $submittedIndices[Wire::canonical($grant)];
            ApiError::require(
                (! in_array($grant['name'], Wire::GLOBAL_GRANTS, true) || $grant['placeId'] === null)
                && ($grant['mode'] !== 'approval' || in_array($grant['name'], ['adjust', 'dispose'], true)),
                'INVALID_FIELD', '/grants/'.$index,
            );
        }
        $this->store->table('capability')->where('account_id', $input['accountId'])->delete();
        foreach ($input['grants'] as $grant) {
            $this->store->table('capability')->insert([
                'account_id' => $input['accountId'], 'place_id' => $grant['placeId'],
                'name' => $grant['name'], 'mode' => $grant['mode'],
            ]);
        }
        $this->store->table('account')->where('id', $input['accountId'])->increment('auth_rev');
        $this->store->audit($this->access->actor, $now, 'account', $input['accountId'], 'replace_grants', $input);

        return $input;
    }
}
