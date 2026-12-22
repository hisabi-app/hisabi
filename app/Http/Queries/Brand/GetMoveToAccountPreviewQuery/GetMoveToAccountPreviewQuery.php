<?php

namespace App\Http\Queries\Brand\GetMoveToAccountPreviewQuery;

readonly class GetMoveToAccountPreviewQuery
{
    /**
     * @param string|null $other waiting, untracked, or another account ("account:12")
     */
    public function __construct(
        public int $brandId,
        public int $accountId,
        public ?string $other,
    ) {}
}
