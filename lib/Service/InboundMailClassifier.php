<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Service;

/**
 * Pure classification/parsing helpers for inbound mail — no I/O, no config.
 * Every method is deterministic so unit tests can pin the full matrix
 * (spec MH-05/MH-06, ARGUS auto-reply rules).
 *
 * A normalized message is:
 *   array{
 *     from: string, fromName?: string,
 *     to: list<string>, cc: list<string>,
 *     subject: string, messageId: ?string,
 *     internalDate?: ?string, rawHeader?: string,
 *     text: string, html?: string,
 *   }
 */
final class InboundMailClassifier
{
	/**
	 * Dedupe hash — sender-bound so an attacker cannot pre-claim a victim's
	 * Message-ID (ARGUS). Falls back to sender+subject+date+uid when the
	 * Message-ID is missing (both channels share the same shape).
	 */
	public static function msgHash(?string $messageId, string $from, string $subject, ?string $internalDate, int $uid): string
	{
		$from = strtolower(trim($from));
		$mid = strtolower(trim((string)$messageId));
		if ($mid !== '') {
			return hash('sha256', $mid . '|' . $from);
		}
		$base = strtolower(trim(preg_replace('/\s+/', ' ', $subject) ?? $subject));
		return hash('sha256', 'fallback|' . $from . '|' . $base . '|' . (string)$internalDate . '|' . $uid);
	}

	/**
	 * Auto-response / daemon / self-mail detection. Such mail is classified
	 * ignored_auto and never triggers an automatic reply (no backscatter).
	 *
	 * @param array{from: string, subject: string, rawHeader?: string} $msg
	 */
	public static function isAutomated(array $msg, string $ownAddress): bool
	{
		$from = strtolower(trim((string)($msg['from'] ?? '')));
		$raw = strtolower((string)($msg['rawHeader'] ?? ''));

		if ($from === '') {
			return false;
		}
		// Self-mail: the configured address mailing itself (notification echo).
		$ownAddress = strtolower(trim($ownAddress));
		if ($ownAddress !== '' && $from === $ownAddress) {
			return true;
		}
		if (preg_match('/^(mailer-daemon|postmaster|hostmaster|noreply-daemon)@/i', $from) === 1) {
			return true;
		}
		if ($raw === '') {
			return false;
		}
		if (preg_match('/^auto-submitted:\s*(?!no\b)\S+/mi', $raw) === 1) {
			return true;
		}
		if (preg_match('/^precedence:\s*(bulk|list|junk)/mi', $raw) === 1) {
			return true;
		}
		if (preg_match('/^x-autoreply:\s*\S+/mi', $raw) === 1
			|| preg_match('/^x-autorespond:\s*\S+/mi', $raw) === 1
			|| preg_match('/^x-auto-response-suppress:\s*\S+/mi', $raw) === 1) {
			return true;
		}
		// Empty Return-Path (<> or missing angle content) = bounce/daemon.
		if (preg_match('/^return-path:\s*<>\s*$/mi', $raw) === 1) {
			return true;
		}
		if (preg_match('/^list-(id|unsubscribe|post):/mi', $raw) === 1) {
			return true;
		}

		return false;
	}

	/**
	 * Scan To + Cc for the ticket reply address:
	 *   local+{id}-{token}@domain  (tokenized, preferred)
	 *   local+{id}@domain          (legacy, compatibility)
	 * Matching is constrained to the configured inbound mailbox local+domain
	 * so random +{n} addresses elsewhere can't inject tickets.
	 *
	 * @param list<string> $recipients
	 * @return array{id: int, token: ?string, legacy: bool}|null
	 */
	public static function extractReplyTarget(array $recipients, string $inboundAddress): ?array
	{
		$inboundAddress = strtolower(trim($inboundAddress));
		$at = strpos($inboundAddress, '@');
		if ($at === false) {
			return null;
		}
		$local = substr($inboundAddress, 0, $at);
		$domain = substr($inboundAddress, $at + 1);
		if ($local === '' || $domain === '') {
			return null;
		}

		foreach ($recipients as $rcpt) {
			$rcpt = strtolower(trim((string)$rcpt));
			if ($rcpt === '' || !str_ends_with($rcpt, '@' . $domain)) {
				continue;
			}
			$rcptLocal = substr($rcpt, 0, strlen($rcpt) - strlen($domain) - 1);
			// local+{id}-{token} or local+{id}
			if (preg_match('/^' . preg_quote($local, '/') . '\+(\d+)(?:-([a-f0-9]{10}))?$/', $rcptLocal, $m) !== 1) {
				continue;
			}
			$id = (int)$m[1];
			if ($id <= 0) {
				continue;
			}
			$token = isset($m[2]) && $m[2] !== '' ? $m[2] : null;
			return ['id' => $id, 'token' => $token, 'legacy' => $token === null];
		}

		return null;
	}

