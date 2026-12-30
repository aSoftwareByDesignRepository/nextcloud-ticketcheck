<?php

declare(strict_types=1);

/**
 * @copyright Copyright (c) 2026, Nextcloud GmbH
 * @license AGPL-3.0-or-later
 */

namespace OCA\Ticketcheck\Service;

use OCP\IConfig;

/**
 * Single app-side resolver for the configured Nextcloud instance name (#38).
 *
 * Theming stores the display name as the `name` app value of the `theming`
 * app (the same source `\OCP\Defaults::getName()` ultimately reads). The
 * IConfig read is used directly instead of Defaults because the latter
 * reaches into \OC::$server internally, which makes unit testing harder and
 * couples templates to the server locator.
 *
 * Every consumer must use this one resolver rather than hardcoding
 * "Nextcloud" in instance-facing labels.
 */
final class InstanceBrandService
{
    /** Literal fallback used when no themed name is configured. */
    public const FALLBACK_NAME = 'Nextcloud';

    public function __construct(
        private readonly IConfig $config,
    ) {
    }

    /**
     * The trimmed themed instance name, or the literal "Nextcloud" fallback.
     */
    public function name(): string
    {
        $name = trim((string)$this->config->getAppValue('theming', 'name', self::FALLBACK_NAME));
        return $name !== '' ? $name : self::FALLBACK_NAME;
    }
}
