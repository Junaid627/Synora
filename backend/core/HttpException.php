<?php
declare(strict_types=1);

final class HttpException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $status = 400,
        public readonly string $errorCode = 'error',
        public readonly array $errors = []
    ) {
        parent::__construct($message);
    }
}
