<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Integration;

use OCA\Ticketcheck\Db\GuestIdentity;
use OCA\Ticketcheck\Db\GuestIdentityMapper;
use OCA\Ticketcheck\Db\MailOutboxMapper;
use OCA\Ticketcheck\Db\Ticket;
use OCA\Ticketcheck\Db\TicketMapper;
use OCA\Ticketcheck\Service\EmailService;
use OCA\Ticketcheck\Service\OutboundMailBudgetService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\IUserSession;
use Test\TestCase;

/**
 * Live-DB proof that outbound-mail suppression is a durable database boundary:
 * exact repeats collapse before dispatch, failed reservations can be retried
 * once, and suppressed overflow cannot spend the victim's budget.
 *
 * @group integration
 */
final class OutboundMailBudgetIntegrationTest extends TestCase
{
	private OutboundMailBudgetService $service;
	private MailOutboxMapper $outbox;
	private IDBConnection $db;
	private string $actor;
	private string $entityType;
	/** @var list<string> */
	private array $recipientHashes = [];
	/** @var list<string> */
	private array $actorHashes = [];
	/** @var array<string,string> */
	private array $previousLiveConfig = [];
	private ?string $liveRecipient = null;
	private ?int $liveTicketId = null;
	private ?string $liveUserId = null;
	private ?int $liveIdentityId = null;
	/** @var list<string> */
	private array $payloadMarkers = [];

	protected function setUp(): void
	{
		parent::setUp();
		if (!class_exists(\OC::class) || !isset(\OC::$server)) {
			$this->markTestSkipped('Nextcloud runtime required');
		}
		$appManager = \OC::$server->get(\OCP\App\IAppManager::class);
		if (!$appManager->isEnabledForUser('ticketcheck')) {
			$installer = \OC::$server->get(\OC\Installer::class);
			$installer->installApp('ticketcheck');
			$appManager->enableApp('ticketcheck');
		}
		$ms = new \OC\DB\MigrationService('ticketcheck', \OC::$server->get(\OC\DB\Connection::class));
		$ms->migrate('latest');

		$this->db = \OCP\Server::get(IDBConnection::class);
		$this->outbox = \OCP\Server::get(MailOutboxMapper::class);
		$this->service = new OutboundMailBudgetService($this->outbox);
		$token = bin2hex(random_bytes(6));
		$this->actor = 'actor:it_' . $token;
		$this->entityType = 'it_' . $token;
	}

	protected function tearDown(): void
	{
		if (isset($this->db)) {
			if ($this->liveRecipient !== null) {
				try {
					$qb = $this->db->getQueryBuilder();
					$qb->delete('helpdesk_mail_outbox')
						->where($qb->expr()->eq('to_email', $qb->createNamedParameter($this->liveRecipient)));
					$qb->executeStatement();
				} catch (\Throwable) {
				}
			}
			if ($this->liveTicketId !== null) {
				try {
					$mapper = \OCP\Server::get(TicketMapper::class);
					$row = $mapper->find($this->liveTicketId);
					if ($row !== null) {
						$mapper->delete($row);
					}
				} catch (\Throwable) {
				}
			}
			if ($this->liveUserId !== null) {
				try {
					$user = \OCP\Server::get(IUserManager::class)->get($this->liveUserId);
					$user?->delete();
				} catch (\Throwable) {
				}
			}
			if ($this->liveIdentityId !== null) {
				try {
					$identities = \OCP\Server::get(GuestIdentityMapper::class);
					$identities->delete($identities->find($this->liveIdentityId));
				} catch (\Throwable) {
				}
			}
			if ($this->liveRecipient !== null) {
				try {
					$this->purgeMailhog();
				} catch (\Throwable) {
				}
			}
			foreach ($this->previousLiveConfig as $key => $value) {
				try {
					$config = \OCP\Server::get(IConfig::class);
					if ($value === '__UNSET__') {
						$config->deleteAppValue('ticketcheck', $key);
					} else {
						$config->setAppValue('ticketcheck', $key, $value);
					}
				} catch (\Throwable) {
				}
			}
			try {
				\OCP\Server::get(IUserSession::class)->setVolatileActiveUser(null);
			} catch (\Throwable) {
			}
		}
		if (isset($this->db, $this->actor)) {
			$markers = array_merge([hash('sha256', $this->actor), $this->entityType], $this->actorHashes, $this->payloadMarkers);
			foreach ($this->recipientHashes as $recipientHash) {
				$markers[] = $recipientHash;
			}
			foreach (array_unique($markers) as $marker) {
				try {
					$qb = $this->db->getQueryBuilder();
					$qb->delete('helpdesk_mail_outbox')
						->where($qb->expr()->in('template', $qb->createNamedParameter([
							OutboundMailBudgetService::EVENT_TEMPLATE,
							OutboundMailBudgetService::BUDGET_TEMPLATE,
						], IQueryBuilder::PARAM_STR_ARRAY)))
						->andWhere($qb->expr()->like('payload', $qb->createNamedParameter('%' . $marker . '%')));
					$qb->executeStatement();
				} catch (\Throwable) {
					// best-effort integration cleanup; unique markers cannot collide with production rows
				}
			}
		}
		parent::tearDown();
	}

