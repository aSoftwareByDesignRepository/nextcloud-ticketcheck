<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit\Controller;

use PHPUnit\Framework\TestCase;

/**
 * Regression contract for the hide-done alias leak (issue-wave #42 follow-up).
 *
 * The hide-done filter must exclude every closed-state key from the status
 * registry (canonical done + legacy resolved/closed + custom closed statuses),
 * not only the literal "done". These are source contracts because the filter
 * is a private request-resolution step; the live Kanban Playwright spec proves
 * the runtime behavior against seeded legacy rows.
 */
final class TicketListHideDoneFilterContractTest extends TestCase
{
	private function appRoot(): string
	{
		return dirname(__DIR__, 3);
	}

	public function testControllerDerivesHideDoneExclusionFromClosedStatusRegistry(): void
	{
		$src = (string) file_get_contents($this->appRoot() . '/lib/Controller/TicketController.php');

		self::assertStringContainsString('hideDoneClosedStatusKeys()', $src);
		self::assertStringContainsString('->closedKeys(', $src);
		self::assertStringContainsString("'status_not_in'", $src);
		// The old literal-only exclusion must not return.
		self::assertStringNotContainsString("\$filters['status_not'] = 'done'", $src);
	}

	public function testMapperAppliesStatusNotInInBothQueryBuilders(): void
	{
		$src = (string) file_get_contents($this->appRoot() . '/lib/Db/TicketMapper.php');

		self::assertGreaterThanOrEqual(
			2,
			substr_count($src, "!empty(\$filters['status_not_in'])"),
			'status_not_in must be applied by both the list and export/count query builders',
		);
		self::assertStringContainsString('PARAM_STR_ARRAY', $src);
	}
}
