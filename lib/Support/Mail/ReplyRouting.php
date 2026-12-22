<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Support\Mail;

use OCA\Ticketcheck\Service\InboundMailClassifier;

/**
 * One implementation of the outbound Reply-To shape and the inbound target
 * precedence (PM-05).
 *
 * Both the mail sender (EmailService/ReplyTokenService) and the inbound
 * pipeline (InboundEmailService) consume this class; the RoutingMatrix
 * contract test drives the same functions, so a changed branch cannot pass
 * unnoticed.
 */
final class ReplyRouting
{
	public const SHAPE_NONE = 'none';
	public const SHAPE_STATIC = 'static';
	public const SHAPE_PLUS_LEGACY = 'plus-legacy';
	public const SHAPE_PLUS_TOKEN = 'plus-token';

	public const SOURCE_ADDRESS = 'address';
	public const SOURCE_THREAD = 'thread';
	public const SOURCE_SUBJECT = 'subject';
	public const SOURCE_NONE = 'none';

	/**
	 * The outbound Reply-To address (and the shape it took).
	 *
	 * @return array{address: string, shape: string}
	 */
	public static function outboundReplyTo(
		string $inboundAddress,
		?int $ticketId,
		string $token,
		bool $staticReplyTo,
	): array {
		$inboundAddress = strtolower(trim($inboundAddress));
		if ($inboundAddress === '' || !filter_var($inboundAddress, FILTER_VALIDATE_EMAIL)) {
			return ['address' => '', 'shape' => self::SHAPE_NONE];
		}
		// Static Reply-To mode: providers that reject +addressing outright
		// (e.g. "550 no such mailbox") get the bare mailbox address - reply
		// routing then relies on the token-bound thread anchor (NH-04) and,
		// when allowed, the subject ticket number.
		if ($ticketId === null || $ticketId <= 0 || $staticReplyTo) {
			return ['address' => $inboundAddress, 'shape' => self::SHAPE_STATIC];
		}
		$atPos = strpos($inboundAddress, '@');
		$localPart = $atPos !== false ? substr($inboundAddress, 0, $atPos) : 'support';
		$domain = $atPos !== false ? substr($inboundAddress, $atPos + 1) : 'localhost';
		if ($token !== '') {
			return [
				'address' => $localPart . '+' . $ticketId . '-' . $token . '@' . $domain,
				'shape' => self::SHAPE_PLUS_TOKEN,
			];
		}

		return [
			'address' => $localPart . '+' . $ticketId . '@' . $domain,
			'shape' => self::SHAPE_PLUS_LEGACY,
		];
	}

	/**
	 * Inbound target precedence exactly as the pipeline applies it:
	 * plus address → thread anchor → subject number (only when the
	 * token-required policy is off).
	 *
	 * @param list<string> $recipients
	 * @return array{source: string, target: ?array{id: int, token: ?string, legacy: bool}, ticketId: ?int}
	 */
	public static function inboundTarget(
		array $recipients,
		string $inboundAddress,
		string $rawHeader,
		string $subject,
		bool $requireReplyToken,
	): array {
		$target = InboundMailClassifier::extractReplyTarget($recipients, $inboundAddress);
		if ($target !== null) {
			return ['source' => self::SOURCE_ADDRESS, 'target' => $target, 'ticketId' => $target['id']];
		}
		$target = InboundMailClassifier::extractThreadTarget($rawHeader);
		if ($target !== null) {
			return ['source' => self::SOURCE_THREAD, 'target' => $target, 'ticketId' => $target['id']];
		}
		if (!$requireReplyToken) {
			$id = InboundMailClassifier::extractSubjectTicketId($subject);
			if ($id !== null) {
				// The subject fallback carries no target: there is no token to
				// verify and no legacy-plus branch to report.
				return ['source' => self::SOURCE_SUBJECT, 'target' => null, 'ticketId' => $id];
			}
		}

		return ['source' => self::SOURCE_NONE, 'target' => null, 'ticketId' => null];
	}

	public const OUTCOME_COMMENT = 'comment';
	public const OUTCOME_BAD_TOKEN = 'ignored_bad_token';
	public const OUTCOME_UNAUTHORIZED = 'ignored_unauthorized';
	public const OUTCOME_CREATE = 'create';

	/**
	 * The pure part of the comment decision in InboundEmailService: token /
	 * legacy policy first, then sender authorization. I/O (ticket lookup,
	 * comment write) stays in the service.
	 *
	 * @param ?array{id: int, token: ?string, legacy: bool} $target
	 * @return array{outcome: string, reason: ?string, legacyAccepted: bool}
	 */
	public static function replyDecision(
		?array $target,
		string $customerEmail,
		string $from,
		bool $requireReplyToken,
		bool $tokenValid,
	): array {
		$legacyAccepted = false;
		if ($target !== null && !empty($target['token'])) {
			if (!$tokenValid) {
				return ['outcome' => self::OUTCOME_BAD_TOKEN, 'reason' => 'token_mismatch', 'legacyAccepted' => false];
			}
		} elseif ($target !== null && !empty($target['legacy'])) {
			if ($requireReplyToken) {
				return ['outcome' => self::OUTCOME_BAD_TOKEN, 'reason' => 'token_required', 'legacyAccepted' => false];
			}
			$legacyAccepted = true;
		}
		// Sender authz: only the ticket's customer may comment — agent mail
		// must never fabricate customer comments (From is spoofable).
		if ($customerEmail === '' || $customerEmail !== $from) {
			return ['outcome' => self::OUTCOME_UNAUTHORIZED, 'reason' => 'sender_mismatch', 'legacyAccepted' => $legacyAccepted];
		}

		return ['outcome' => self::OUTCOME_COMMENT, 'reason' => null, 'legacyAccepted' => $legacyAccepted];
	}
}
