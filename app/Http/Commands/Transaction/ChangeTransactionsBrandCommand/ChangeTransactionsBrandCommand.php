<?php

namespace App\Http\Commands\Transaction\ChangeTransactionsBrandCommand;

readonly class ChangeTransactionsBrandCommand
{
    public function __construct(
        /** @var int[] */
        public array $ids,
        public int $brandId
    ) {}
}
