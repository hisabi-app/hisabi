<?php

namespace App\Models;

use App\BusinessLogic\SmsTemplates;

class SmsTemplate
{
    protected $body;
    protected $data;
    protected $direction;
    protected $transfer;
    protected $refund;

    public function __construct(String $body, array $data, string $direction = SmsTemplates::OUT, ?string $transfer = null, bool $refund = false)
    {
        $this->body = $body;
        $this->data = $data;
        $this->direction = $direction;
        $this->transfer = $transfer;
        $this->refund = $refund;
    }

    public static function make(String $body, array $data, string $direction = SmsTemplates::OUT, ?string $transfer = null, bool $refund = false): SmsTemplate
    {
        return new static($body, $data, $direction, $transfer, $refund);
    }

    public function body()
    {
        return $this->body;
    }

    public function data()
    {
        return $this->data;
    }

    // Which way the money moved: out unless the template says in
    public function direction(): string
    {
        return $this->direction;
    }

    // out or in when the message is a move between the owner's own accounts (a transfer leg), else null
    public function transfer(): ?string
    {
        return $this->transfer;
    }

    // Money a merchant gave back: stored as a refund at its brand (Transaction::shape()), never as more spending
    public function refund(): bool
    {
        return $this->refund;
    }

    public function toArray(): array
    {
        return [
            'body' => $this->body,
            'data' => $this->data,
        ];
    }
}
