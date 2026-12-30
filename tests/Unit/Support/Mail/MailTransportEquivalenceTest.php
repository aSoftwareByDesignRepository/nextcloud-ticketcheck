<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit\Support\Mail;

use OCA\Ticketcheck\Service\OutboundMailBudgetService;
use OCA\Ticketcheck\Support\HelpdeskSmtpClient;
use OCA\Ticketcheck\Support\Mail\InstanceMailerTransport;
use OCA\Ticketcheck\Support\Mail\MailboxMailSender;
use OCA\Ticketcheck\Support\Mail\MailboxSmtpTransport;
use OCA\Ticketcheck\Support\Mail\TicketMail;
use OCA\Ticketcheck\Support\Mime\MimePart;
use OCA\Ticketcheck\Support\Mime\MimeTree;
use OCP\Mail\IAttachment;
use OCP\Mail\IMailer;
use OCP\Mail\IMessage;
use PHPUnit\Framework\TestCase;

/**
 * PM-04: both transports map the same envelope to the same semantic parts.
 */
class MailTransportEquivalenceTest extends TestCase
{
	private function allowMailBudget(string $token = 'ombe:test'): OutboundMailBudgetService
	{
		$budget = $this->createMock(OutboundMailBudgetService::class);
		$budget->method('reserve')->willReturn($token);
		$budget->method('verifyQueued')->willReturn(true);
		return $budget;
	}

	/** @return array<string, TicketMail> */
	private function shapes(): array
	{
		$base = [
			'to' => ['customer@example.com' => 'Customer'],
			'cc' => [],
			'subject' => 'Ticket #42',
			'text' => "Hello customer\nsecond line",
			'html' => '',
			'attachments' => [],
			'headers' => [
				'messageId' => 'tc.ticket.42-abcdef0123.ab12cd34@example.com',
				'references' => 'tc.ticket.42-abcdef0123@example.com',
				'autoSubmitted' => 'auto-generated',
				'xAutoResponseSuppress' => 'All',
				'replyTo' => 'support+42-abcdef0123@example.com',
			],
			'from' => 'support@example.com',
			'fromName' => 'Support',
		];
		$make = static fn (array $o): TicketMail => new TicketMail(
			$o['to'], $o['cc'], $o['subject'], $o['text'], $o['html'], $o['attachments'], $o['headers'], $o['from'], $o['fromName'],
		);

		return [
			'plain-only' => $make($base),
			'html-plus-plain' => $make(['html' => '<p>Hello customer</p>'] + $base),
			'one-attachment' => $make(['attachments' => [
				['filename' => 'a.pdf', 'mime' => 'application/pdf', 'data' => 'PDF-DATA'],
			]] + $base),
			'two-attachments' => $make(['attachments' => [
				['filename' => 'a.pdf', 'mime' => 'application/pdf', 'data' => 'PDF-DATA'],
				['filename' => 'b.png', 'mime' => 'image/png', 'data' => 'PNG-DATA'],
			]] + $base),
			'cc' => $make(['cc' => ['boss@example.com' => 'Boss']] + $base),
		];
	}

	/**
	 * @return array{semantic: array<string,mixed>, captured: array<string,mixed>}
	 */
	private function runInstance(TicketMail $mail): array
	{
		$captured = [
			'to' => null, 'cc' => null, 'subject' => null, 'from' => null,
			'html' => null, 'plain' => null, 'replyTo' => null,
			'autoSubmitted' => null, 'attachments' => [], 'sent' => 0,
		];
		$message = $this->createMock(IMessage::class);
		$setters = [
			'setSubject' => 'subject', 'setTo' => 'to', 'setCc' => 'cc', 'setFrom' => 'from',
			'setHtmlBody' => 'html', 'setPlainBody' => 'plain', 'setReplyTo' => 'replyTo',
			'setAutoSubmitted' => 'autoSubmitted',
		];
		foreach ($setters as $method => $key) {
			$message->method($method)->willReturnCallback(
				static function ($value) use (&$captured, $key, $message) {
					$captured[$key] = $value;
					return $message;
				}
			);
		}
		$created = [];
		$message->method('attach')->willReturnCallback(
			function (IAttachment $attachment) use (&$captured, &$created, $message): IMessage {
				$captured['attachments'][] = $created[spl_object_id($attachment)] ?? null;
				return $message;
			}
		);
		$mailer = $this->createMock(IMailer::class);
		$mailer->method('createMessage')->willReturn($message);
		$mailer->method('createAttachment')->willReturnCallback(
			function (string $data, string $name, string $mime) use (&$created): IAttachment {
				$attachment = $this->createMock(IAttachment::class);
				$created[spl_object_id($attachment)] = ['filename' => $name, 'mime' => $mime, 'data' => $data];
				return $attachment;
			}
		);
		$mailer->expects(self::once())->method('send')->with($message);

		self::assertTrue((new InstanceMailerTransport($mailer, $this->allowMailBudget()))->send($mail));

		return ['semantic' => $this->instanceSemantic($captured), 'captured' => $captured];
	}

