<?php
declare(strict_types=1);

namespace App\Core;

final class HttpException extends \RuntimeException
{
    public function __construct(public readonly int $status, string $message = '')
    {
        parent::__construct($message ?: match ($status) {
            403 => 'You do not have permission to perform this action.',
            404 => 'The requested record or page was not found.',
            419 => 'Your session has expired. Please refresh the page and try again.',
            429 => 'Too many requests. Please wait and try again.',
            default => 'Request failed.',
        });
    }
}
