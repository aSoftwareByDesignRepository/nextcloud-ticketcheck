<?php

declare(strict_types=1);

/**
 * Capture transition busy exception
 *
 * @copyright Copyright (c) 2026, Nextcloud GmbH
 * @license AGPL-3.0-or-later
 */

namespace OCA\Ticketcheck\Exception;

use Exception;

/**
 * Exception thrown when a capture state transition cannot be completed
 * (e.g., lock contention, invalid state transition)
 */
class CaptureTransitionBusyException extends Exception
{
    public function __construct(string $message = 'Capture transition busy', int $code = 409, ?\Throwable $previous = null)
    {
        parent::__construct($message, $code, $previous);
    }
}