<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit\Service;

use OCA\Ticketcheck\Db\AssignmentMapper;
use OCA\Ticketcheck\Db\AttachmentMapper;
use OCA\Ticketcheck\Db\CommentMapper;
use OCA\Ticketcheck\Db\GuestProjectAccessMapper;
use OCA\Ticketcheck\Db\HelpdeskCustomerMapper;
use OCA\Ticketcheck\Db\HelpdeskProjectMapper;
use OCA\Ticketcheck\Db\KBArticleMapper;
use OCA\Ticketcheck\Db\KBCategoryMapper;
use OCA\Ticketcheck\Db\TicketMapper;
use OCA\Ticketcheck\Service\AttachmentCleanupService;
use OCA\Ticketcheck\Service\DeletionService;
use OCA\Ticketcheck\Service\TemplateService;
use OCA\Ticketcheck\Service\TicketRelationService;
use OCA\Ticketcheck\Service\TicketWorkflowLock;
use OCP\DB\IResult;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * SF-6: the project deletion preview must count hd_req_templates —
 * the cascade deletes them under lock, so a preview that ignores them
 * lies (can_delete=true, total_affected=0) for template-only projects.
 */
class DeletionServiceProjectTemplatePreviewTest extends TestCase
{
	public function testProjectPreviewCountsRequestTemplates(): void
	{
		$ticketMapper = $this->createMock(TicketMapper::class);
		$ticketMapper->method('findByProjectId')->willReturn([]);

		// Three COUNT(*) probes run in order: assignment rules (0),
		// guest access (0), request templates (3).
		$counts = [0, 0, 3];

		$makeResult = function (int $count): IResult {
			$result = $this->createMock(IResult::class);
			$result->method('fetchOne')->willReturn((string)$count);
			return $result;
		};

		$qb = $this->createMock(IQueryBuilder::class);
		$qb->method('select')->willReturnSelf();
		$qb->method('from')->willReturnSelf();
		$qb->method('where')->willReturnSelf();
		$qb->method('createFunction')->willReturn('COUNT(*)');
		$qb->method('createNamedParameter')->willReturn('p1');
		$expr = $this->createMock(IExpressionBuilder::class);
		$expr->method('eq')->willReturn('eq-expr');
		$qb->method('expr')->willReturn($expr);
		$qb->method('executeQuery')->willReturnCallback(
			function () use (&$counts, $makeResult): IResult {
				return $makeResult(array_shift($counts) ?? 0);
			}
		);

		$db = $this->createMock(IDBConnection::class);
		$db->method('getQueryBuilder')->willReturn($qb);

		$service = new DeletionService(
			$db,
			$ticketMapper,
			$this->createMock(CommentMapper::class),
			$this->createMock(AttachmentMapper::class),
			$this->createMock(HelpdeskCustomerMapper::class),
			$this->createMock(HelpdeskProjectMapper::class),
			$this->createMock(KBArticleMapper::class),
			$this->createMock(KBCategoryMapper::class),
			$this->createMock(AssignmentMapper::class),
			$this->createMock(GuestProjectAccessMapper::class),
			$this->createMock(IUserSession::class),
			$this->createMock(LoggerInterface::class),
			$this->createMock(AttachmentCleanupService::class),
			$this->createMock(TicketRelationService::class),
			$this->createMock(TicketWorkflowLock::class),
			$this->createMock(TemplateService::class),
			$this->createMock(IUserManager::class),
		);

		$result = $service->analyzeDependencies('project', 7);

		self::assertSame(3, $result['dependencies']['request_templates'] ?? null);
		self::assertSame(3, $result['total_affected']);
		self::assertTrue($result['requires_cascade']);
	}
}