	public function testExactDuplicateCollapsesAndReleaseAllowsExactlyOneRetry(): void
	{
		$recipient = $this->recipient('duplicate');
		$first = $this->service->reserve('integration', $this->actor, $recipient, 'same-edge', $this->entityType, 1001);
		self::assertNotNull($first);
		self::assertNull($this->service->reserve('integration', $this->actor, $recipient, 'same-edge', $this->entityType, 1001), 'exact repeat must collapse before SMTP dispatch');

		$this->service->release($first);
		$retry = $this->service->reserve('integration', $this->actor, $recipient, 'same-edge', $this->entityType, 1001);
		self::assertNotNull($retry, 'definite pre-dispatch failure releases the exact edge for one retry');
		self::assertNull($this->service->reserve('integration', $this->actor, $recipient, 'same-edge', $this->entityType, 1001), 'the retried reservation is durable again');
	}

	public function testPreDispatchVerificationConsumesTheExactEdgeExactlyOnce(): void
	{
		$recipient = $this->recipient('consume-once');
		$first = $this->service->reserve('integration', $this->actor, $recipient, 'consume-edge', $this->entityType, 1501);
		self::assertNotNull($first);
		self::assertTrue($this->service->verifyQueued($first), 'first pre-dispatch proof consumes the durable reservation');
		self::assertFalse($this->service->verifyQueued($first), 'a retry after a crash or bookkeeping failure must not pass the fence twice');
		self::assertNull($this->service->reserve('integration', $this->actor, $recipient, 'consume-edge', $this->entityType, 1501), 'the consumed row remains the durable exact-edge dedupe fence');

		$this->service->release($first);
		$retry = $this->service->reserve('integration', $this->actor, $recipient, 'consume-edge', $this->entityType, 1501);
		self::assertNotNull($retry, 'release after definite pre-dispatch failure is the only path that may reopen the edge');
		self::assertTrue($this->service->verifyQueued($retry));
	}

	public function testPairHourlyCapAndReleaseUndoAreDurable(): void
	{
		$recipient = $this->recipient('pair-cap');
		$tokens = [];
		for ($i = 1; $i <= OutboundMailBudgetService::MAX_PER_ACTOR_RECIPIENT_HOUR; $i++) {
			$tokens[] = $this->service->reserve('integration', $this->actor, $recipient, 'pair-edge-' . $i, $this->entityType, 1100 + $i);
			self::assertNotNull(end($tokens), 'in-budget unique edge must be allowed');
		}

		self::assertNull($this->service->reserve('integration', $this->actor, $recipient, 'pair-edge-overflow', $this->entityType, 1199), 'the first row beyond the pair budget is suppressed');
		$this->service->release((string)$tokens[0]);
		self::assertNotNull(
			$this->service->reserve('integration', $this->actor, $recipient, 'pair-edge-overflow', $this->entityType, 1199),
			'releasing one committed reservation must undo its budget spend exactly once; if suppressed overflow had incremented the counter this retry would remain denied'
		);
		self::assertNull($this->service->reserve('integration', $this->actor, $recipient, 'pair-edge-overflow-2', $this->entityType, 1200));
	}

