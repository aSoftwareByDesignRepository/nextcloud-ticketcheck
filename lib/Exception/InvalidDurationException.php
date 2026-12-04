<?php

declare(strict_types=1);

/**
 * Invalid duration exception
 *
 * @copyright Copyright (c) 2026, Nextcloud GmbH
 * @license AGPL-3.0-or-later
 */

namespace OCA\Ticketcheck\Exception;

use Exception;

/**
 * Exception thrown when duration is out of valid range
 */
class InvalidDurationException extends Exception
{
    public function __construct(string $message = 'Invalid duration')
    {
        parent::__construct($message, 400);
    }
}