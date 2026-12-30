<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit;

use OCA\Ticketcheck\Controller\GuestUserController;
use OCA\Ticketcheck\Service\OutboundMailBudgetService;
use OCA\Ticketcheck\Service\PermissionService;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use OCP\Mail\IMailer;
use OCP\Mail\IMessage;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Legacy staff-triggered credential mail is synchronous by design, but it is
 * not exempt from the durable outbound abuse boundary.
 */
final class GuestUserControllerMailBudgetTest extends TestCase
{
	public function testWelcomeMailReservesItsAuthenticatedEdgeBeforeSmtp(): void
	{
		$message = $this->message();
		$mailer = $this->createMock(IMailer::class);
		$mailer->method('createMessage')->willReturn($message);
		$mailer->expects(self::once())->method('send')->with($message);

		$calls = [];
		$budget = $this->budgetMock($calls);
		$logs = new \ArrayObject();
		$controller = $this->controller($mailer, $budget, $logs);

		$method = new \ReflectionMethod(GuestUserController::class, 'sendWelcomeEmail');
		$result = $method->invoke($controller, 'guest@example.org', 'Guest Example', 'guest1', 'generated-secret', []);

		self::assertTrue($result, json_encode((array)$logs));
		self::assertCount(1, $calls);
		self::assertSame('guest_welcome', $calls[0]['kind']);
		self::assertSame('actor:admin1', $calls[0]['actor']);
		self::assertSame('guest@example.org', $calls[0]['recipient']);
		self::assertSame('guest_account', $calls[0]['entityType']);
		self::assertNull($calls[0]['entityId']);
		self::assertNotSame('', $calls[0]['dedupeKey']);
	}

	public function testWelcomeMailBudgetSuppressionCollapsesBeforeMessageCreation(): void
	{
		$mailer = $this->createMock(IMailer::class);
		$mailer->expects(self::never())->method('createMessage');
		$mailer->expects(self::never())->method('send');
		$budget = $this->createMock(OutboundMailBudgetService::class);
		$budget->method('reserve')->willReturn(null);
		$controller = $this->controller($mailer, $budget);

		$method = new \ReflectionMethod(GuestUserController::class, 'sendWelcomeEmail');
		self::assertFalse($method->invoke($controller, 'guest@example.org', 'Guest Example', 'guest1', 'generated-secret', []));
	}

	public function testDistinctResetPasswordsAreDistinctEdgesWhileExactRepeatIsStable(): void
	{
		$mailer = $this->createMock(IMailer::class);
		$message = $this->message();
		$mailer->method('createMessage')->willReturn($message);
		$calls = [];
		$budget = $this->budgetMock($calls);
		$logs = new \ArrayObject();
		$controller = $this->controller($mailer, $budget, $logs);
		$method = new \ReflectionMethod(GuestUserController::class, 'sendPasswordResetEmail');

		$method->invoke($controller, 'guest@example.org', 'Guest Example', 'guest1', 'first-secret');
		$method->invoke($controller, 'guest@example.org', 'Guest Example', 'guest1', 'first-secret');
		$method->invoke($controller, 'guest@example.org', 'Guest Example', 'guest1', 'second-secret');

		self::assertCount(3, $calls, json_encode((array)$logs));
		self::assertSame('guest_password_reset', $calls[0]['kind']);
		self::assertSame($calls[0]['dedupeKey'], $calls[1]['dedupeKey'], 'the exact same recipient-visible credential edge must have a stable dedupe key');
		self::assertNotSame($calls[0]['dedupeKey'], $calls[2]['dedupeKey'], 'a genuinely new password is a new edge and must not be permanently suppressed');
		foreach ($calls as $call) {
			self::assertSame('actor:admin1', $call['actor']);
			self::assertSame('guest@example.org', $call['recipient']);
		}
	}

	/** @param list<array<string,mixed>> $calls */
	private function budgetMock(array &$calls): OutboundMailBudgetService
	{
		$budget = $this->createMock(OutboundMailBudgetService::class);
		$budget->method('reserve')->willReturnCallback(static function (
			string $kind,
			string $actorKey,
			string $recipientKey,
			string $dedupeKey,
			string $entityType = '',
			?int $entityId = null,
		) use (&$calls): string {
			$calls[] = [
				'kind' => $kind,
				'actor' => $actorKey,
				'recipient' => $recipientKey,
				'dedupeKey' => $dedupeKey,
				'entityType' => $entityType,
				'entityId' => $entityId,
			];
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
		return $budget;
	}

	private function controller(IMailer $mailer, OutboundMailBudgetService $budget, ?\ArrayObject $logs = null): GuestUserController
	{
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnCallback(
			static fn (string $text, array $parameters = []): string => $text . ($parameters !== [] ? ':' . implode(',', $parameters) : '')
		);
		$l10nFactory = $this->createMock(IFactory::class);
		$l10nFactory->method('get')->willReturn($l);

		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->willReturnCallback(
			static fn (string $app, string $key, string $default = ''): string => $key === 'email_from_name' ? 'Helpdesk' : $default
		);
		$config->method('getSystemValue')->willReturnCallback(
			static fn (string $key, mixed $default = ''): mixed => match ($key) {
				'mail_from_address' => 'ticketcheck',
				'mail_domain' => 'example.org',
				default => $default,
			}
		);
		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('linkToRoute')->willReturn('/portal');
		$urlGenerator->method('getAbsoluteURL')->willReturnCallback(static fn (string $path): string => 'https://cloud.example.org' . $path);
		$permissions = $this->createMock(PermissionService::class);
		$permissions->method('getCurrentUserId')->willReturn('admin1');
		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn(null);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->method('warning')->willReturnCallback(static function (string|\Stringable $message, array $context = []) use ($logs): void {
			$logs?->append([(string)$message, array_keys($context), isset($context['exception']) ? get_class($context['exception']) . ':' . $context['exception']->getMessage() : null]);
		});

		$controller = $this->getMockBuilder(GuestUserController::class)
			->disableOriginalConstructor()
			->onlyMethods([])
			->getMock();
		$ref = new \ReflectionClass(GuestUserController::class);
		foreach ([
			'mailer' => $mailer,
			'config' => $config,
			'urlGenerator' => $urlGenerator,
			'l10nFactory' => $l10nFactory,
			'logger' => $logger,
			'permissionService' => $permissions,
			'userSession' => $userSession,
			'outboundMailBudget' => $budget,
		] as $property => $value) {
			$ref->getProperty($property)->setValue($controller, $value);
		}
		return $controller;
	}

	private function message(): IMessage
	{
		$message = $this->createMock(IMessage::class);
		foreach (['setSubject', 'setTo', 'setFrom', 'setHtmlBody', 'setPlainBody', 'setAutoSubmitted'] as $method) {
			$message->method($method)->willReturn($message);
		}
		return $message;
	}
}