	public function testRecipientHourlyBudgetSpansDistinctActors(): void
	{
		$recipient = $this->recipient('shared-victim');
		for ($i = 1; $i <= OutboundMailBudgetService::MAX_PER_RECIPIENT_HOUR; $i++) {
			self::assertNotNull($this->service->reserve(
				'integration',
				$this->actorVariant('rcpt' . $i),
				$recipient,
				'recipient-edge-' . $i,
				$this->entityType,
				2000 + $i
			));
		}
		self::assertNull($this->service->reserve(
			'integration',
			$this->actorVariant('rcpt-overflow'),
			$recipient,
			'recipient-edge-overflow',
			$this->entityType,
			2999
		), 'rotating the actor identity must not multiply the victim-recipient budget');
	}

	public function testActorHourlyBudgetIsEnforcedAtTheDurableCounterEdge(): void
	{
		self::assertNotNull($this->service->reserve(
			'integration', $this->actor, $this->recipient('actor-r1'), 'actor-edge-1', $this->entityType, 3001
		));
		$this->setCounterCount('actor_hour', $this->actor, '-', '-', null, OutboundMailBudgetService::MAX_PER_ACTOR_HOUR - 1);

		self::assertNotNull($this->service->reserve(
			'integration', $this->actor, $this->recipient('actor-r2'), 'actor-edge-2', $this->entityType, 3002
		), 'the counter edge itself remains sendable');
		self::assertNull($this->service->reserve(
			'integration', $this->actor, $this->recipient('actor-r3'), 'actor-edge-3', $this->entityType, 3003
		), 'the first row beyond the actor budget must be suppressed');
		self::assertSame(
			OutboundMailBudgetService::MAX_PER_ACTOR_HOUR,
			$this->counterCount('actor_hour', $this->actor, '-', '-', null),
			'suppressed actor overflow must not spend the victim counter'
		);
	}

	public function testEntityDailyBudgetSurvivesDedupeKeyMutation(): void
	{
		$entityId = random_int(100000, 999999);
		self::assertNotNull($this->service->reserve(
			'integration', $this->actor, $this->recipient('entity-r1'), 'entity-edge-1', $this->entityType, $entityId
		));
		$this->setCounterCount('entity_day', '-', '-', $this->entityType, $entityId, OutboundMailBudgetService::MAX_PER_ENTITY_DAY - 1);

		self::assertNotNull($this->service->reserve(
			'integration', $this->actorVariant('entity2'), $this->recipient('entity-r2'), 'entity-edge-2', $this->entityType, $entityId
		), 'the entity counter edge itself remains sendable');
		self::assertNull($this->service->reserve(
			'integration', $this->actorVariant('entity3'), $this->recipient('entity-r3'), 'entity-edge-3', $this->entityType, $entityId
		), 'mutating dedupe keys must not bypass the per-entity budget');
		self::assertSame(
			OutboundMailBudgetService::MAX_PER_ENTITY_DAY,
			$this->counterCount('entity_day', '-', '-', $this->entityType, $entityId),
			'suppressed entity overflow must not spend the victim counter'
		);
	}

