<?php

namespace App\Exceptions;

use RuntimeException;

class DomainException extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $errors
     * @param  array<string, string>  $headers
     */
    public function __construct(
        string $message,
        public readonly int $statusCode = 409,
        public readonly string $errorType = 'https://ticketing.local/errors/domain-error',
        public readonly string $title = 'Domain Rule Violation',
        public readonly array $errors = [],
        public readonly array $headers = [],
    ) {
        parent::__construct($message);
    }
}
