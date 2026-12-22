<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit;

use OCA\Ticketcheck\Support\Mail\RoutingMatrix;
use PHPUnit\Framework\TestCase;

/**
 * PM-05d: the inbound-mail settings help is rendered from the same decision
 * table the contract test asserts - never hand-copied prose.
 */
class InboundRoutingHelpTemplateContractTest extends TestCase
{
	private function read(string $rel): string
	{
		$path = dirname(__DIR__, 2) . '/' . $rel;
		self::assertFileExists($path);
		return (string)file_get_contents($path);
	}

	public function testTemplateRendersRowsFromStatusData(): void
	{
		$tpl = $this->read('templates/parts/settings/inbound-mail.php');
		self::assertStringContainsString("\$tcImapStatus['reply_routing_help']", $tpl);
		self::assertStringContainsString("t((string)\$tcRoutingRow['scenarioKey'])", $tpl);
		self::assertStringContainsString("t((string)\$tcRoutingRow['sourceKey'])", $tpl);
		self::assertStringContainsString('tc-imap-routing-help', $tpl);
		// No hand-written routing sentence may be baked into the template.
		foreach (RoutingMatrix::shortForm() as $row) {
			self::assertStringNotContainsString("t('" . $row['sourceKey'] . "')", $tpl);
			self::assertStringNotContainsString("t('" . $row['scenarioKey'] . "')", $tpl);
		}
	}

	public function testConfigStatusComesFromTheDecisionTable(): void
	{
		$src = $this->read('lib/Service/InboundMailConfigService.php');
		self::assertStringContainsString("'reply_routing_help' => RoutingMatrix::shortForm()", $src);
	}

	public function testEveryShortFormKeyExistsInEnglishCatalog(): void
	{
		$catalog = json_decode($this->read('l10n/en.json'), true, 512, JSON_THROW_ON_ERROR);
		$translations = $catalog['translations'];
		self::assertArrayHasKey('routing_help_heading', $translations);
		foreach (RoutingMatrix::shortForm() as $row) {
			self::assertArrayHasKey($row['scenarioKey'], $translations);
			self::assertArrayHasKey($row['sourceKey'], $translations);
		}
	}
}
