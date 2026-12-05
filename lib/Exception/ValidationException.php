<?php

declare(strict_types=1);

/**
 * Validation exception
 *
 * @copyright Copyright (c) 2025, Nextcloud GmbH
 * @license AGPL-3.0-or-later
 */

namespace OCA\Ticketcheck\Exception;

use Exception;

/**
 * Exception thrown when validation fails
 */
class ValidationException extends Exception
{
    private array $errors;

    private string $errorCode;

    public function __construct(array $errors, string $errorCode = 'validation_failed')
    {
        $this->errors = $errors;
        $this->errorCode = $errorCode;
        $message = 'Validation failed: ' . implode(', ', array_map('strval', $errors));
        parent::__construct($message, 400);
    }

    public function getErrorCode(): string
    {
        return $this->errorCode;
    }

    public function getErrors(): array
    {
        return $this->errors;
    }
}

