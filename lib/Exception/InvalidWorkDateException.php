<?php

declare(strict_types=1);

/**
 * Invalid work date exception
 *
 * @copyright Copyright (c) 2026, Nextcloud GmbH
 * @license AGPL-3.0-or-later
 */

namespace OCA\Ticketcheck\Exception;

use Exception;

/**
 * Exception thrown when work date is invalid or in the future
 */
class InvalidWorkDateException extends Exception
{
    public function __construct(string $message = 'Invalid work date')
    {
        parent::__construct($message, 400);
    }
}