	public function testAuthenticatedWorkflowSmtpObservesExactEdgeAndBudgetsEndToEnd(): void
	{
		$config = \OCP\Server::get(IConfig::class);
		foreach (['email_notifications_enabled', 'external_customer_mail_enabled'] as $key) {
			$this->previousLiveConfig[$key] = $config->getAppValue('ticketcheck', $key, '__UNSET__');
		}
		$config->setAppValue('ticketcheck', 'email_notifications_enabled', 'yes');
		$config->setAppValue('ticketcheck', 'external_customer_mail_enabled', 'yes');

		$uid = 'itlive' . substr(hash('sha256', $this->actor), 0, 16);
		$local = 'it-live-' . substr(hash('sha256', $this->actor), 0, 16);
		$recipient = $local . '@mailtest.de';
		$this->liveRecipient = $recipient;
		$this->recipientHashes[] = hash('sha256', strtolower($recipient));

		$identity = new GuestIdentity();
		$identity->setEmail($recipient);
		$identity->setDisplayName('Live Customer');
		$identity->setStatus('active');
		$identity->setCreatedAt(new \DateTime());
		$identity->setCreatedBy('it-fixture');
		$identity = \OCP\Server::get(GuestIdentityMapper::class)->insert($identity);
		$this->liveIdentityId = (int)$identity->getId();

		$ticket = new Ticket();
		$ticket->setTicketNumber('LIVE-' . strtoupper(substr($this->actor, -8)));
		$ticket->setTitle('Live outbound budget proof');
		$ticket->setDescription('Live outbound budget proof');
		$ticket->setCustomerEmail($recipient);
		$ticket->setCustomerName('Live Customer');
		$ticket->setCategory(Ticket::CATEGORY_GENERAL);
		$ticket->setPriority(Ticket::PRIORITY_NORMAL);
		$ticket->setStatus(Ticket::STATUS_NEW);
		$ticket->setCreatedAt(new \DateTime());
		$ticket->setUpdatedAt(new \DateTime());
		// The recipient is a claimed portal creator, not the account-less raw
		// customer leg: this end-to-end proof exercises the generic pair budget.
		$ticket->setCreatedBy('portal:' . $identity->getId());
		$ticket->setCreatedByGuest(false);
		$ticket = \OCP\Server::get(TicketMapper::class)->insert($ticket);
		$ticketId = (int)$ticket->getId();
		$this->liveTicketId = $ticketId;

		$this->liveUserId = $uid;
		$userManager = \OCP\Server::get(IUserManager::class);
		$user = $userManager->createUser($uid, 'It-live-' . bin2hex(random_bytes(8)));
		self::assertNotFalse($user, 'the authenticated actor proof must create its disposable staff user');
		self::assertNotNull($user);
		$userSession = \OCP\Server::get(IUserSession::class);
		$userSession->setVolatileActiveUser($user);

		$appContainer = \OC::$server->get(\OCA\Ticketcheck\AppInfo\Application::class)->getContainer();
		$emailService = $appContainer->get('EmailService');
		self::assertInstanceOf(EmailService::class, $emailService);
		$this->resetActorResolverCache($emailService);
		$actorMethod = new \ReflectionMethod(EmailService::class, 'currentMailActorKey');
		$actorMethod->setAccessible(true);
		self::assertSame('actor:' . $uid, $actorMethod->invoke($emailService), 'the live workflow must be classified as the authenticated staff actor');

		$userSession->setVolatileActiveUser(null);
		$this->resetActorResolverCache($emailService);
		self::assertSame('system:unauthenticated', $actorMethod->invoke($emailService), 'the unauthenticated fallback must remain explicit rather than borrowing a prior actor');
		$userSession->setVolatileActiveUser($user);
		$this->resetActorResolverCache($emailService);

		$send = function (string $content) use ($emailService, $ticket, $uid): bool {
			$report = null;
			return $emailService->sendNewCommentNotification(
				$ticket,
				'Live Agent',
				$content,
				$uid,
				false,
				'agent@mailtest.de',
				null,
				$report,
			);
		};
		$recipientHash = hash('sha256', strtolower($recipient));
		$actorKey = 'actor:' . $uid;
		$this->actorHashes[] = hash('sha256', $actorKey);
		$this->payloadMarkers[] = '"entity_type":"ticket","entity_id":' . $ticketId;
		$countCounters = function () use ($actorKey, $recipientHash, $ticketId): array {
			return [
				'pair' => $this->counterCount('pair_hour', $actorKey, $recipientHash, '-', null),
				'recipient' => $this->counterCount('recipient_hour', '-', $recipientHash, '-', null),
				'actor_hour' => $this->counterCount('actor_hour', $actorKey, '-', '-', null),
				'actor_day' => $this->counterCount('actor_day', $actorKey, '-', '-', null),
				'entity_day' => $this->counterCount('entity_day', '-', '-', 'ticket', $ticketId),
			];
		};
		$eventCount = fn (): int => $this->budgetEventCount($recipientHash);

		$this->purgeMailhog();
		self::assertSame(0, $eventCount());
		self::assertTrue($send('live edge alpha'), 'first authenticated workflow mail must reach the real SMTP transport');
		self::assertCount(1, $this->waitForMailhogMessages($recipient, 1), 'first unique edge must produce exactly one captured SMTP message');
		self::assertSame(1, $eventCount(), 'first send must consume exactly one durable exact-edge event');
		self::assertSame(['pair' => 1, 'recipient' => 1, 'actor_hour' => 1, 'actor_day' => 1, 'entity_day' => 1], $countCounters());

		self::assertFalse($send('live edge alpha'), 'the exact repeated recipient-visible trigger must collapse before a second SMTP send');
		usleep(400000);
		self::assertCount(1, $this->mailhogMessages($recipient), 'exact repeat must not reach MailHog');
		self::assertSame(1, $eventCount(), 'exact repeat must not insert another durable edge');
		self::assertSame(1, $this->counterCount('pair_hour', $actorKey, $recipientHash, '-', null), 'exact repeat must not spend budget again');

		self::assertTrue($send('live edge beta'), 'a genuinely different recipient-visible edge must not be suppressed by exact-edge dedupe');
		self::assertTrue($send('live edge gamma'));
		self::assertCount(3, $this->waitForMailhogMessages($recipient, 3), 'two distinct edges after the first must reach MailHog');
		self::assertSame(3, $eventCount());
		self::assertSame(['pair' => 3, 'recipient' => 3, 'actor_hour' => 3, 'actor_day' => 3, 'entity_day' => 3], $countCounters());

		self::assertFalse($send('live edge delta'), 'the first edge beyond the durable actor-recipient budget must collapse before SMTP');
		usleep(400000);
		self::assertCount(3, $this->mailhogMessages($recipient), 'over-budget edge must not reach MailHog');
		self::assertSame(3, $eventCount(), 'suppressed overflow must not insert another durable edge');
		self::assertSame(['pair' => 3, 'recipient' => 3, 'actor_hour' => 3, 'actor_day' => 3, 'entity_day' => 3], $countCounters(), 'suppressed overflow must not spend any victim budget counter');
	}

