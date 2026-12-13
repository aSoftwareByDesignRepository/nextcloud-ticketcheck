<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The request-template "Name" label is admin-visible chrome. Key parity alone
 * cannot prove translatedness: sibling catalogs may carry the English word as
 * their value. Pin the catalog-local naming terminology for every shipped
 * locale, including the generated JS mirror consumed by the browser.
 */
final class L10nRequestTemplateTerminologyTest extends TestCase
{
	private const MSGID = 'request_template_name';

	/**
	 * German "Name" is a documented true cognate. Every other value uses the
	 * terminology already present in that catalog's name/project_name family.
	 */
	private const EXPECTED_BY_LOCALE = [
		'en' => 'Name',
		'de' => 'Name',
		'da' => 'Navn',
		'es' => 'Nombre',
		'fr' => 'Nom',
		'it' => 'Nome',
		'nb' => 'Navn',
		'nl' => 'Naam',
		'pl' => 'Nazwa',
		'pt' => 'Nome',
		'pt_BR' => 'Nome',
		'ru' => 'Название',
		'sv' => 'Namn',
		'tr' => 'Ad',
		'zh_CN' => '名称',
		'zh_TW' => '名稱',
	];

	private const IDENTITY_COGNATE_ALLOWLIST = [
		'de' => true,
	];

	private string $root;

	protected function setUp(): void
	{
		parent::setUp();
		$this->root = dirname(__DIR__, 2);
	}

	/**
	 * @return iterable<string, array{0:string,1:string}>
	 */
	public static function requestTemplateNameProvider(): iterable
	{
		foreach (self::EXPECTED_BY_LOCALE as $locale => $expected) {
			yield $locale => [$locale, $expected];
		}
	}

	#[DataProvider('requestTemplateNameProvider')]
	public function testRequestTemplateNameUsesCatalogLocalTerminology(string $locale, string $expected): void
	{
		$translations = $this->loadTranslations($locale);
		self::assertArrayHasKey(self::MSGID, $translations, $locale . ' dropped ' . self::MSGID);
		self::assertSame(
			$expected,
			$translations[self::MSGID],
			$locale . ' must render the request-template Name label in catalog-local terminology',
		);
	}

	public function testCopiedEnglishCensusHasNoUndocumentedRows(): void
	{
		$violations = [];
		foreach (self::EXPECTED_BY_LOCALE as $locale => $_expected) {
			if ($locale === 'en' || isset(self::IDENTITY_COGNATE_ALLOWLIST[$locale])) {
				continue;
			}
			$translations = $this->loadTranslations($locale);
			if (($translations[self::MSGID] ?? null) === 'Name') {
				$violations[] = $locale;
			}
		}
		self::assertSame([], $violations, 'request_template_name copied English outside documented cognates: ' . implode(', ', $violations));
	}

	#[DataProvider('requestTemplateNameProvider')]
	public function testJsMirrorCarriesTheSameLocalizedValue(string $locale, string $expected): void
	{
		$path = $this->root . '/l10n/' . $locale . '.js';
		self::assertFileExists($path);
		$js = (string) file_get_contents($path);
		$needle = "\t" . json_encode(self::MSGID, JSON_UNESCAPED_UNICODE)
			. ' : ' . json_encode($expected, JSON_UNESCAPED_UNICODE) . ',';
		self::assertTrue(
			str_contains($js, $needle),
			$locale . '.js mirror does not carry the localized ' . self::MSGID . ' value',
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function loadTranslations(string $locale): array
	{
		$path = $this->root . '/l10n/' . $locale . '.json';
		self::assertFileExists($path);
		$data = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
		self::assertIsArray($data);
		$translations = $data['translations'] ?? [];
		self::assertIsArray($translations);

		return $translations;
	}
}
