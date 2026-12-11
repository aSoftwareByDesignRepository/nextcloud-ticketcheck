<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit\Public;

use OCA\Ticketcheck\Public\CrmHelpdeskWriteFacade;
use OCA\Ticketcheck\Public\DefectReportWriteFacade;
use OCA\Ticketcheck\Public\EscalationTicketWriteFacade;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * NN-12 / spec §10: the three Public facades are the frozen write seam for
 * sibling apps (customercheck, defectcheck, escalation). Group membership
 * must not change a single signature — this reflection snapshot fails CI
 * the moment any param, type, or return drifts.
 */
class FacadeSignatureContractTest extends TestCase
{
	/**
	 * Canonical signature serialization — param types, optionality,
	 * defaults, and return types all matter to sibling callers.
	 */
	private function signature(ReflectionClass $r): string
	{
		$out = [];
		foreach ($r->getMethods(ReflectionMethod::IS_PUBLIC) as $m) {
			if ($m->getDeclaringClass()->getName() !== $r->getName()) {
				continue;
			}
			$params = [];
			foreach ($m->getParameters() as $p) {
				$params[] = ($p->getType() ? (string)$p->getType() : 'none')
					. ' $' . $p->getName()
					. ($p->isDefaultValueAvailable() ? ' = ' . var_export($p->getDefaultValue(), true) : '');
			}
			$out[] = $m->getName() . '(' . implode(', ', $params) . ')'
				. ($m->hasReturnType() ? ': ' . (string)$m->getReturnType() : '');
		}
		sort($out);
		return implode("\n", $out);
	}

	public function testCrmHelpdeskWriteFacadeSignatureFrozen(): void
	{
		// SU-FM-03: v2 adds createTicket() + optional ticket seams (additive;
		// existing three-arg constructions keep working via defaults).
		self::assertSame(
			"__construct(OCA\Ticketcheck\Service\ProjectService \$projectService, OCA\Ticketcheck\Db\HelpdeskCustomerMapper \$customerMapper, OCP\IGroupManager \$groupManager, ?OCA\Ticketcheck\Service\TicketService \$ticketService = NULL, ?OCP\IUserSession \$userSession = NULL, ?OCP\IUserManager \$userManager = NULL, ?Psr\Log\LoggerInterface \$logger = NULL)\n"
			. "createCustomer(OCA\Ticketcheck\Public\CrmHelpdeskWriteRequest \$req): OCA\Ticketcheck\Public\FacadeResult\n"
			. "createTicket(OCA\Ticketcheck\Public\CrmHelpdeskTicketCreateRequest \$req): OCA\Ticketcheck\Public\FacadeResult\n"
			. "ensureLink(OCA\Ticketcheck\Public\CrmHelpdeskWriteRequest \$req): OCA\Ticketcheck\Public\FacadeResult",
			$this->signature(new ReflectionClass(CrmHelpdeskWriteFacade::class)),
		);
		self::assertSame(2, CrmHelpdeskWriteFacade::FACADE_VERSION);
	}

	public function testDefectReportWriteFacadeSignatureFrozen(): void
	{
		self::assertSame(
			"__construct(OCA\Ticketcheck\Service\TicketService \$ticketService, OCA\Ticketcheck\Service\GuestIdentityService \$identities, OCA\Ticketcheck\Service\GuestInviteService \$invites, OCA\Ticketcheck\Service\PortalActorResolver \$actorResolver, OCA\Ticketcheck\Service\IdempotencyService \$idempotency, OCA\Ticketcheck\Service\HtmlSanitizerService \$sanitizer, OCA\Ticketcheck\Service\TicketNotificationDispatcher \$notifier, Psr\Log\LoggerInterface \$logger, ?OCA\Ticketcheck\Service\TicketCategoryService \$ticketCategories = NULL)\n"
			. "createTicket(OCA\Ticketcheck\Public\DefectReportWriteRequest \$req): OCA\Ticketcheck\Public\FacadeResult\n"
			. "linkReporter(string \$idempotencyKey, int \$ticketId, string \$email, ?string \$displayName): OCA\Ticketcheck\Public\FacadeResult",
			$this->signature(new ReflectionClass(DefectReportWriteFacade::class)),
		);
	}

	public function testEscalationTicketWriteFacadeSignatureFrozen(): void
	{
		self::assertSame(
			"__construct(OCA\Ticketcheck\Service\TicketService \$ticketService, OCP\IUserSession \$userSession, OCP\IUserManager \$userManager, OCP\IGroupManager \$groupManager, OCA\Ticketcheck\Service\IdempotencyService \$idempotency, Psr\Log\LoggerInterface \$logger, ?OCA\Ticketcheck\Service\TicketCategoryService \$ticketCategories = NULL, ?OCA\Ticketcheck\Service\TicketResourceService \$ticketResources = NULL)\n"
			. "createTicket(OCA\Ticketcheck\Public\EscalationTicketWriteRequest \$req): OCA\Ticketcheck\Public\FacadeResult",
			$this->signature(new ReflectionClass(EscalationTicketWriteFacade::class)),
		);
	}
}