	public function testRuntimeContainerBuildsTheGuardedMailPath(): void
	{
		$container = \OC::$server->getRegisteredAppContainer('ticketcheck');
		foreach ([
			\OCA\Ticketcheck\Service\OutboundMailBudgetService::class,
			\OCA\Ticketcheck\Service\EmailService::class,
			\OCA\Ticketcheck\Service\CustomerMailOutboxService::class,
			\OCA\Ticketcheck\Service\GuestMailOutboxService::class,
			\OCA\Ticketcheck\Controller\CustomerPortalController::class,
			\OCA\Ticketcheck\Controller\GuestUserController::class,
		] as $fqcn) {
			self::assertInstanceOf($fqcn, $container->get($fqcn), $fqcn . ' must resolve with the durable mail guard wired');
		}

		// TicketNotificationDispatcher consumes the legacy STRING registration
		// 'EmailService'; class-name autowiring alone cannot prove that factory
		// did not drop the trailing guard dependency (the 2026-12-21 named-DI
		// regression class). Assert the effective property on every production
		// resolution path instead of trusting constructor signatures.
		$appContainer = \OC::$server->get(\OCA\Ticketcheck\AppInfo\Application::class)->getContainer();
		foreach ([
			[$appContainer->get('EmailService'), 'outboundMailBudget', 'string EmailService factory'],
			[$appContainer->get(\OCA\Ticketcheck\Service\CustomerMailOutboxService::class), 'outboundMailBudget', 'customer queue factory'],
			[$appContainer->get(\OCA\Ticketcheck\Service\GuestMailOutboxService::class), 'outboundMailBudget', 'guest queue autowiring'],
			[$container->get(\OCA\Ticketcheck\Controller\CustomerPortalController::class), 'outboundMailBudget', 'customer portal controller'],
			[$container->get(\OCA\Ticketcheck\Controller\GuestUserController::class), 'outboundMailBudget', 'guest-user controller'],
		] as [$service, $property, $label]) {
			$prop = new \ReflectionProperty($service, $property);
			$prop->setAccessible(true);
			self::assertInstanceOf(
				\OCA\Ticketcheck\Service\OutboundMailBudgetService::class,
				$prop->getValue($service),
				$label . ' must carry the durable outbound mail guard in production resolution'
			);
		}
	}