	/**
	 * Thread fallback (NH-04): match In-Reply-To / References against the
	 * token-bound Message-IDs stamped on outbound customer mail:
	 *   Message-ID: <tc.ticket.{id}-{token}.{uniq}@domain>
	 *   References: <tc.ticket.{id}-{token}@domain>
	 *
	 * In-Reply-To (the direct parent) wins over the References ancestor
	 * chain; within a header the LAST match is the nearest ancestor. The
	 * captured token is verified downstream exactly like an address
	 * token — a fabricated reference classifies ignored_bad_token,
	 * never a comment.
	 *
	 * @return array{id: int, token: ?string, legacy: bool}|null
	 */
	public static function extractThreadTarget(string $rawHeader): ?array
	{
		if ($rawHeader === '') {
			return null;
		}
		// Unfold continuation lines so folded References values still parse.
		$unfolded = preg_replace("/\r?\n[ \t]+/", ' ', str_replace("\r\n", "\n", $rawHeader)) ?? $rawHeader;

		$references = null;
		$inReplyTo = null;
		if (preg_match_all('/^(references|in-reply-to)\s*:(.+)$/mi', $unfolded, $headers, PREG_SET_ORDER) !== false) {
			foreach ($headers as $h) {
				$hit = self::lastThreadMatchInLine($h[2]);
				if ($hit === null) {
					continue;
				}
				if (strtolower($h[1]) === 'in-reply-to') {
					$inReplyTo = $hit;
				} else {
					$references = $hit;
				}
			}
		}

		return $inReplyTo ?? $references;
	}

	/**
	 * Last `tc.ticket.` Message-ID match on one header line — the nearest
	 * ancestor per RFC 5322 References ordering (oldest first).
	 *
	 * @return array{id: int, token: ?string, legacy: bool}|null
	 */
	private static function lastThreadMatchInLine(string $headerLine): ?array
	{
		$found = null;
		if (preg_match_all('/<\s*tc\.ticket\.(\d+)-([a-f0-9]{10})(?:\.[^\s<>,@]+)?\s*@/i', $headerLine, $mm, PREG_SET_ORDER) !== false) {
			foreach ($mm as $m) {
				$id = (int)$m[1];
				if ($id > 0) {
					$found = ['id' => $id, 'token' => strtolower($m[2]), 'legacy' => false];
				}
			}
		}
		return $found;
	}

	/**
	 * Subject fallback: "#123" or "ticket 123" — only used when no address
	 * target exists and require_reply_token is off (spec §9.4).
	 */
	public static function extractSubjectTicketId(string $subject): ?int
	{
		if (preg_match('/#(\d+)/', $subject, $m) === 1) {
			$id = (int)$m[1];
			return $id > 0 ? $id : null;
		}
		if (preg_match('/\bticket\s*(?:#|id[:.\s]*)?(\d+)/i', $subject, $m) === 1) {
			$id = (int)$m[1];
			return $id > 0 ? $id : null;
		}
		return null;
	}

