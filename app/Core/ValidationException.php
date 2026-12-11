<?php
declare(strict_types=1);

namespace App\Core;

/** Thrown by Validator / services; rendered as 422 JSON or redirect-back with errors. */
final class ValidationException extends \RuntimeException
{
    public function __construct(public readonly array $errors, string $message = 'Please correct the highlighted fields.')
    {
        parent::__construct($message);
    }

    public static function one(string $field, string $message): self
    {
        return new self([$field => $message], $message);
    }
}