	private function runMailbox(TicketMail $mail): array
	{
		$sender = new class implements MailboxMailSender {
			/** @var list<array<string,mixed>> */
			public array $calls = [];

			public function send(string $to, string $toName, string $subject, string $textBody, string $htmlBody = '', string $replyTo = '', array $cc = [], ?string $messageId = null, ?string $references = null, array $attachments = [], string $autoSubmitted = '', string $xAutoResponseSuppress = ''): void {
				$this->calls[] = compact(
					'to', 'toName', 'subject', 'textBody', 'htmlBody', 'replyTo', 'cc',
					'messageId', 'references', 'attachments', 'autoSubmitted', 'xAutoResponseSuppress',
				);
			}
		};
		self::assertTrue((new MailboxSmtpTransport($sender, $this->allowMailBudget()))->send($mail));

		return $sender->calls[0];
	}

	private function instanceSemantic(array $c): array
	{
		return [
			'to' => $c['to'],
			'cc' => array_fill_keys(array_keys($c['cc'] ?? []), ''),
			'subject' => $c['subject'],
			'text' => $c['plain'],
			'html' => $c['html'],
			'replyTo' => $c['replyTo'] ?? [],
			'autoSubmitted' => $c['autoSubmitted'],
			'attachments' => $c['attachments'],
		];
	}

	private function mailboxSemantic(array $c): array
	{
		return [
			'to' => [$c['to'] => $c['toName']],
			'cc' => array_fill_keys($c['cc'], ''),
			'subject' => $c['subject'],
			'text' => $c['textBody'],
			'html' => $c['htmlBody'],
			'replyTo' => $c['replyTo'] !== '' ? [$c['replyTo']] : [],
			'autoSubmitted' => $c['autoSubmitted'],
			'attachments' => $c['attachments'],
		];
	}

	public function testEquivalentSemanticPartsForEveryShape(): void
	{
		foreach ($this->shapes() as $name => $mail) {
			$instance = $this->runInstance($mail)['semantic'];
			$mailboxCall = $this->runMailbox($mail);
			$mailbox = $this->mailboxSemantic($mailboxCall);
			self::assertSame($instance, $mailbox, $name);
			// Thread headers reach the transport unchanged (normalized only at
			// the final header write).
			self::assertSame($mail->headers['messageId'], $mailboxCall['messageId'], $name . ' messageId');
			self::assertSame($mail->headers['references'], $mailboxCall['references'], $name . ' references');
			// Same shared wire estimate is derivable from the envelope alone.
			self::assertGreaterThan(0, $mail->wireEstimateBytes(), $name);
		}
	}

	public function testHeaderInjectionVectorsAreNeutralizedIdentically(): void
	{
		$mail = new TicketMail(
			["customer@example.com" => "Customer\r\nBcc: victim@example.org"],
			[],
			"Hi\r\nBcc: victim@example.org",
			'text',
			'',
			[['filename' => "a\r\nBcc: victim@example.org.pdf", 'mime' => 'application/pdf', 'data' => 'x']],
			['replyTo' => "support@example.com\r\nBcc: victim@example.org"],
			'support@example.com',
			"Support\r\nBcc: victim@example.org",
		);
		$instance = $this->runInstance($mail)['captured'];
		$mailbox = $this->runMailbox($mail);

		foreach ([
			(string)$instance['subject'], (string)$instance['to']['customer@example.com'],
			(string)$instance['attachments'][0]['filename'], (string)$mailbox['subject'],
			$mailbox['toName'], (string)$mailbox['attachments'][0]['filename'],
		] as $value) {
			self::assertStringNotContainsString("\r", $value);
			self::assertStringNotContainsString("\n", $value);
			self::assertStringNotContainsString("\r\nBcc:", $value);
		}
		self::assertSame($instance['subject'], $mailbox['subject']);
		self::assertSame($instance['attachments'][0]['filename'], $mailbox['attachments'][0]['filename']);
	}

