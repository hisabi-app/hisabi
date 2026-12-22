<?php

namespace App\Console\Commands;

use App\Domains\Account\Models\Account;
use App\Domains\Account\Services\BalanceReader;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class ReadAccountBalancesCommand extends Command
{
    protected $signature = 'hisabi:accounts:read-balances
        {account? : An account\'s id, to read only the SMS of its transactions}';

    protected $description = 'Read the balances in stored SMS of transactions on accounts, adding the balance checks they\'re missing';

    public function handle(BalanceReader $reader): int
    {
        $id = $this->argument('account');
        $account = null;

        if ($id !== null) {
            $account = ctype_digit((string) $id) ? Account::query()->find((int) $id) : null;

            if ($account === null) {
                $this->error("There's no account {$id}. Give an account's id, or none to read every account's SMS.");

                return self::FAILURE;
            }
        }

        // Never touches the transactions: only checks are added, one per SMS at most
        $added = $reader->readStored($account?->id);

        $this->line(sprintf(
            'Added %d balance %s from stored SMS%s.',
            $added,
            Str::plural('check', $added),
            $account ? " on {$account->name}" : '',
        ));

        return self::SUCCESS;
    }
}
