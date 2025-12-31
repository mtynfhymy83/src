<?php

namespace App\Exceptions;

use Exception;

class ValidationException extends Exception
{
    protected array $errors;
    protected int $statusCode;

    public function __construct($message, $errors = [], $statusCode = 400)
    {
        parent::__construct($message);
        $this->errors = is_array($errors) ? $errors : [$errors];
        $this->statusCode = $statusCode;
    }

    public function getErrors(): array
    {
        return $this->errors;
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }
}