	public function testMailboxPayloadParsesToAlternativeAndAttachmentParts(): void
	{
		$mail = $this->shapes()['two-attachments'];
		$call = $this->runMailbox($mail);
		$payload = HelpdeskSmtpClient::buildDataPayload([
			'from' => $mail->from,
			'fromName' => $mail->fromName,
			'to' => $call['to'],
			'toName' => $call['toName'],
			'subject' => $call['subject'],
			'body' => $call['textBody'],
			'bodyHtml' => $call['htmlBody'],
			'replyTo' => $call['replyTo'],
			'messageId' => $call['messageId'],
			'references' => $call['references'],
			'attachments' => $call['attachments'],
		]);
		$tree = MimeTree::fromRawMessage($this->stripSmtpTerminator($payload));
		self::assertNull($tree->error());
		$files = array_values(array_filter($tree->leaves(), static fn (MimePart $p): bool => $p->isFile()));
		self::assertSame(['a.pdf', 'b.png'], array_map(static fn (MimePart $p): string => $p->filename(), $files));
		self::assertSame('PDF-DATA', $files[0]->decode($files[0]->rawBody)['data']);
		self::assertSame("Hello customer\nsecond line", $tree->bestText());
	}

	public function testNoAttachmentPayloadIsUnchangedApartFromBoundary(): void
	{
		$mail = $this->shapes()['html-plus-plain'];
		$call = $this->runMailbox($mail);
		$legacyCfg = [
			'from' => $mail->from, 'to' => $call['to'], 'subject' => $mail->subject,
			'body' => $mail->textBody, 'bodyHtml' => $mail->htmlBody,
			'messageId' => $call['messageId'], 'references' => $call['references'],
			'replyTo' => $mail->headers['replyTo'],
		];
		$adapterCfg = $legacyCfg + [
			'autoSubmitted' => $call['autoSubmitted'],
			'xAutoResponseSuppress' => $call['xAutoResponseSuppress'],
		];
		$normalize = static function (string $payload): string {
			$payload = preg_replace('/boundary="crm_alt_[a-f0-9]+"/', 'boundary="BOUNDARY"', $payload) ?? $payload;
			$payload = preg_replace('/--crm_alt_[a-f0-9]+/', '--BOUNDARY', $payload) ?? $payload;
			return preg_replace('/^Date: .*$/m', 'Date: FIXED', $payload) ?? $payload;
		};
		self::assertSame(
			$normalize(HelpdeskSmtpClient::buildDataPayload($legacyCfg)),
			$normalize(HelpdeskSmtpClient::buildDataPayload($adapterCfg)),
		);
	}

	public function testInstanceConcreteMessageCarriesThreadAndLoopHeaders(): void
	{
		$mail = $this->shapes()['plain-only'];
		$email = new \Symfony\Component\Mime\Email();
		$message = new \OC\Mail\Message($email, false);
		$mailer = $this->createMock(IMailer::class);
		$mailer->method('createMessage')->willReturn($message);
		$mailer->expects(self::once())->method('send')->with($message);

		self::assertTrue((new InstanceMailerTransport($mailer, $this->allowMailBudget()))->send($mail));

		$headers = $email->getHeaders();
		self::assertSame('<tc.ticket.42-abcdef0123.ab12cd34@example.com>', $headers->get('Message-ID')->getBodyAsString());
		self::assertSame('<tc.ticket.42-abcdef0123@example.com>', $headers->get('References')->getBodyAsString());
		self::assertSame('All', $headers->get('X-Auto-Response-Suppress')->getBodyAsString());
		self::assertSame('auto-generated', $headers->get('Auto-Submitted')->getBodyAsString());
	}

	public function testMailboxTransportRejectsMultipleToRecipients(): void
	{
		$mail = new TicketMail(
			['a@example.com' => 'A', 'b@example.com' => 'B'],
			[], 's', 't', '', [], [], 'f@example.com', 'F',
		);
		$this->expectException(\InvalidArgumentException::class);
		$this->runMailbox($mail);
	}