	/**
	 * Delivery-status notification fields, or null when the mail is not a
	 * DSN. Reads headers and already-normalized body text only.
	 *
	 * Detection needs real report evidence: `multipart/report`,
	 * message/delivery-status headers, or machine status fields from a
	 * daemon sender. A human mail quoting "Status:" is not a bounce.
	 *
	 * @return array{recipient: string, action: string, status: string, hard: bool, originalMessageId: string}|null
	 */
	public static function extractDeliveryStatus(string $from, string $rawHeader, string $text): ?array
	{
		$header = str_replace(["\r\n", "\r"], "\n", $rawHeader);
		$body = str_replace(["\r\n", "\r"], "\n", $text);
		$from = strtolower(trim($from));

		$isReport = preg_match('/^content-type:\s*message\/delivery-status\b/im', $header) === 1
			|| (preg_match('/^content-type:\s*multipart\/report\b/im', $header) === 1
				&& preg_match('/report-type\s*=\s*"?delivery-status/i', $header) === 1);
		$daemonFrom = preg_match('/^(mailer-daemon|postmaster|hostmaster)@/i', $from) === 1
			|| preg_match('/^return-path:\s*<>\s*$/mi', $header) === 1;
		$hasStatusFields = preg_match('/^(final-recipient|action|status)\s*:/mi', $body) === 1;
		$xFailed = preg_match('/^x-failed-recipients:\s*(.+)$/mi', $header, $m) === 1 ? trim($m[1]) : '';

		if (!$isReport && !($hasStatusFields && $daemonFrom) && !($xFailed !== '' && $daemonFrom)) {
			return null;
		}

		$recipient = '';
		if ($xFailed !== '') {
			$recipient = trim(explode(',', $xFailed)[0], " \t<>");
		}
		if (!filter_var($recipient, FILTER_VALIDATE_EMAIL)
			&& preg_match('/^final-recipient:\s*(?:rfc822|utf-8)\s*;\s*(\S+)/mi', $body, $m) === 1
		) {
			$recipient = trim($m[1], " \t<>");
		}
		$recipient = strtolower($recipient);
		if (!filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
			$recipient = '';
		}

		$action = preg_match('/^action:\s*(\S+)/mi', $body, $m) === 1 ? strtolower(trim($m[1])) : '';
		$status = preg_match('/^status:\s*(\d+\.\d+\.\d+)/mi', $body, $m) === 1 ? $m[1] : '';
		$original = '';
		foreach (['original-message-id', 'x-original-message-id', 'in-reply-to', 'references'] as $headerName) {
			if (preg_match('/^' . $headerName . ':\s*(.+)$/mi', $header, $m) !== 1
				&& preg_match('/^' . $headerName . ':\s*(.+)$/mi', $body, $m) !== 1
			) {
				continue;
			}
			if (preg_match('/<([^<>\s]+)>/', $m[1], $mm) === 1) {
				$original = $mm[1];
				break;
			}
		}
		if ($recipient === '' && $original === '') {
			return null;
		}
		// 5.x.x is a permanent (hard) failure; 4.x.x is a transient delay.
		$hard = str_starts_with($status, '5') || ($action === 'failed' && !str_starts_with($status, '4'));
		// A delivery-status report with a failed recipient but no machine
		// fields (the report part is often not visible in the normalized body)
		// is still a failure report: delays carry 4.x.x or Action: delayed.
		if (!$hard && $action === '' && $status === '' && $recipient !== '') {
			$hard = true;
		}

		return [
			'recipient' => $recipient,
			'action' => $action,
			'status' => $status,
			'hard' => $hard,
			'originalMessageId' => $original,
		];
	}

	/**
	 * Routing key for the project/category map (spec DEC-27):
	 *  1. named plus-tag on the inbound address (support+billing@ → 'billing')
	 *  2. the full recipient address (alias landing in the same mailbox)
	 *  3. the recipient local part
	 * Numeric tags are never routing keys — they are ticket addresses.
	 *
	 * @param list<string> $recipients
	 * @param array<string, mixed> $routingMap
	 * @return array{project_id: int|null, category: string}|null
	 */
	public static function routingTarget(array $recipients, string $inboundAddress, array $routingMap): ?array
	{
		if ($routingMap === []) {
			return null;
		}
		$inboundAddress = strtolower(trim($inboundAddress));
		$at = strpos($inboundAddress, '@');
		$inLocal = $at !== false ? substr($inboundAddress, 0, $at) : '';
		$inDomain = $at !== false ? substr($inboundAddress, $at + 1) : '';

		foreach ($recipients as $rcpt) {
			$rcpt = strtolower(trim((string)$rcpt));
			if ($rcpt === '') {
				continue;
			}
			// Named plus-tag on the inbound local part.
			if ($inLocal !== '' && $inDomain !== '' && str_ends_with($rcpt, '@' . $inDomain)) {
				$rcptLocal = substr($rcpt, 0, strlen($rcpt) - strlen($inDomain) - 1);
				if (str_starts_with($rcptLocal, $inLocal . '+')) {
					$tag = substr($rcptLocal, strlen($inLocal) + 1);
					if ($tag !== '' && preg_match('/^\d+$/', $tag) !== 1 && isset($routingMap[$tag])) {
						return $routingMap[$tag];
					}
				}
			}
			// Full alias address.
			if (isset($routingMap[$rcpt])) {
				return $routingMap[$rcpt];
			}
			// Local part key.
			$atPos = strpos($rcpt, '@');
			if ($atPos !== false) {
				$lp = substr($rcpt, 0, $atPos);
				if ($lp !== '' && isset($routingMap[$lp])) {
					return $routingMap[$lp];
				}
			}
		}

		return null;
	}

