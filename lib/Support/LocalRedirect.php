<?php

declare(strict_types=1);

/**
 * @copyright Copyright (c) 2026, Nextcloud GmbH
 * @license AGPL-3.0-or-later
 */

namespace OCA\Ticketcheck\Support;

/**
 * Validates a request URI before it is used as a local login redirect target
 * (spec §9.2, NN-01 open-redirect / CRLF-injection veto, issue #37).
 *
 * The rule is deliberately narrow: only same-site, root-relative path+query
 * strings are accepted. Anything carrying a scheme, a protocol-relative host,
 * a backslash, CR/LF, or an excessive length is rejected so callers can omit
 * the redirect parameter instead of echoing an untrusted target.
 */
final class LocalRedirect
{
    /** Maximum accepted target length (bytes). */
    public const MAX_LENGTH = 2048;

    private function __construct()
    {
    }

    /**
     * Return the URI unchanged when it is a safe local path+query, otherwise null.
     */
    public static function safeTarget(?string $uri): ?string
    {
        if ($uri === null || $uri === '') {
            return null;
        }
        if (strlen($uri) > self::MAX_LENGTH) {
            return null;
        }
        // Header injection: never allow raw line breaks in the target.
        if (preg_match('/[\r\n]/', $uri) === 1) {
            return null;
        }
        // Browsers normalise backslashes to slashes in URLs, so `/\evil` can
        // become `//evil` (protocol-relative) after normalisation.
        if (str_contains($uri, '\\')) {
            return null;
        }
        // Any leading scheme (http:, https:, javascript:, data:, ...).
        if (preg_match('/^[a-z][a-z0-9+.-]*:/i', $uri) === 1) {
            return null;
        }
        // Only root-relative local paths are valid.
        if (!str_starts_with($uri, '/')) {
            return null;
        }
        // Protocol-relative URL (`//host/path`) — inherits the current scheme
        // but switches the host.
        if (str_starts_with($uri, '//')) {
            return null;
        }
        return $uri;
    }
}
