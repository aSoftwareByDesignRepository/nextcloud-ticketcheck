<?php

declare(strict_types=1);

/**
 * Capture idempotency mismatch exception
 *
 * @copyright Copyright (c) 2026, Nextcloud GmbH
 * @license AGPL-3.0-or-later
 */

namespace OCA\Ticketcheck\Exception;

use Exception;

/**
 * Exception thrown when the same clientCaptureId is used with a different payload
 */
class CaptureIdempotencyMismatchException extends Exception
{
    public function __construct(string $message = 'Capture idempotency mismatch')
    {
        parent::__construct($message, 409);
    }
}