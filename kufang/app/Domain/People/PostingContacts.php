<?php

namespace App\Domain\People;

use App\Domain\Shared\ApiError;
use App\Domain\Shared\Store;

final class PostingContacts
{
    public function __construct(private readonly Store $store) {}

    public function check(?string $borrower, ?string $donor): void
    {
        if ($borrower !== null) {
            ApiError::require($this->store->table('member')->where('id', $borrower)->where('active', true)->exists(), 'DEPENDENCY', '/memberId');
        }
        if ($donor !== null) {
            ApiError::require($this->store->table('donor')->where('id', $donor)->where('active', true)->exists(), 'DEPENDENCY', '/donorId');
        }
    }
}