	/**
	 * Authenticate a claimed relay's Reply-To identity (issue #36).
	 *
	 * The From header is forgeable, so a sender listed as a trusted relay may
	 * only re-attribute the customer when it proves itself: a shared token
	 * header and/or a DMARC pass scoped to the admin-configured authserv-id.
	 * Pure: no I/O, no config reads.
	 *
	 * Order is normative: not-listed → no claim; no/invalid Reply-To → no
	 * claim; Reply-To == From → no-op; Reply-To is another relay → refused
	 * (one hop only); proof fails → trustFailed.
	 *
	 * @param array{from?: string, replyTo?: ?string, replyToName?: string, rawHeader?: string} $msg
	 * @param list<array{address: string, token: string, dmarc: bool}> $trustedRelays
	 * @return array{applied: bool, trustFailed: bool, email: ?string, name: string, reason: ?string}
	 */
	public static function resolveRelayClaim(array $msg, array $trustedRelays, string $authservId): array
	{
		$none = ['applied' => false, 'trustFailed' => false, 'email' => null, 'name' => '', 'reason' => null];
		$from = strtolower(trim((string)($msg['from'] ?? '')));
		if ($from === '' || $trustedRelays === []) {
			return $none;
		}

		$relay = null;
		foreach ($trustedRelays as $entry) {
			if (strtolower(trim((string)($entry['address'] ?? ''))) === $from) {
				$relay = $entry;
				break;
			}
		}
		if ($relay === null) {
			return $none;
		}

		$replyTo = strtolower(trim((string)($msg['replyTo'] ?? '')));
		if ($replyTo === '' || filter_var($replyTo, FILTER_VALIDATE_EMAIL) === false) {
			// A relay's own notices/bounces make no claim — ordinary mail.
			return $none;
		}
		if ($replyTo === $from) {
			return $none;
		}
		foreach ($trustedRelays as $entry) {
			if (strtolower(trim((string)($entry['address'] ?? ''))) === $replyTo) {
				return ['applied' => false, 'trustFailed' => true, 'email' => null, 'name' => '', 'reason' => 'relay_chain'];
			}
		}

		$rawHeader = (string)($msg['rawHeader'] ?? '');
		$proof = self::relayProof($relay, $rawHeader, $authservId);
		if ($proof === null) {
			return [
				'applied' => true,
				'trustFailed' => false,
				'email' => $replyTo,
				'name' => (string)($msg['replyToName'] ?? ''),
				'reason' => null,
			];
		}

		return ['applied' => false, 'trustFailed' => true, 'email' => null, 'name' => '', 'reason' => $proof];
	}

	/**
	 * Proof check: pass when EITHER configured mechanism verifies (issue:
	 * "one or both"). Returns null on pass, else the failure reason.
	 *
	 * @param array{address: string, token: string, dmarc: bool} $relay
	 */
	private static function relayProof(array $relay, string $rawHeader, string $authservId): ?string
	{
		$token = (string)($relay['token'] ?? '');
		$dmarc = !empty($relay['dmarc']);
		if ($token === '' && !$dmarc) {
			return 'no_proof';
		}
		if ($token !== '' && self::relayTokenMatches($rawHeader, $token)) {
			return null;
		}
		if ($dmarc && self::relayDmarcPasses($rawHeader, $authservId, (string)($relay['address'] ?? ''))) {
			return null;
		}
		// Deterministic reason when both mechanisms were configured and failed.
		return $token !== '' ? 'token_mismatch' : 'dmarc_fail';
	}

	/**
	 * Any `X-Ticketcheck-Relay-Token:` occurrence matching via hash_equals.
	 * Header name case-insensitive, value trimmed, compared verbatim.
	 */
	private static function relayTokenMatches(string $rawHeader, string $expected): bool
	{
		if ($rawHeader === '' || $expected === '') {
			return false;
		}
		foreach (self::unfoldedHeaderLines($rawHeader) as $line) {
			if (preg_match('/^X-Ticketcheck-Relay-Token:\s*(.*)$/i', $line, $m) === 1
				&& hash_equals($expected, trim($m[1]))) {
				return true;
			}
		}
		return false;
	}

