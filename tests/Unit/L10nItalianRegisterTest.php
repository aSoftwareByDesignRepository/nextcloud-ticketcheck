<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Pins the documented Italian formal-B2B register and native-copy rules:
 * documentation/ticketcheck/decisions/20261228-italian-formal-register.md.
 *
 * - Body/help/error/mail/instructional copy uses Lei or impersonal phrasing.
 *   Informal tu/voi grammar in that copy is a defect.
 * - Compact controls may keep market-standard concise imperatives
 *   (documented exception — pinned here so it is never "repaired" away).
 * - No machine-translation artifacts, calque passives, or broken typography.
 */
final class L10nItalianRegisterTest extends TestCase
{
	/**
	 * Unambiguous informal-address markers. Lei forms differ for every one of
	 * these (può/deve/ha/vuole/voi-forms are never polite singulars here).
	 */
	private const INFORMAL_PATTERN = '/(?<![\w\x{00C0}-\x{00FF}])(?:puoi|devi|hai|vuoi|tornerai|siete|siate|voi|vostr[oaie]?|tuoi?|tua|tue)(?![\w\x{00C0}-\x{00FF}])/iu';

	/** Machine-translation artifacts repaired in the 2026-12-28 passes. */
	private const MT_ARTIFACT_PATTERN = '/(?<![\w\x{00C0}-\x{00FF}])(?:postare|verniciat\w*|resettare|nominare)(?![\w\x{00C0}-\x{00FF}])|perno in alto|accesso ai finanziamenti|base della conoscenza|bisogno di assegnazione|utenti di ricerca/iu';

	/** Accent written as a trailing ASCII apostrophe (e' instead of è). */
	private const ACCENT_APOSTROPHE_PATTERN = '/\b(?:e|si|cosi|perche|qualita|ne)\'(?=[\s,.;:!?…)]|$)/u';

	/**
	 * Keys synced from the shared license-page pack whose apostrophe
	 * normalisation is coordinator-routed shared-pack debt, not app scope.
	 * Remove entries as the pack is repaired upstream and re-synced.
	 */
	private const SHARED_PACK_APOSTROPHE_DEBT = [
		'Organisation license' => true,
		'Paste the license key you received after purchase. The web app stays free — this key unlocks %1$s for your organisation.' => true,
		'Paste your %1$s license key below to unlock %2$s. The web app stays free.' => true,
	];

	/** Representative pins: severe wrong-sense and register repairs. */
	private const EXACT_PINS = [
		'grant_access' => 'Concedi accesso',
		'provisioning_mode' => 'Provisioning',
		'pin_to_top' => 'Fissa in alto',
		'list_truncated' => '(troncato)',
		'logout' => 'Esci',
		'available_roles' => 'Ruoli disponibili:',
		'post_comment' => 'Invia commento',
		'error_posting_comment' => 'Impossibile pubblicare il commento',
		'create_article' => 'Crea articolo',
		'create_first_guest_user' => 'Crea il primo utente ospite',
		'create_new_guest_user' => 'Crea nuovo utente ospite',
		'internal_note' => 'Nota interna (non visibile al cliente)',
		'request_templates_empty' => 'Ancora nessun modello',
		'role_required' => 'Il ruolo è obbligatorio',
		'what_type_issue' => 'Che tipo di problema è questo?',
		'reply_preview' => 'Anteprima della risposta',
		'create_project_returns_here' => 'Dopo aver creato un progetto, tornerà a questo modulo.',
		'Comments & Activity' => 'Commenti e attività',
		'email_comment_view' => 'Visualizza ticket e risposta',
		'support_user_option' => 'Utente di supporto - Può creare ticket e visualizzare i ticket assegnati',
		'creating' => 'Creazione in corso…',
	];

	/** Documented concise-control exception: compact controls stay concise. */
	private const CONCISE_CONTROL_PINS = [
		'add_button' => 'Aggiungi',
		'save' => 'Salva',
		'cancel_button' => 'Annulla',
		'delete' => 'Elimina',
		'search' => 'Cerca',
	];

	private string $root;

	protected function setUp(): void
	{
		parent::setUp();
		$this->root = dirname(__DIR__, 2);
	}

	public function testNoInformalAddressFormsAnywhere(): void
	{
		$violations = [];
		foreach ($this->loadTranslations() as $msgid => $value) {
			foreach ($this->flatten($value) as $leaf) {
				if (preg_match(self::INFORMAL_PATTERN, $leaf) === 1) {
					$violations[] = $msgid;
				}
			}
		}
		self::assertSame([], array_values(array_unique($violations)), 'it catalog must not mix informal tu/voi address into formal-B2B copy');
	}

