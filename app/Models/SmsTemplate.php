<?php

namespace App\Models;

use App\BusinessLogic\SmsTemplates;

class SmsTemplate
{
    protected $body;
    protected $data;
    protected $direction;

    public function __construct(String $body, array $data, string $direction = SmsTemplates::OUT)
    {
        $this->body = $body;
        $this->data = $data;
        $this->direction = $direction;
    }

    public static function make(String $body, array $data, string $direction = SmsTemplates::OUT): SmsTemplate
    {
        return new static($body, $data, $direction);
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

    public function toArray(): array
    {
        return [
            'body' => $this->body,
            'data' => $this->data,
        ];
    }
}
