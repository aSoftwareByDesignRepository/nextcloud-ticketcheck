<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Seed #28 contract: portal category filters mirror the staff split —
 * quick chips are the enabled roster only; advanced selects retain the full
 * roster and mark disabled rows with the exact staff suffix.
 */
final class PortalCategoryFilterTemplateContractTest extends TestCase
{
	private function read(string $rel): string
	{
		$path = dirname(__DIR__, 2) . '/' . $rel;
		self::assertFileExists($path);
		return (string)file_get_contents($path);
	}

	public function testPortalQuickChipsSkipDisabledCategoriesBeforeRenderingLink(): void
	{
		$tpl = $this->read('templates/common/portal-tickets-filters.php');
		$loop = strpos($tpl, "foreach ((\$_['categories'] ?? []) as \$category):");
		$guard = strpos($tpl, "if (!\$categoryEnabled) { continue; }");
		$chip = strpos($tpl, "p(\$portalFilterLink(['category' => \$category['key']]))", (int)$loop);
		self::assertNotFalse($loop);
		self::assertNotFalse($guard);
		self::assertNotFalse($chip);
		self::assertLessThan($chip, $guard, 'disabled-category guard must run before quick-chip markup');
		self::assertStringContainsString("array_key_exists('enabled', \$category)", $tpl, 'legacy fallback rows without enabled remain enabled');
	}

	public function testPortalAdvancedAndHomeSelectsUseExactStaffDisabledSuffix(): void
	{
		$staff = $this->read('templates/common/tickets-filters.php');
		$portalList = $this->read('templates/common/portal-tickets-filters.php');
		$portalHome = $this->read('templates/portal/index.php');
		$suffix = "p(' (' . \$l->t('disabled') . ')')";
		self::assertStringContainsString($suffix, $staff);
		self::assertStringContainsString($suffix, $portalList);
		self::assertStringContainsString($suffix, $portalHome);
		foreach ([$portalList, $portalHome] as $tpl) {
			self::assertStringContainsString('if (!$categoryEnabled)', $tpl);
			self::assertStringNotContainsString("t('disabled_label')", $tpl, 'filter suffix must match the staff filter key, not the settings badge key');
		}
	}

	public function testPortalControllersRequestFullCategoryRosterForFilterSurfaces(): void
	{
		$controller = $this->read('lib/Controller/CustomerPortalController.php');
		self::assertStringContainsString('...$this->categoryTemplateParams(true),', $controller);
		self::assertStringContainsString("'categories' => \$this->ticketCategories->options(\$locale !== '' ? \$locale : null, \$includeDisabled),", $controller);
	}
}
