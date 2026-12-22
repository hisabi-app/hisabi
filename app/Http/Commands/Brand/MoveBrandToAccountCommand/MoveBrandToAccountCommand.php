<?php

namespace App\Http\Commands\Brand\MoveBrandToAccountCommand;

readonly class MoveBrandToAccountCommand
{
    /**
     * @param string|int|null $other waiting, untracked, or another account's id
     */
    public function __construct(
        public int $brandId,
        public int $accountId,
        public string|int|null $other,
    ) {}
}