	/**
	 * DMARC proof for a relay address: the first scoped
	 * Authentication-Results must carry dmarc=pass for the relay's domain.
	 */
	private static function relayDmarcPasses(string $rawHeader, string $authservId, string $relayAddress): bool
	{
		$at = strrpos($relayAddress, '@');
		$relayDomain = $at !== false ? strtolower(substr($relayAddress, $at + 1)) : '';
		if ($relayDomain === '') {
			return false;
		}
		$fromDomain = self::dmarcPassedFromDomain($rawHeader, $authservId);
		return $fromDomain !== null && $fromDomain === $relayDomain;
	}

	/**
	 * Sender proof (W1 PM-01): the first Authentication-Results must be
	 * scoped to the configured receiving-MX authserv-id and carry
	 * dmarc=pass for the sender's own domain. Same scoping authority as
	 * the relay proof — one implementation, no second parser.
	 */
	public static function senderDmarcPasses(string $rawHeader, string $authservId, string $senderEmail): bool
	{
		$at = strrpos($senderEmail, '@');
		$senderDomain = $at !== false ? strtolower(substr($senderEmail, $at + 1)) : '';
		if ($senderDomain === '') {
			return false;
		}
		$fromDomain = self::dmarcPassedFromDomain($rawHeader, $authservId);
		return $fromDomain !== null && $fromDomain === $senderDomain;
	}

	/**
	 * The single addr-spec of a message's From header, or null when the
	 * header is absent, repeated (RFC 5322 allows exactly one From) or not a
	 * valid address. Quoted display-name text is never an address.
	 */
	public static function singleFromAddress(string $rawHeader): ?string
	{
		$values = [];
		foreach (self::unfoldedHeaderLines($rawHeader) as $line) {
			if (preg_match('/^From:\s*(.+)$/i', $line, $m) === 1) {
				$values[] = trim($m[1]);
			}
		}
		if (count($values) !== 1) {
			return null;
		}
		$addr = strtolower(\OCA\Ticketcheck\Support\ImapLiveProbe::extractEmailAddress($values[0]));
		return filter_var($addr, FILTER_VALIDATE_EMAIL) !== false ? $addr : null;
	}

	/**
	 * DMARC proof, non-forgeable by construction:
	 *  - only the FIRST Authentication-Results occurrence counts (the MX
	 *    prepends its own; anything below may be attacker-injected),
	 *  - its authserv-id must equal the configured one,
	 *  - `dmarc=pass` must be present,
	 *  - returns `header.from=` (the evaluated From domain, NOT the DKIM
	 *    header.d) from the SAME dmarc clause, or null.
	 */
	private static function dmarcPassedFromDomain(string $rawHeader, string $authservId): ?string
	{
		$authservId = strtolower(trim($authservId));
		if ($authservId === '' || $rawHeader === '') {
			return null;
		}

		$first = null;
		foreach (self::unfoldedHeaderLines($rawHeader) as $line) {
			if (preg_match('/^Authentication-Results:\s*(.+)$/i', $line, $m) === 1) {
				$first = trim($m[1]);
				break;
			}
		}
		if ($first === null) {
			return null;
		}

		// authserv-id = first whitespace-separated atom (optional version
		// number may follow), compared case-insensitively as a hostname.
		if (preg_match('/^(\S+)(?:\s+\d+)?\s*(?:;|$)/', $first, $am) !== 1) {
			return null;
		}
		if (strtolower(rtrim($am[1], ';')) !== $authservId) {
			return null;
		}
		// Bind header.from= to the SAME dmarc result clause: independent
		// substring checks would let `dmarc=pass header.from=good.tld;
		// spf=pass header.from=relay.tld` satisfy both halves. Clauses are
		// `;`-separated; only the FIRST dmarc clause is authoritative, so a
		// dmarc token smuggled into another mechanism's clause text is not
		// a clause.
		$semi = strpos($first, ';');
		$rest = $semi === false ? '' : substr($first, $semi + 1);
		foreach (explode(';', $rest) as $clause) {
			if (preg_match('/^\s*dmarc\s*=\s*([a-z]+)\b(.*)$/i', $clause, $dm) !== 1) {
				continue;
			}
			if (strtolower($dm[1]) !== 'pass') {
				return null;
			}
			if (preg_match('/\bheader\.from\s*=\s*([^\s;]+)/i', $dm[2], $fm) !== 1) {
				return null;
			}
			return strtolower(trim($fm[1], " \t\"'"));
		}
		return null;
	}

