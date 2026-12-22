<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit\Support\Mail;

use OCA\Ticketcheck\Support\Mail\TicketMail;
use PHPUnit\Framework\TestCase;

/**
 * PM-04a: the envelope is the one description of an outbound mail.
 */
class TicketMailTest extends TestCase
{
	private function mail(array $overrides = []): TicketMail
	{
		return new TicketMail(
			$overrides['to'] ?? ['customer@example.com' => 'Customer'],
			$overrides['cc'] ?? [],
			$overrides['subject'] ?? 'Ticket #42',
			$overrides['textBody'] ?? 'Hello',
			$overrides['htmlBody'] ?? '<p>Hello</p>',
			$overrides['attachments'] ?? [],
			$overrides['headers'] ?? [
				'messageId' => 'tc.ticket.42-abcdef0123.ab12cd34@example.com',
				'references' => 'tc.ticket.42-abcdef0123@example.com',
				'autoSubmitted' => 'auto-generated',
				'xAutoResponseSuppress' => 'All',
				'replyTo' => 'support+42-abcdef0123@example.com',
			],
			$overrides['from'] ?? 'support@example.com',
			$overrides['fromName'] ?? 'Support',
		);
	}

	public function testHeaderBoundStringsAreNormalizedOnce(): void
	{
		$mail = $this->mail([
			'subject' => "Hi\r\nBcc: evil@example.com",
			'fromName' => "Support\r\nBcc: evil@example.com",
			'attachments' => [[
				'filename' => "a\"\r\nBcc: evil@example.com.pdf\0",
				'mime' => 'Application/PDF; x',
				'data' => 'x',
			]],
		]);
		self::assertSame('HiBcc: evil@example.com', $mail->subject);
		self::assertSame('SupportBcc: evil@example.com', $mail->fromName);
		self::assertSame('aBcc: evil@example.com.pdf', $mail->attachments[0]['filename']);
		self::assertSame('application/octet-stream', $mail->attachments[0]['mime']);
	}

	public function testAttachmentNameIsCappedAndDefaults(): void
	{
		$long = str_repeat('ä', 300);
		$mail = $this->mail(['attachments' => [
			['filename' => $long, 'mime' => 'text/plain', 'data' => 'a'],
			['filename' => '', 'mime' => 'text/plain', 'data' => 'b'],
			['filename' => '..', 'mime' => 'text/plain', 'data' => 'c'],
		]]);
		self::assertSame(TicketMail::MAX_ATTACHMENT_NAME, mb_strlen($mail->attachments[0]['filename']));
		self::assertSame('attachment.bin', $mail->attachments[1]['filename']);
		self::assertSame('attachment.bin', $mail->attachments[2]['filename']);
	}

	public function testAddressNamesAreSingleLineAndEmptyAddressesDropped(): void
	{
		$mail = $this->mail([
			'to' => ["customer@example.com" => "Customer\r\nBcc: x", '' => 'nobody'],
			'cc' => ['boss@example.com' => "Boss\n"],
		]);
		self::assertSame(['customer@example.com' => 'CustomerBcc: x'], $mail->to);
		self::assertSame(['boss@example.com' => 'Boss'], $mail->cc);
	}

	public function testWithoutAttachmentsKeepsEverythingElse(): void
	{
		$mail = $this->mail(['attachments' => [['filename' => 'a.pdf', 'mime' => 'application/pdf', 'data' => 'x']]]);
		$bare = $mail->withoutAttachments();
		self::assertSame([], $bare->attachments);
		self::assertSame($mail->to, $bare->to);
		self::assertSame($mail->cc, $bare->cc);
		self::assertSame($mail->subject, $bare->subject);
		self::assertSame($mail->textBody, $bare->textBody);
		self::assertSame($mail->htmlBody, $bare->htmlBody);
		self::assertSame($mail->headers, $bare->headers);
		self::assertSame($mail->from, $bare->from);
		self::assertSame($mail->fromName, $bare->fromName);
	}

	public function testWireEstimateIsOneDeterministicFormula(): void
	{
		$mail = $this->mail([
			'textBody' => 'abc',           // 3
			'htmlBody' => '<b>x</b>',      // 8
			'attachments' => [
				['filename' => 'a.bin', 'mime' => 'application/octet-stream', 'data' => 'hello'], // ceil(5*4/3)=7
			],
		]);
		// 3 + 8 + 7 + 512*1 + 1024
		self::assertSame(1554, $mail->wireEstimateBytes());
		self::assertSame(1554, $mail->withoutAttachments()->wireEstimateBytes() + 512 + 7);
	}

	public function testMissingHeadersNormalizeToEmptyStrings(): void
	{
		$mail = new TicketMail(
			['a@example.com' => ''],
			[],
			's',
			't',
			'h',
			[],
			[],
			'from@example.com',
			'From',
		);
		self::assertSame(
			['messageId' => '', 'references' => '', 'autoSubmitted' => '', 'xAutoResponseSuppress' => '', 'replyTo' => ''],
			$mail->headers,
		);
	}
}
