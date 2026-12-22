<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit\Db;

use OCA\Ticketcheck\Db\InboundMessage;
use OCA\Ticketcheck\Db\InboundMessageMapper;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;

class InboundMessageMapperReviewTest extends TestCase
{
	private function mapper(): InboundMessageMapper
	{
		return new InboundMessageMapper($this->createMock(IDBConnection::class));
	}

	public function testSanitizeReviewActionsAllowsOnlyIgnoredReviewSet(): void
	{
		$mapper = $this->mapper();
		$method = new \ReflectionMethod(InboundMessageMapper::class, 'sanitizeReviewActions');

		$allowed = $method->invoke($mapper, [
			InboundMessage::ACTION_IGNORED_CAP,
			InboundMessage::ACTION_IGNORED_UNAUTHORIZED,
			InboundMessage::ACTION_IGNORED_NO_TICKET,
			InboundMessage::ACTION_IGNORED_BAD_TOKEN,
			InboundMessage::ACTION_IGNORED_POLICY,
			InboundMessage::ACTION_IGNORED_EMPTY,
			InboundMessage::ACTION_IGNORED_RELAY_AUTH,
			InboundMessage::ACTION_IGNORED_SENDER_UNVERIFIED,
			InboundMessage::ACTION_TICKET_CREATED,
			InboundMessage::ACTION_COMMENT,
			InboundMessage::ACTION_PROCESSING,
			InboundMessage::ACTION_IGNORED_AUTO,
			InboundMessage::ACTION_ERROR_RETRYABLE,
			InboundMessage::ACTION_ERROR_PERMANENT,
			'not_a_real_action',
			123,
		]);

		self::assertSame([
			InboundMessage::ACTION_IGNORED_CAP,
			InboundMessage::ACTION_IGNORED_UNAUTHORIZED,
			InboundMessage::ACTION_IGNORED_NO_TICKET,
			InboundMessage::ACTION_IGNORED_BAD_TOKEN,
			InboundMessage::ACTION_IGNORED_POLICY,
			InboundMessage::ACTION_IGNORED_EMPTY,
			InboundMessage::ACTION_IGNORED_RELAY_AUTH,
			InboundMessage::ACTION_IGNORED_SENDER_UNVERIFIED,
		], $allowed);
	}

	public function testSanitizeReviewActionsDeduplicates(): void
	{
		$mapper = $this->mapper();
		$method = new \ReflectionMethod(InboundMessageMapper::class, 'sanitizeReviewActions');

		$allowed = $method->invoke($mapper, [
			InboundMessage::ACTION_IGNORED_CAP,
			InboundMessage::ACTION_IGNORED_CAP,
		]);

		self::assertSame([InboundMessage::ACTION_IGNORED_CAP], $allowed);
	}

	public function testReviewActionsConstantMatchesMapperAllowlist(): void
	{
		self::assertSame([
			InboundMessage::ACTION_IGNORED_CAP,
			InboundMessage::ACTION_IGNORED_UNAUTHORIZED,
			InboundMessage::ACTION_IGNORED_NO_TICKET,
			InboundMessage::ACTION_IGNORED_BAD_TOKEN,
			InboundMessage::ACTION_IGNORED_POLICY,
			InboundMessage::ACTION_IGNORED_EMPTY,
			InboundMessage::ACTION_IGNORED_RELAY_AUTH,
			InboundMessage::ACTION_IGNORED_SENDER_UNVERIFIED,
		], \OCA\Ticketcheck\Service\InboundMailConfigService::reviewActions());
	}
}
