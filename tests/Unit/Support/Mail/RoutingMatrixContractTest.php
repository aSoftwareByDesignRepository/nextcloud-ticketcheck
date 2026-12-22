<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit\Support\Mail;

use OCA\Ticketcheck\Service\InboundMailClassifier;
use OCA\Ticketcheck\Service\ReplyTokenService;
use OCA\Ticketcheck\Support\Mail\ReplyRouting;
use OCA\Ticketcheck\Support\Mail\RoutingMatrix;
use OCP\IConfig;
use PHPUnit\Framework\TestCase;

/**
 * PM-05: every row of the decision table is asserted against the real
 * outbound address builder, the real inbound precedence and the real reply
 * decision. A changed routing branch cannot pass this suite.
 */
class RoutingMatrixContractTest extends TestCase
{
	private ReplyTokenService $tokens;
	private string $token;

	protected function setUp(): void
	{
		parent::setUp();
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValue')->willReturnCallback(
			static fn (string $key, mixed $default = null): mixed => $key === 'secret' ? 'matrix-test-secret' : $default
		);
		$this->tokens = new ReplyTokenService($config);
		$this->token = $this->tokens->token(RoutingMatrix::TICKET_ID, RoutingMatrix::CUSTOMER);
	}

	public function testEveryRowMatchesTheRealOutboundAndInboundRouting(): void
	{
		$rows = RoutingMatrix::rows();
		self::assertCount(108, $rows);

		foreach ($rows as $row) {
			$id = $row['id'];
			$static = $row['plus'] === 'off';

			// ----- outbound address -----
			$outbound = ReplyRouting::outboundReplyTo(
				RoutingMatrix::INBOUND,
				RoutingMatrix::TICKET_ID,
				$this->token,
				$static,
			);
			self::assertSame($row['replyToShape'], $outbound['shape'], $id . ' reply-to shape');
			self::assertNotSame('', $outbound['address'], $id . ' address');

			$roundTrip = InboundMailClassifier::extractReplyTarget([$outbound['address']], RoutingMatrix::INBOUND);
			if ($row['plus'] === 'on') {
				self::assertNotNull($roundTrip, $id . ' plus address must round-trip');
				self::assertSame(RoutingMatrix::TICKET_ID, $roundTrip['id'], $id);
				self::assertSame($this->token, $roundTrip['token'], $id);
			} else {
				self::assertSame(RoutingMatrix::INBOUND, $outbound['address'], $id);
				self::assertNull($roundTrip, $id . ' static address carries no plus tag');
			}

			// ----- inbound message fixture -----
			$recipients = [$outbound['address']];
			$rawHeader = match ($row['anchor']) {
				'valid' => "References: <tc.ticket." . RoutingMatrix::TICKET_ID . '-' . $this->token . "@example.com>\r\n",
				'mangled' => "References: <tc.ticket." . RoutingMatrix::TICKET_ID . "-zzzzzzzzzz@example.com>\r\n",
				default => '',
			};
			$subject = $row['subject'] === 'present' ? 'Re: [TicketCheck] #' . RoutingMatrix::TICKET_ID . ' please help' : 'Re: please help';
			$route = ReplyRouting::inboundTarget(
				$recipients,
				RoutingMatrix::INBOUND,
				$rawHeader,
				$subject,
				false,
			);
			self::assertSame($row['inboundSource'], $route['source'], $id . ' inbound source');

			// ----- token verification + reply decision -----
			$tokenValid = true;
			if ($route['target'] !== null && $route['target']['token'] !== null) {
				$tokenValid = $this->tokens->verify(
					(int)$route['ticketId'],
					(string)$route['target']['token'],
					RoutingMatrix::CUSTOMER,
				);
				self::assertTrue($tokenValid, $id . ' matrix token must verify');
			}
			$from = match ($row['sender']) {
				'matches' => RoutingMatrix::CUSTOMER,
				'relay-proven' => RoutingMatrix::RELAY,
				default => 'stranger@example.com',
			};
			$decision = ReplyRouting::replyDecision(
				$route['target'],
				RoutingMatrix::CUSTOMER,
				$from,
				false,
				$tokenValid,
			);
			$actualOutcome = $route['ticketId'] === null ? ReplyRouting::OUTCOME_CREATE : $decision['outcome'];
			self::assertSame($row['inboundOutcome'], $actualOutcome, $id . ' outcome');
		}
	}

	public function testEveryDimensionValueIsExercised(): void
	{
		$rows = RoutingMatrix::rows();
		foreach (['plus' => RoutingMatrix::PLUS_VALUES, 'relay' => RoutingMatrix::RELAY_VALUES,
			'anchor' => RoutingMatrix::ANCHOR_VALUES, 'subject' => RoutingMatrix::SUBJECT_VALUES,
			'sender' => RoutingMatrix::SENDER_VALUES] as $dimension => $values) {
			$seen = array_values(array_unique(array_map(static fn (array $r): string => $r[$dimension], $rows)));
			sort($seen);
			$expected = $values;
			sort($expected);
			self::assertSame($expected, $seen, $dimension);
		}
	}

	public function testSubjectFallbackIsDisabledWhenTokenRequired(): void
	{
		$route = ReplyRouting::inboundTarget([RoutingMatrix::INBOUND], RoutingMatrix::INBOUND, '', 'Re: #42', true);
		self::assertSame(ReplyRouting::SOURCE_NONE, $route['source']);
		self::assertNull($route['ticketId']);
	}

	public function testLegacyPlusPolicy(): void
	{
		$legacy = ['id' => 42, 'token' => null, 'legacy' => true];

		$required = ReplyRouting::replyDecision($legacy, RoutingMatrix::CUSTOMER, RoutingMatrix::CUSTOMER, true, true);
		self::assertSame(ReplyRouting::OUTCOME_BAD_TOKEN, $required['outcome']);
		self::assertSame('token_required', $required['reason']);

		$accepted = ReplyRouting::replyDecision($legacy, RoutingMatrix::CUSTOMER, RoutingMatrix::CUSTOMER, false, true);
		self::assertSame(ReplyRouting::OUTCOME_COMMENT, $accepted['outcome']);
		self::assertTrue($accepted['legacyAccepted']);

		$unauthorized = ReplyRouting::replyDecision($legacy, RoutingMatrix::CUSTOMER, 'other@example.com', false, true);
		self::assertSame(ReplyRouting::OUTCOME_UNAUTHORIZED, $unauthorized['outcome']);
		self::assertSame('sender_mismatch', $unauthorized['reason']);
	}

	public function testForgedThreadTokenIsRejectedBeforeSenderAuthz(): void
	{
		$forged = ['id' => 42, 'token' => '0123456789', 'legacy' => false];
		$decision = ReplyRouting::replyDecision($forged, RoutingMatrix::CUSTOMER, RoutingMatrix::CUSTOMER, false, false);
		self::assertSame(ReplyRouting::OUTCOME_BAD_TOKEN, $decision['outcome']);
		self::assertSame('token_mismatch', $decision['reason']);
	}

	public function testShortFormIsProjectedFromTheRows(): void
	{
		$short = RoutingMatrix::shortForm();
		self::assertCount(4, $short);
		$sources = array_map(static fn (array $r): string => $r['inboundSource'], RoutingMatrix::rows());
		$scenarios = [];
		foreach ($short as $entry) {
			self::assertNotSame('', $entry['replyTo']);
			self::assertContains($entry['sourceKey'], array_map(static fn (string $s): string => 'routing_help_source_' . $s, $sources));
			self::assertStringStartsWith('routing_help_scenario_', $entry['scenarioKey']);
			$scenarios[] = $entry['scenarioKey'];
		}
		self::assertSame($scenarios, array_values(array_unique($scenarios)));
	}
}
