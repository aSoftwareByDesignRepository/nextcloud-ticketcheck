<?php

declare(strict_types=1);

/**
 * Capture not found exception
 *
 * @copyright Copyright (c) 2026, Nextcloud GmbH
 * @license AGPL-3.0-or-later
 */

namespace OCA\Ticketcheck\Exception;

use Exception;

/**
 * Exception thrown when a capture is not found
 */
class CaptureNotFoundException extends Exception
{
    public function __construct(string $message = 'Capture not found')
    {
        parent::__construct($message, 404);
    }
}