	public function testRepresentativeFormalAndNativePinsHold(): void
	{
		$translations = $this->loadTranslations();
		foreach (self::EXACT_PINS as $msgid => $expected) {
			self::assertArrayHasKey($msgid, $translations);
			self::assertSame($expected, $translations[$msgid], $msgid . ' must keep the repaired native/formal rendering');
		}
	}

	public function testConciseControlExceptionStaysDocumented(): void
	{
		$translations = $this->loadTranslations();
		foreach (self::CONCISE_CONTROL_PINS as $msgid => $expected) {
			self::assertArrayHasKey($msgid, $translations);
			self::assertSame($expected, $translations[$msgid], $msgid . ' is a documented concise control — do not force Lei forms onto compact controls');
		}
	}

	public function testNoMachineTranslationArtifacts(): void
	{
		$violations = [];
		foreach ($this->loadTranslations() as $msgid => $value) {
			foreach ($this->flatten($value) as $leaf) {
				if (preg_match(self::MT_ARTIFACT_PATTERN, $leaf) === 1) {
					$violations[] = $msgid;
				}
			}
		}
		self::assertSame([], array_values(array_unique($violations)), 'it catalog must not reintroduce machine-translation artifacts');
	}

	public function testNoAccentWrittenAsApostrophe(): void
	{
		$violations = [];
		foreach ($this->loadTranslations() as $msgid => $value) {
			foreach ($this->flatten($value) as $leaf) {
				if (preg_match(self::ACCENT_APOSTROPHE_PATTERN, $leaf) === 1) {
					$violations[] = $msgid;
				}
			}
		}
		self::assertSame([], array_values(array_unique($violations)), 'accents must be real letters (è/sì/perché), never trailing ASCII apostrophes');
	}

	public function testNoRequiredPassiveCalque(): void
	{
		$violations = [];
		foreach ($this->loadTranslations() as $msgid => $value) {
			foreach ($this->flatten($value) as $leaf) {
				if (preg_match('/\b(?:è|sono|sia|siano|viene|vengono)\s+richiest/u', $leaf) === 1) {
					$violations[] = $msgid;
				}
			}
		}
		self::assertSame([], array_values(array_unique($violations)), 'validation copy uses obbligatorio/necessario, not the is-required passive calque');
	}

	public function testEllipsisIsSingleCharacter(): void
	{
		$violations = [];
		foreach ($this->loadTranslations() as $msgid => $value) {
			foreach ($this->flatten($value) as $leaf) {
				if (str_contains($leaf, '...')) {
					$violations[] = $msgid;
				}
			}
		}
		self::assertSame([], array_values(array_unique($violations)), 'ellipsis is the single character …, never three dots');
	}

	public function testElisionApostropheIsTypographic(): void
	{
		$violations = [];
		foreach ($this->loadTranslations() as $msgid => $value) {
			if (isset(self::SHARED_PACK_APOSTROPHE_DEBT[$msgid])) {
				continue;
			}
			foreach ($this->flatten($value) as $leaf) {
				if (preg_match('/[\p{L}]\'[\p{L}]/u', $leaf) === 1) {
					$violations[] = $msgid;
				}
			}
		}
		self::assertSame([], array_values(array_unique($violations)), 'elisions use the typographic apostrophe ’, except documented shared-pack debt');
	}

	public function testSizesUseSpacedUnits(): void
	{
		$violations = [];
		foreach ($this->loadTranslations() as $msgid => $value) {
			foreach ($this->flatten($value) as $leaf) {
				if (preg_match('/\d(?:MB|GB|KB)\b/', $leaf) === 1) {
					$violations[] = $msgid;
				}
			}
		}
		self::assertSame([], array_values(array_unique($violations)), 'sizes use spaced units (10 MB), never 10MB');
	}

	public function testJsMirrorCarriesTheSameRepairs(): void
	{
		$path = $this->root . '/l10n/it.js';
		self::assertFileExists($path);
		$js = (string)file_get_contents($path);
		self::assertStringContainsString('"grant_access" : "Concedi accesso"', $js, 'it.js mirror must be regenerated from the repaired catalog');
		self::assertStringNotContainsString('Accesso ai finanziamenti', $js);
		self::assertStringNotContainsString('(verniciato)', $js);
		self::assertSame(0, preg_match(self::INFORMAL_PATTERN, $js), 'it.js mirror carries informal address forms — regenerate it');
	}

	/**
	 * @return array<string, mixed>
	 */
	private function loadTranslations(): array
	{
		$path = $this->root . '/l10n/it.json';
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
