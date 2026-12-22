<?php

namespace App\BusinessLogic;

use App\Domains\Account\Services\BalanceReader;
use App\Domains\Sms\Models\Sms;
use App\Domains\Transaction\Models\Transaction;
use App\Contracts\SmsParser;
use Illuminate\Support\Collection;
use App\Contracts\SmsTemplateDetector;
use App\Contracts\SmsTransactionProcessor as SmsTransactionProcessorContract;

class SmsTransactionProcessor implements SmsTransactionProcessorContract
{
    protected SmsTemplateDetector $smsTemplateDetector;
    protected SmsParser $smsParser;
    protected BalanceReader $balanceReader;

    public function __construct(SmsTemplateDetector $smsTemplateDetector, SmsParser $smsParser, BalanceReader $balanceReader)
    {
        $this->smsTemplateDetector = $smsTemplateDetector;
        $this->smsParser = $smsParser;
        $this->balanceReader = $balanceReader;
    }

    public function process($sms, $defaultDate = null): Collection
    {
        $processedSmsModels = collect();

        $smsString = $sms instanceof Sms ? $sms->body : $sms;

        foreach($this->split($smsString) as $smsBody) {
            $processedSmsModels->push($this->read($sms instanceof Sms ? $sms : $smsBody, $smsBody, $defaultDate));
        }

        return $processedSmsModels;
    }

    public function processMessage(string|Sms $message, $defaultDate = null, array $attributes = []): Sms
    {
        return $this->read($message, $message instanceof Sms ? $message->body : $message, $defaultDate, $attributes);
    }

    protected function read($sms, string $smsBody, $defaultDate = null, array $attributes = []): Sms
    {
        $template = $this->smsTemplateDetector->detect($smsBody);
        $smsModel = $this->smsParser->parse($sms, $template);
        $smsModel->fill($attributes);
        $smsModel->setDefaultDateIfNotFound($defaultDate);

        $transaction = $template ? Transaction::tryCreateFromSms($smsModel, $template) : null;

        if($transaction) {
            $smsModel['transaction_id'] = $transaction->id;
        }

        $smsModel->save();

        // The balance the bank wrote in it, as a check on the account its transaction is on (none without one)
        if($transaction) {
            $this->balanceReader->fromSms($smsModel, $smsBody, $transaction);
        }

        return $smsModel;
    }

    /**
     * One message per line, except where the next lines match a multi-line template together.
     */
    public function split(string $text): array
    {
        $lines = collect(preg_split('/\r\n|\r|\n/', $text))
            ->map(fn ($line) => trim($line))
            ->filter(fn ($line) => $line !== '')
            ->values()
            ->all();

        $blockSizes = SmsTemplates::all()
            ->map(fn (array $template) => SmsTemplates::lines($template['body']))
            ->filter(fn ($size) => $size > 1)
            ->unique()
            ->sortDesc();

        $messages = [];

        for($i = 0; $i < count($lines); $i++) {
            foreach($blockSizes as $size) {
                $block = implode("\n", array_slice($lines, $i, $size));
                $template = $this->smsTemplateDetector->detect($block);

                if($template && substr_count($template->body(), "\n") + 1 === $size) {
                    $messages[] = $block;
                    $i += $size - 1;

                    continue 2;
                }
            }

            $messages[] = $lines[$i];
        }

        return $messages;
    }
}