	private function resetActorResolverCache(EmailService $emailService): void
	{
		$prop = new \ReflectionProperty($emailService, 'actorResolver');
		$prop->setAccessible(true);
		$resolver = $prop->getValue($emailService);
		if (!is_object($resolver)) {
			return;
		}
		$resolved = new \ReflectionProperty($resolver, 'resolved');
		$resolved->setAccessible(true);
		$resolved->setValue($resolver, null);
	}

	private function budgetEventCount(string $recipientHash): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id'))
			->from('helpdesk_mail_outbox')
			->where($qb->expr()->eq('template', $qb->createNamedParameter(OutboundMailBudgetService::EVENT_TEMPLATE)))
			->andWhere($qb->expr()->like('payload', $qb->createNamedParameter('%' . $recipientHash . '%')));
		return (int)$qb->executeQuery()->fetchOne();
	}

	/** @return list<array<string,mixed>> */
	private function waitForMailhogMessages(string $to, int $minimum): array
	{
		for ($i = 0; $i < 24; $i++) {
			$messages = $this->mailhogMessages($to);
			if (count($messages) >= $minimum) {
				return $messages;
			}
			usleep(250000);
		}
		return $this->mailhogMessages($to);
	}

	private function purgeMailhog(): void
	{
		$ch = curl_init('http://mailhog:8025/api/v1/messages');
		curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => 'DELETE', CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5]);
		curl_exec($ch);
		curl_close($ch);
	}

	/** @return list<array<string,mixed>> */
	private function mailhogMessages(string $to): array
	{
		$json = @file_get_contents('http://mailhog:8025/api/v2/messages?limit=200');
		if ($json === false) {
			return [];
		}
		$data = json_decode($json, true);
		$out = [];
		foreach (($data['items'] ?? []) as $item) {
			foreach (($item['To'] ?? []) as $rcpt) {
				if (($rcpt['Mailbox'] ?? '') . '@' . ($rcpt['Domain'] ?? '') === $to) {
					$out[] = $item;
					break;
				}
			}
		}
		return $out;
	}

	private function actorVariant(string $suffix): string
	{
		$actor = $this->actor . ':' . $suffix;
		$this->actorHashes[] = hash('sha256', $actor);
		return $actor;
	}

	private function recipient(string $suffix): string
	{
		$recipient = 'it-' . substr(hash('sha256', $this->actor), 0, 12) . '-' . $suffix . '@example.invalid';
		$this->recipientHashes[] = hash('sha256', strtolower($recipient));
		return $recipient;
	}

	/** Replicates the service scope-key contract so the edge fixture can be positioned without hundreds of filler mails. */
	private function scopeKey(string $windowKind, string $actorKey, string $recipientHash, string $entityType, ?int $entityId): string
	{
		$dayKey = gmdate('Ymd');
		$hourKey = gmdate('YmdH');
		$windowKey = str_ends_with($windowKind, '_day') ? $dayKey : $hourKey;
		return OutboundMailBudgetService::budgetKeyForHash(hash('sha256', implode("\x1f", [$windowKind, $windowKey, $actorKey, $recipientHash, $entityType, (string)($entityId ?? 0)])));
	}

	private function counterCount(string $windowKind, string $actorKey, string $recipientHash, string $entityType, ?int $entityId): ?int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('attempts')
			->from('helpdesk_mail_outbox')
			->where($qb->expr()->eq('idempotency_key', $qb->createNamedParameter($this->scopeKey($windowKind, $actorKey, $recipientHash, $entityType, $entityId))));
		$value = $qb->executeQuery()->fetchOne();
		return is_numeric($value) ? (int)$value : null;
	}

	private function setCounterCount(string $windowKind, string $actorKey, string $recipientHash, string $entityType, ?int $entityId, int $count): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update('helpdesk_mail_outbox')
			->set('attempts', $qb->createNamedParameter($count, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('idempotency_key', $qb->createNamedParameter($this->scopeKey($windowKind, $actorKey, $recipientHash, $entityType, $entityId))));
		self::assertSame(1, $qb->executeStatement(), 'counter edge fixture must update exactly one durable row');
	}
}
