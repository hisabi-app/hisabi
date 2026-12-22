<?php

namespace App\Domains\AI\Mcp\Tools;

use App\Domains\AI\Services\ChangeRecorder;
use App\Domains\Transfer\Models\Transfer;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('add_transfer')]
#[Title('Add a transfer between accounts')]
#[Description(
    'Records money moved between two of the owner\'s accounts, like Add → Transfer in Hisabi: a leg leaving the from account and '
    . 'one arriving on the to account, linked as one transfer. A transfer is never spending or income; a payment into a credit card '
    . 'or a loan is a transfer too (a card payment: the spending was counted when the card was used). Give both accounts by name or '
    . 'id (list_accounts; open ones only), a positive amount, the day it happened in the owner\'s local calendar (YYYY-MM-DD, not in '
    . 'the future), optionally the time it happened today, and a note. Between accounts in different currencies (list_accounts gives '
    . 'each one\'s), amount is what left in the from account\'s currency and received_amount, required then, what arrived in the to '
    . 'account\'s; leave received_amount out when both are in one currency. '
    . 'Use link_transfer instead when both sides are already in Hisabi (find_transactions), and settle_transfer for one side waiting '
    . 'for the other. The change is logged and can be undone with undo_change.'
)]
#[IsDestructive(false)]
class AddTransfer extends TransferTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'from' => $schema->string()->description('The account the money left: its name or id, from list_accounts.')->required(),
            'to' => $schema->string()->description('The account the money arrived on: its name or id, from list_accounts.')->required(),
            'amount' => $schema->number()->description('How much left the from account, a positive number in its currency.')->required(),
            'received_amount' => $schema->number()->description('How much arrived, in the to account\'s currency: required when the two accounts are in different currencies. Leave out otherwise.'),
            'date' => $schema->string()->description('The day it happened, YYYY-MM-DD, in the owner\'s local calendar. Not in the future.')->required(),
            'time' => $schema->string()->description('The owner\'s local time it happened, HH:MM, when it was today: a balance checked earlier the same day still counts after it. Leave out for a day that isn\'t today.'),
            'note' => $schema->string()->description('A note, if any.'),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $request->validate([
            'amount' => ['required', 'numeric', 'gt:0', 'max:' . AddTransaction::MAX_AMOUNT],
            'received_amount' => ['nullable', 'numeric', 'gt:0', 'max:' . AddTransaction::MAX_AMOUNT],
            'date' => ['required', 'string', 'date_format:Y-m-d'],
            'time' => ['nullable', 'string', 'date_format:H:i'],
            'note' => ['nullable', 'string', 'max:1000'],
        ], [
            'amount.required' => 'Give the amount, a positive number like 2000.',
            'amount.numeric' => 'The amount is a positive number, like 2000.',
            'amount.gt' => 'The amount is a positive number, like 2000.',
            'amount.max' => 'The amount is too large.',
            'received_amount.numeric' => 'received_amount is a positive number.',
            'received_amount.gt' => 'received_amount is a positive number.',
            'received_amount.max' => 'received_amount is too large.',
            'date.required' => 'Give the day it happened, YYYY-MM-DD, in the owner\'s local calendar.',
            'date.date_format' => 'Dates must be YYYY-MM-DD, like 2026-01-31.',
            'time.date_format' => 'The time is HH:MM, like 18:30.',
            'note.max' => 'The note is too long; 1000 characters at most.',
        ]);

        $from = $this->accountNamed($request->get('from'), 'from');
        $to = $this->accountNamed($request->get('to'), 'to');
        $this->refuseClosed($from, 'from');
        $this->refuseClosed($to, 'to');

        if ($from->id === $to->id) {
            throw ValidationException::withMessages(['to' => 'A transfer moves money between two different accounts.']);
        }

        $amount = (float) $request->get('amount');
        $received = filled($request->get('received_amount')) ? (float) $request->get('received_amount') : null;

        // One currency, one amount: what left is what arrived
        if ($received !== null && $from->currency === $to->currency && abs($received - $amount) >= 0.0005) {
            throw ValidationException::withMessages(['received_amount' => "{$from->name} and {$to->name} are both in {$from->currency}, so what arrived is what left. Leave received_amount out."]);
        }

        // Two currencies: amount is what left in the from account's, received_amount what arrived in the to account's
        if ($received === null && $from->currency !== $to->currency) {
            throw ValidationException::withMessages(['received_amount' => "{$from->name} is in {$from->currency} and {$to->name} in {$to->currency}: give received_amount, how much arrived in {$to->currency}."]);
        }

        $date = $this->day($request);
        $at = filled($request->get('time')) ? "{$date} " . $request->string('time')->value() . ':00' : $date;
        $note = $request->string('note')->trim()->value() ?: null;

        $result = $this->changes->run(fn (array $result) => $result['summary'], $this->app($request), function (ChangeRecorder $change) use ($from, $to, $amount, $received, $at, $note) {
            $transfer = $this->loaded($this->transfers->create($from->id, $to->id, $amount, $received, $at, $note));

            $change->created($transfer->outTransaction);
            $change->created($transfer->inTransaction);
            $change->created($transfer);

            return [
                'transfer' => $transfer,
                'summary' => 'Added a ' . $this->kindOf($transfer) . ' of ' . $this->money($amount) . " from {$from->name} to {$to->name}",
                'group' => $change->group(),
            ];
        });

        /** @var Transfer $transfer */
        $transfer = $result['transfer'];

        return $this->answer([
            'transfer' => $this->transferRow($transfer),
            'change' => $this->change($result['group'], $result['summary']),
        ]);
    }
}
