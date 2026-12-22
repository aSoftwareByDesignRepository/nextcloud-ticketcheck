<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Support\Mail;

/**
 * The Reply-To / threading decision table (PM-05).
 *
 * One data source for: the contract test (every row asserted against the
 * real {@see ReplyRouting}) and the short help in the inbound-mail settings.
 *
 * The expectation functions below are an INDEPENDENT model of the documented
 * policy - they never call the production code, so a changed branch cannot
 * pass by agreeing with itself.
 */
final class RoutingMatrix
{
	public const TICKET_ID = 42;
	public const INBOUND = 'support@example.com';
	public const CUSTOMER = 'customer@example.com';
	public const RELAY = 'relay@trusted.example';
	public const EXAMPLE_TOKEN = '<token>';

	/** @var list<string> */
	public const PLUS_VALUES = ['on', 'off'];
	/** @var list<string> */
	public const RELAY_VALUES = ['none', 'token', 'dmarc'];
	/** @var list<string> */
	public const ANCHOR_VALUES = ['valid', 'missing', 'mangled'];
	/** @var list<string> */
	public const SUBJECT_VALUES = ['present', 'absent'];
	/** @var list<string> */
	public const SENDER_VALUES = ['matches', 'relay-proven', 'other'];

	/**
	 * @return list<array{
	 *   id: string, plus: string, relay: string, anchor: string,
	 *   subject: string, sender: string,
	 *   replyToShape: string, inboundSource: string, inboundOutcome: string
	 * }>
	 */
	public static function rows(): array
	{
		$rows = [];
		foreach (self::PLUS_VALUES as $plus) {
			foreach (self::RELAY_VALUES as $relay) {
				foreach (self::ANCHOR_VALUES as $anchor) {
					foreach (self::SUBJECT_VALUES as $subject) {
						foreach (self::SENDER_VALUES as $sender) {
							$source = self::expectedSource($plus, $anchor, $subject);
							$rows[] = [
								'id' => 'plus-' . $plus . '.relay-' . $relay . '.anchor-' . $anchor . '.subject-' . $subject . '.sender-' . $sender,
								'plus' => $plus,
								'relay' => $relay,
								'anchor' => $anchor,
								'subject' => $subject,
								'sender' => $sender,
								'replyToShape' => self::expectedReplyToShape($plus),
								'inboundSource' => $source,
								'inboundOutcome' => self::expectedOutcome($source, $sender),
							];
						}
					}
				}
			}
		}

		return $rows;
	}

	/**
	 * Plus addressing on → tokenized +address; off (static Reply-To) → bare
	 * mailbox. Relay attribution does not change the outbound shape.
	 */
	public static function expectedReplyToShape(string $plus): string
	{
		return $plus === 'on' ? ReplyRouting::SHAPE_PLUS_TOKEN : ReplyRouting::SHAPE_STATIC;
	}

	/**
	 * Address target first (only produced when plus addressing is on); then
	 * the thread anchor; then the subject number when no anchor exists.
	 */
	public static function expectedSource(string $plus, string $anchor, string $subject): string
	{
		if ($plus === 'on') {
			return ReplyRouting::SOURCE_ADDRESS;
		}
		if ($anchor === 'valid') {
			return ReplyRouting::SOURCE_THREAD;
		}
		if ($subject === 'present') {
			return ReplyRouting::SOURCE_SUBJECT;
		}

		return ReplyRouting::SOURCE_NONE;
	}

	/**
	 * Any resolved ticket reference still needs the sender to be the ticket's
	 * customer; relay proof re-attributes a sender on CREATE only. No reference
	 * creates a new ticket.
	 */
	public static function expectedOutcome(string $source, string $sender): string
	{
		if ($source === ReplyRouting::SOURCE_NONE) {
			return ReplyRouting::OUTCOME_CREATE;
		}

		return $sender === 'matches' ? ReplyRouting::OUTCOME_COMMENT : ReplyRouting::OUTCOME_UNAUTHORIZED;
	}

	public static function exampleReplyTo(string $plus): string
	{
		return $plus === 'on'
			? 'support+' . self::TICKET_ID . '-' . self::EXAMPLE_TOKEN . '@example.com'
			: self::INBOUND;
	}

	/**
	 * Short settings help, projected from the rows (never hand-written):
	 * one example per distinct routing outcome.
	 *
	 * @return list<array{scenarioKey: string, replyTo: string, sourceKey: string}>
	 */
	public static function shortForm(): array
	{
		$examples = [
			['plus' => 'on', 'anchor' => 'valid', 'subject' => 'present'],
			['plus' => 'off', 'anchor' => 'valid', 'subject' => 'present'],
			['plus' => 'off', 'anchor' => 'missing', 'subject' => 'present'],
			['plus' => 'off', 'anchor' => 'missing', 'subject' => 'absent'],
		];
		$rows = self::rows();
		$out = [];
		foreach ($examples as $example) {
			foreach ($rows as $row) {
				if ($row['plus'] !== $example['plus']
					|| $row['anchor'] !== $example['anchor']
					|| $row['subject'] !== $example['subject']
					|| $row['sender'] !== 'matches'
					|| $row['relay'] !== 'none'
				) {
					continue;
				}
				$out[] = [
					'scenarioKey' => 'routing_help_scenario_' . $row['plus'] . '_' . $row['inboundSource'],
					'replyTo' => self::exampleReplyTo($row['plus']),
					'sourceKey' => 'routing_help_source_' . $row['inboundSource'],
				];
				break;
			}
		}

		return $out;
	}
}
