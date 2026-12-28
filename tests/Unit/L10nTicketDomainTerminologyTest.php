<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class L10nTicketDomainTerminologyTest extends TestCase
{
	private const EXPECTED_LABELS = [
		'pt' => [
			'ticket' => 'ticket',
			'tickets' => 'Tickets',
			'tickets_lowercase' => 'tickets',
		],
		'pt_BR' => [
			'ticket' => 'ticket',
			'tickets' => 'Tickets',
			'tickets_lowercase' => 'tickets',
		],
		'it' => [
			'ticket' => 'ticket',
			'tickets' => 'Ticket',
			'tickets_lowercase' => 'ticket',
		],
	];

	private const FORBIDDEN_PATTERNS = [
		'pt' => '/(?<![A-Za-zÀ-ÖØ-öø-ÿ_])(?:chamado|chamados|ingresso|ingressos)(?![A-Za-zÀ-ÖØ-öø-ÿ_])/iu',
		'pt_BR' => '/(?<![A-Za-zÀ-ÖØ-öø-ÿ_])(?:chamado|chamados|ingresso|ingressos)(?![A-Za-zÀ-ÖØ-öø-ÿ_])/iu',
		'it' => '/(?<![A-Za-zÀ-ÖØ-öø-ÿ_])(?:biglietto|biglietti)(?![A-Za-zÀ-ÖØ-öø-ÿ_])/iu',
	];

	private string $root;

	protected function setUp(): void
	{
		parent::setUp();
		$this->root = dirname(__DIR__, 2);
	}

	/**
	 * @return iterable<string, array{0:string}>
	 */
	public static function localeProvider(): iterable
	{
		foreach (array_keys(self::EXPECTED_LABELS) as $locale) {
			yield $locale => [$locale];
		}
	}

	#[DataProvider('localeProvider')]
	public function testTicketEntityLabelsUseTheDocumentedBinding(string $locale): void
	{
		$translations = $this->loadTranslations($locale);
		foreach (self::EXPECTED_LABELS[$locale] as $msgid => $expected) {
			self::assertArrayHasKey($msgid, $translations, $locale . ' dropped ' . $msgid);
			self::assertSame($expected, $translations[$msgid], $locale . ' must use the documented support-ticket term');
		}
	}

	#[DataProvider('localeProvider')]
	public function testCatalogHasNoAdmissionOrRegionalTicketVocabulary(string $locale): void
	{
		$translations = $this->loadTranslations($locale);
		$violations = [];
		foreach ($translations as $msgid => $value) {
			foreach ($this->flatten($value) as $leaf) {
				if (preg_match(self::FORBIDDEN_PATTERNS[$locale], $leaf) === 1) {
					$violations[] = $msgid;
				}
			}
		}
		self::assertSame([], array_values(array_unique($violations)), $locale . ' must not render support tickets with admission-ticket or regional vocabulary');
	}

	#[DataProvider('localeProvider')]
	public function testTicketPluralFormsStayNatural(string $locale): void
	{
		$translations = $this->loadTranslations($locale);
		$pluralKey = '_%n ticket total_::_%n tickets total_';
		$openKey = '_1 ticket has been open for more than 7 days_::_%n tickets have been open for more than 7 days_';
		$expected = [
			'pt' => [
				$pluralKey => ['%n ticket no total', '%n tickets no total'],
				$openKey => ['1 ticket está aberto há mais de 7 dias', '%n tickets estão abertos há mais de 7 dias'],
			],
			'pt_BR' => [
				$pluralKey => ['%n ticket no total', '%n tickets no total'],
				$openKey => ['1 ticket está aberto há mais de 7 dias', '%n tickets estão abertos há mais de 7 dias'],
			],
			'it' => [
				$pluralKey => ['%n ticket in totale', '%n ticket in totale'],
				$openKey => ['1 ticket è aperto da più di 7 giorni', '%n ticket sono aperti da più di 7 giorni'],
			],
		];
		foreach ($expected[$locale] as $msgid => $forms) {
			self::assertSame($forms, $translations[$msgid] ?? null, $locale . ' plural forms must keep the invariant/inflected ticket forms natural');
		}
	}

	#[DataProvider('localeProvider')]
	public function testJsMirrorHasNoAdmissionOrRegionalTicketVocabulary(string $locale): void
	{
		$path = $this->root . '/l10n/' . $locale . '.js';
		self::assertFileExists($path);
		$js = (string)file_get_contents($path);
		self::assertSame(0, preg_match(self::FORBIDDEN_PATTERNS[$locale], $js), $locale . '.js mirror carries forbidden ticket vocabulary');
	}

	/**
	 * @return array<string, mixed>
	 */
	private function loadTranslations(string $locale): array
	{
		$path = $this->root . '/l10n/' . $locale . '.json';
		self::assertFileExists($path);
		$data = json_decode((string)file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
		self::assertIsArray($data);
		$translations = $data['translations'] ?? [];
		self::assertIsArray($translations);

		return $translations;
	}

	/**
	 * @return list<string>
	 */
	private function flatten(mixed $value): array
	{
		if (is_string($value)) {
			return [$value];
		}
		if (!is_array($value)) {
			return [];
		}
		$out = [];
		foreach ($value as $item) {
			array_push($out, ...$this->flatten($item));
		}

		return $out;
	}
}
