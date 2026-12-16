<?php

namespace App\Contracts;

if (!defined('ABSPATH')) exit;

class ClientResponse
{
    public ?array $data;
    public ?string $error;
    public ?int $statusCode;
    public ?string $rawBody;
    public string $source;

    public function __construct(
        ?array $data = null,
        ?string $error = null,
        ?int $statusCode = null,
        ?string $rawBody = null,
        string $source = 'cliniko'
    )
    {
        $this->data = $data;
        $this->error = $error;
        $this->statusCode = $statusCode;
        $this->rawBody = $rawBody;
        $this->source = $source;
    }

    public function isSuccessful(): bool
    {
        return $this->error === null;
    }
}
