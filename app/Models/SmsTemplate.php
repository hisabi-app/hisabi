<?php

namespace App\Models;

use App\BusinessLogic\SmsTemplates;

class SmsTemplate
{
    protected $body;
    protected $data;
    protected $direction;
    protected $transfer;

    public function __construct(String $body, array $data, string $direction = SmsTemplates::OUT, ?string $transfer = null)
    {
        $this->body = $body;
        $this->data = $data;
        $this->direction = $direction;
        $this->transfer = $transfer;
    }

    public static function make(String $body, array $data, string $direction = SmsTemplates::OUT, ?string $transfer = null): SmsTemplate
    {
        return new static($body, $data, $direction, $transfer);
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

    public function toArray(): array
    {
        return [
            'body' => $this->body,
            'data' => $this->data,
        ];
    }
}