	/**
	 * Header block → unfolded, trimmed logical lines.
	 *
	 * @return list<string>
	 */
	private static function unfoldedHeaderLines(string $rawHeader): array
	{
		$unfolded = preg_replace("/\r?\n[ \t]+/", ' ', str_replace("\r\n", "\n", $rawHeader)) ?? $rawHeader;
		$out = [];
		foreach (explode("\n", $unfolded) as $line) {
			$line = trim($line);
			if ($line !== '') {
				$out[] = $line;
			}
		}
		return $out;
	}

	/**
	 * Strip quoted reply history + signatures from a plain-text body.
	 * Bounded and conservative — only trims trailing quote blocks, never the
	 * middle of a message.
	 */
	public static function trimQuotedText(string $text): string
	{
		$lines = explode("\n", str_replace("\r\n", "\n", $text));
		$quoteMarker = '/^(>|on .+ wrote:|am .+ schrieb|from:\s|-----+\s*original|_{5,})/i';

		// Cut at the first quote marker ONLY when the entire tail is quote
		// content — interleaved replies ("First\n> quoted\nSecond") keep
		// their post-quote text instead of losing it silently.
		$cut = null;
		$n = count($lines);
		for ($i = 0; $i < $n; $i++) {
			if (preg_match($quoteMarker, trim($lines[$i])) !== 1) {
				continue;
			}
			$tailAllQuote = true;
			for ($j = $i + 1; $j < $n; $j++) {
				$t = trim($lines[$j]);
				if ($t === '' || str_starts_with($t, '>') || preg_match($quoteMarker, $t) === 1) {
					continue;
				}
				$tailAllQuote = false;
				break;
			}
			if ($tailAllQuote) {
				$cut = $i;
				break;
			}
		}
		if ($cut !== null) {
			$lines = array_slice($lines, 0, $cut);
		}

		// Signature block: "-- " near the end of the remaining body.
		$n = count($lines);
		for ($i = 0; $i < $n; $i++) {
			if (trim($lines[$i]) === '--' && ($n - $i) <= 8) {
				$lines = array_slice($lines, 0, $i);
				break;
			}
		}

		$trimmed = trim(implode("\n", $lines));
		// Never produce an empty comment from over-eager trimming.
		return $trimmed !== '' ? $trimmed : trim($text);
	}

	/**
	 * Body normalization shared by both channels: prefer text, decode the
	 * HTML fallback, cap length on a multibyte boundary.
	 *
	 * HTML→text goes through MailToText: bare strip_tags() leaves
	 * <style>/<script> source as visible "code" and glues every word
	 * together — both made collected mail unreadable (issue #11).
	 */
	public static function normalizeBody(string $text, string $html, int $maxBytes = 40960): string
	{
		$body = trim($text);
		if ($body === '') {
			$body = \OCA\Ticketcheck\Support\MailToText::htmlToText($html);
		} elseif (\OCA\Ticketcheck\Support\MailToText::looksLikeHtml($body)) {
			// Some senders/gateways put a full HTML document into the
			// text/plain part — showing it raw is the same "code" bug.
			$body = \OCA\Ticketcheck\Support\MailToText::htmlToText($body);
		}
		$marker = '';
		if (strlen($body) > $maxBytes) {
			// Spec: truncation must carry the […gekürzt] marker — reserve its
			// bytes so the total still fits the field limit. The marker is
			// appended AFTER quote/signature stripping, which would otherwise
			// slice it off (signature "--" near the tail eats trailing lines).
			$marker = "\n\n[…gekürzt]";
			$body = mb_strcut($body, 0, max(0, $maxBytes - strlen($marker)), 'UTF-8');
		}
		return self::trimQuotedText($body) . $marker;
	}

	/**
	 * Attachment filename hardening (ARGUS): basename, strip bidi/control
	 * chars, cap length — before the name ever reaches storage or UI text.
	 */
	public static function sanitizeFilename(string $name): string
	{
		$name = str_replace("\0", '', $name);
		// Remove bidi/control chars that make displayed names lie (U+202A-E, U+2066-9, etc.).
		$name = (string)preg_replace('/[\x{202A}-\x{202E}\x{2066}-\x{2069}\x{200E}\x{200F}\x{061C}\x{0000}-\x{001F}\x{007F}]/u', '', $name);
		$name = basename(str_replace('\\', '/', $name));
		$name = trim($name);
		if ($name === '' || $name === '.' || $name === '..') {
			return '';
		}
		return mb_strcut($name, 0, 180, 'UTF-8');
	}
}
