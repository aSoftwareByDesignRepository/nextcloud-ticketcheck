<?php

declare(strict_types=1);

/**
 * Capture version conflict exception
 *
 * @copyright Copyright (c) 2026, Nextcloud GmbH
 * @license AGPL-3.0-or-later
 */

namespace OCA\Ticketcheck\Exception;

use Exception;

/**
 * Exception thrown when a capture version conflict is detected (stale expectedUpdatedAt)
 */
class CaptureVersionConflictException extends Exception
{
    public function __construct(string $message = 'Capture version conflict')
    {
        parent::__construct($message, 409);
    }
}