	public function testInstanceBudgetSuppressionCollapsesBeforeMessageCreation(): void
	{
		$budget = $this->createMock(OutboundMailBudgetService::class);
		$budget->expects(self::once())->method('reserve')->willReturn(null);
		$mailer = $this->createMock(IMailer::class);
		$mailer->expects(self::never())->method('createMessage');
		$mailer->expects(self::never())->method('send');

		self::assertFalse((new InstanceMailerTransport($mailer, $budget))->send($this->shapes()['plain-only']));
	}

	public function testFallbackDedupeIncludesRecipientVisibleAttachmentContent(): void
	{
		$base = $this->shapes()['plain-only'];
		$withA = new TicketMail(
			$base->to, $base->cc, $base->subject, $base->textBody, $base->htmlBody,
			[['filename' => 'a.pdf', 'mime' => 'application/pdf', 'data' => 'PDF-A']],
			$base->headers, $base->from, $base->fromName,
		);
		$withB = new TicketMail(
			$base->to, $base->cc, $base->subject, $base->textBody, $base->htmlBody,
			[['filename' => 'a.pdf', 'mime' => 'application/pdf', 'data' => 'PDF-B']],
			$base->headers, $base->from, $base->fromName,
		);
		$reordered = new TicketMail(
			$base->to, $base->cc, $base->subject, $base->textBody, $base->htmlBody,
			[
				['filename' => 'b.pdf', 'mime' => 'application/pdf', 'data' => 'PDF-B'],
				['filename' => 'a.pdf', 'mime' => 'application/pdf', 'data' => 'PDF-A'],
			],
			$base->headers, $base->from, $base->fromName,
		);
		$reorderedReverse = new TicketMail(
			$base->to, $base->cc, $base->subject, $base->textBody, $base->htmlBody,
			[
				['filename' => 'a.pdf', 'mime' => 'application/pdf', 'data' => 'PDF-A'],
				['filename' => 'b.pdf', 'mime' => 'application/pdf', 'data' => 'PDF-B'],
			],
			$base->headers, $base->from, $base->fromName,
		);

		self::assertNotSame($base->budget['dedupeKey'], $withA->budget['dedupeKey']);
		self::assertNotSame($withA->budget['dedupeKey'], $withB->budget['dedupeKey'], 'changed attachment bytes are a new recipient-visible edge');
		self::assertSame($reordered->budget['dedupeKey'], $reorderedReverse->budget['dedupeKey'], 'attachment ordering must not become a budget-bypass dimension');
		self::assertSame($withA->budget['dedupeKey'], $withA->withoutAttachments()->budget['dedupeKey'], 'the transport no-files retry remains the same logical edge');

		$withCc = new TicketMail(
			$base->to, ['boss@example.com' => 'Boss'], $base->subject, $base->textBody, $base->htmlBody,
			[], $base->headers, $base->from, $base->fromName,
		);
		self::assertNotSame($base->budget['dedupeKey'], $withCc->budget['dedupeKey'], 'cc fanout is recipient-visible and must be part of the exact edge');
	}

	public function testCcRecipientsAreIndependentBudgetedEdgesInBothTransports(): void
	{
		$mail = $this->shapes()['cc'];
		$recipients = [];
		$budget = $this->createMock(OutboundMailBudgetService::class);
		$budget->method('reserve')->willReturnCallback(static function (
			string $kind,
			string $actorKey,
			string $recipientKey,
			string $dedupeKey,
			string $entityType = '',
			?int $entityId = null,
		) use (&$recipients): string {
			$recipients[] = strtolower($recipientKey);
			return OutboundMailBudgetService::eventKeyForHash(OutboundMailBudgetService::eventHash(
				$kind,
				$actorKey,
				$recipientKey,
				$dedupeKey,
				$entityType,
				$entityId,
			));
		});
		$budget->method('verifyQueued')->willReturn(true);

		$message = $this->createMock(IMessage::class);
		$mailer = $this->createMock(IMailer::class);
		$mailer->method('createMessage')->willReturn($message);
		$mailer->expects(self::once())->method('send');
		self::assertTrue((new InstanceMailerTransport($mailer, $budget))->send($mail));
		self::assertSame(['customer@example.com', 'boss@example.com'], $recipients, 'instance transport must budget To and Cc before SMTP');

		$recipients = [];
		$sender = new class implements MailboxMailSender {
			public int $calls = 0;
			public function send(string $to, string $toName, string $subject, string $textBody, string $htmlBody = '', string $replyTo = '', array $cc = [], ?string $messageId = null, ?string $references = null, array $attachments = [], string $autoSubmitted = '', string $xAutoResponseSuppress = ''): void {
				$this->calls++;
			}
		};
		self::assertTrue((new MailboxSmtpTransport($sender, $budget))->send($mail));
		self::assertSame(1, $sender->calls);
		self::assertSame(['customer@example.com', 'boss@example.com'], $recipients, 'mailbox transport must budget To and Cc before SMTP');
	}

	public function testExactRepeatEdgeCollapsesBeforeASecondMessageCreation(): void
	{
		$token = 'ombe:' . str_repeat('a', 56);
		$reservations = 0;
		$budget = $this->createMock(OutboundMailBudgetService::class);
		$budget->method('reserve')->willReturnCallback(static function () use (&$reservations, $token): ?string {
			$reservations++;
			return $reservations === 1 ? $token : null;
		});
		$budget->method('verifyQueued')->willReturn(true);
		$message = $this->createMock(IMessage::class);
		$mailer = $this->createMock(IMailer::class);
		$mailer->expects(self::once())->method('createMessage')->willReturn($message);
		$mailer->expects(self::once())->method('send')->with($message);

		$transport = new InstanceMailerTransport($mailer, $budget);
		$mail = $this->shapes()['plain-only'];
		self::assertTrue($transport->send($mail));
		self::assertFalse($transport->send($mail), 'the exact same recipient-visible edge must collapse before a second SMTP send');
		self::assertSame(2, $reservations);
	}

	public function testMailboxBudgetSuppressionCollapsesBeforeSmtpDispatch(): void
	{
		$budget = $this->createMock(OutboundMailBudgetService::class);
		$budget->expects(self::once())->method('reserve')->willReturn(null);
		$sender = new class implements MailboxMailSender {
			public int $calls = 0;
			public function send(string $to, string $toName, string $subject, string $textBody, string $htmlBody = '', string $replyTo = '', array $cc = [], ?string $messageId = null, ?string $references = null, array $attachments = [], string $autoSubmitted = '', string $xAutoResponseSuppress = ''): void {
				$this->calls++;
			}
		};

		self::assertFalse((new MailboxSmtpTransport($sender, $budget))->send($this->shapes()['plain-only']));
		self::assertSame(0, $sender->calls);
	}

	public function testInstanceTransportFailureReleasesReservationBeforeRethrow(): void
	{
		$budget = $this->createMock(OutboundMailBudgetService::class);
		$budget->method('reserve')->willReturn('ombe:release-me');
		$budget->method('verifyQueued')->willReturn(true);
		$budget->expects(self::once())->method('release')->with('ombe:release-me');
		$message = $this->createMock(IMessage::class);
		$mailer = $this->createMock(IMailer::class);
		$mailer->method('createMessage')->willReturn($message);
		$mailer->method('send')->willThrowException(new \RuntimeException('smtp down'));

		$this->expectException(\RuntimeException::class);
		(new InstanceMailerTransport($mailer, $budget))->send($this->shapes()['plain-only']);
	}

	public function testMailboxTransportFailureReleasesReservationBeforeRethrow(): void
	{
		$budget = $this->createMock(OutboundMailBudgetService::class);
		$budget->method('reserve')->willReturn('ombe:release-me');
		$budget->method('verifyQueued')->willReturn(true);
		$budget->expects(self::once())->method('release')->with('ombe:release-me');
		$sender = new class implements MailboxMailSender {
			public function send(string $to, string $toName, string $subject, string $textBody, string $htmlBody = '', string $replyTo = '', array $cc = [], ?string $messageId = null, ?string $references = null, array $attachments = [], string $autoSubmitted = '', string $xAutoResponseSuppress = ''): void {
				throw new \RuntimeException('smtp down');
			}
		};

		$this->expectException(\RuntimeException::class);
		(new MailboxSmtpTransport($sender, $budget))->send($this->shapes()['plain-only']);
	}

	private function stripSmtpTerminator(string $payload): string
	{
		self::assertStringEndsWith("\r\n.", $payload);
		return substr($payload, 0, -3);
	}
}
