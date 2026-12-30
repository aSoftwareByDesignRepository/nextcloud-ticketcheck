<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Service;

use OCA\Ticketcheck\Db\TicketStatus;
use OCA\Ticketcheck\Db\TicketStatusMapper;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\L10N\IFactory;
use OCP\Lock\ILockingProvider;
use Psr\Log\LoggerInterface;

/**
 * Single authority for ticket status registry, labels, lifecycle, and ordering.
 * Spec: workflow-statuses-nextcloud-attachments-2026-12-04 FM-02/FM-03.
 */
class TicketStatusService
{
	public const MAX_LABEL_LENGTH = 60;
	public const MAX_KEY_LENGTH = 32;
	public const MAX_STATUSES = 30;
	public const DEFAULT_INITIAL_KEY = 'new';
	public const DEFAULT_PROGRESS_KEY = 'in_progress';

	/** @var array<string,string> legacy alias => canonical key */
	public const LEGACY_ALIASES = [
		'open' => 'new',
		'working' => 'in_progress',
		'inprogress' => 'in_progress',
		'waiting_customer' => 'waiting',
		'resolved' => 'done',
		'closed' => 'done',
	];

	/** @var array<string,array{position:int,state_class:string,l10n:string}> */
	public const BUILTIN_DEFAULTS = [
		'new' => ['position' => 0, 'state_class' => TicketStatus::STATE_OPEN, 'l10n' => 'status_new'],
		'in_progress' => ['position' => 1, 'state_class' => TicketStatus::STATE_OPEN, 'l10n' => 'status_in_progress'],
		'waiting' => ['position' => 2, 'state_class' => TicketStatus::STATE_WAITING, 'l10n' => 'status_waiting'],
		'done' => ['position' => 3, 'state_class' => TicketStatus::STATE_CLOSED, 'l10n' => 'status_done'],
	];

	/** @var array<string,TicketStatus>|null */
	private ?array $cache = null;
	/** @var list<string>|null */
	private ?array $availableLocales = null;

	public function __construct(
		private readonly TicketStatusMapper $mapper,
		private readonly IDBConnection $db,
		private readonly IConfig $config,
		private readonly IFactory $l10nFactory,
		private readonly ILockingProvider $locking,
		private readonly LoggerInterface $logger,
	) {
	}

	/** @return array<string,TicketStatus> key => entity, request-cached */
	public function map(): array
	{
		if ($this->cache === null) {
			$this->cache = [];
			try {
				foreach ($this->mapper->findAll() as $status) {
					$this->cache[(string)$status->getStatusKey()] = $status;
				}
			} catch (\Throwable $e) {
				$this->logger->warning('TicketStatusService: status table unreadable, using builtin fallback', ['exception' => $e]);
				$this->cache = [];
			}
		}
		return $this->cache;
	}

	public function clearCache(): void
	{
		$this->cache = null;
	}

	/** @return TicketStatus[] */
	public function listStatuses(bool $includeDisabled = true): array
	{
		// Overlay missing builtins instead of replacing the list only when
		// the table is empty: a table holding a single custom row must still
		// expose new/in_progress/waiting/done (issue #39). Persisted rows
		// win by key, so admin-customized labels/positions are preserved.
		$rows = $this->overlayBuiltins(array_values($this->map()));
		if (!$includeDisabled) {
			$rows = array_values(array_filter($rows, static fn(TicketStatus $s): bool => $s->getIsEnabled() !== false));
		}
		usort($rows, static function (TicketStatus $a, TicketStatus $b): int {
			return [$a->getPosition(), (string)$a->getStatusKey()] <=> [$b->getPosition(), (string)$b->getStatusKey()];
		});
		return $rows;
	}

	/**
	 * Add a synthetic builtin row for every BUILTIN_DEFAULTS key absent from
	 * the persisted rows. Persisted entities always win; keys are unique so
	 * a builtin can never appear twice.
	 *
	 * @param list<TicketStatus> $rows
	 * @return list<TicketStatus>
	 */
	private function overlayBuiltins(array $rows): array
	{
		$byKey = [];
		foreach ($rows as $row) {
			$key = (string)$row->getStatusKey();
			if ($key !== '') {
				$byKey[$key] = $row;
			}
		}
		foreach ($this->syntheticBuiltins() as $builtin) {
			$key = (string)$builtin->getStatusKey();
			if (!isset($byKey[$key])) {
				$byKey[$key] = $builtin;
			}
		}
		return array_values($byKey);
	}

	/** @return list<string> */
	public function keys(bool $includeDisabled = true): array
	{
		return array_map(static fn(TicketStatus $s): string => (string)$s->getStatusKey(), $this->listStatuses($includeDisabled));
	}

	public function normalizeKey(?string $key): string
	{
		$normalized = strtolower(trim((string)$key));
		if ($normalized === '') {
			return self::DEFAULT_INITIAL_KEY;
		}
		return self::LEGACY_ALIASES[$normalized] ?? $normalized;
	}

	public function isValidKey(string $key): bool
	{
		$key = $this->normalizeKey($key);
		// Builtin keys are reserved and always recognized even before their
		// rows are persisted; custom keys must exist in the registry map.
		return isset(self::BUILTIN_DEFAULTS[$key]) || isset($this->map()[$key]);
	}

	public function isEnabledKey(string $key): bool
	{
		$key = $this->normalizeKey($key);
		$row = $this->map()[$key] ?? null;
		if ($row !== null) {
			return $row->getIsEnabled() !== false;
		}
		// Unpersisted builtins are served as enabled synthetic rows; an
		// unknown custom key is not an enabled status.
		return isset(self::BUILTIN_DEFAULTS[$key]);
	}

	public function stateClassFor(?string $key): string
	{
		$key = $this->normalizeKey($key);
		$map = $this->map();
		$row = $map[$key] ?? null;
		if ($row !== null) {
			$class = (string)$row->getStateClass();
			return in_array($class, [TicketStatus::STATE_OPEN, TicketStatus::STATE_WAITING, TicketStatus::STATE_CLOSED], true)
				? $class
				: TicketStatus::STATE_OPEN;
		}
		$builtin = self::BUILTIN_DEFAULTS[$key]['state_class'] ?? null;
		return $builtin ?? TicketStatus::STATE_OPEN; // unknown legacy/corrupt keys fail visible as open
	}

	public function isOpenKey(?string $key): bool
	{
		return $this->stateClassFor($key) !== TicketStatus::STATE_CLOSED;
	}

	public function isWaitingKey(?string $key): bool
	{
		return $this->stateClassFor($key) === TicketStatus::STATE_WAITING;
	}

	public function isClosedKey(?string $key): bool
	{
		return $this->stateClassFor($key) === TicketStatus::STATE_CLOSED;
	}

	/** @return list<string> */
	public function keysByState(string $stateClass, bool $includeDisabled = true, bool $includeLegacyAliases = false): array
	{
		$keys = [];
		foreach ($this->listStatuses($includeDisabled) as $status) {
			if ((string)$status->getStateClass() === $stateClass) {
				$keys[] = (string)$status->getStatusKey();
			}
		}
		if ($includeLegacyAliases) {
			foreach (self::LEGACY_ALIASES as $alias => $canonical) {
				if ($this->stateClassFor($canonical) === $stateClass) {
					$keys[] = $alias;
				}
			}
		}
		return array_values(array_unique($keys));
	}

	/** @return list<string> */
	public function openKeys(bool $includeLegacyAliases = true): array
	{
		return array_values(array_unique(array_merge(
			$this->keysByState(TicketStatus::STATE_OPEN, true, $includeLegacyAliases),
			$this->keysByState(TicketStatus::STATE_WAITING, true, $includeLegacyAliases),
		)));
	}

	/** @return list<string> */
	public function waitingKeys(bool $includeLegacyAliases = true): array
	{
		return $this->keysByState(TicketStatus::STATE_WAITING, true, $includeLegacyAliases);
	}

	/** @return list<string> */
	public function closedKeys(bool $includeLegacyAliases = true): array
	{
		return $this->keysByState(TicketStatus::STATE_CLOSED, true, $includeLegacyAliases);
	}

	public function labelFor(string $key, ?string $locale = null): string
	{
		$canonical = $this->normalizeKey($key);
		$map = $this->map();
		$row = $map[$canonical] ?? null;
		if ($row !== null) {
			return $this->labelForRow($row, $locale);
		}
		if (isset(self::BUILTIN_DEFAULTS[$canonical])) {
			return $this->builtinLabel($canonical, $locale);
		}
		// Unknown/corrupt: visible fallback, never blank.
		return $key;
	}

	/** @return array<string,string> */
	public function labelMap(?string $locale = null, bool $includeDisabled = true): array
	{
		$out = [];
		foreach ($this->listStatuses($includeDisabled) as $status) {
			$out[(string)$status->getStatusKey()] = $this->labelForRow($status, $locale);
		}
		if ($out === []) {
			foreach (self::BUILTIN_DEFAULTS as $key => $_meta) {
				$out[$key] = $this->builtinLabel($key, $locale);
			}
		}
		return $out;
	}

	/** @return list<array{key:string,label:string,stateClass:string,enabled:bool,builtin:bool,position:int}> */
	public function options(?string $locale = null, bool $includeDisabled = false): array
	{
		$out = [];
		foreach ($this->listStatuses($includeDisabled) as $status) {
			$out[] = [
				'key' => (string)$status->getStatusKey(),
				'label' => $this->labelForRow($status, $locale),
				'stateClass' => $this->stateClassFor((string)$status->getStatusKey()),
				'enabled' => $status->getIsEnabled() !== false,
				'builtin' => $status->getBuiltin() === true,
				'position' => (int)$status->getPosition(),
			];
		}
		return $out;
	}

	public function resolveWriteKey(?string $key, bool $allowDisabled = false): string
	{
		$normalized = $this->normalizeKey($key);
		$row = $this->map()[$normalized] ?? null;
		if ($row === null) {
			// Unpersisted builtins remain valid write targets via the
			// synthetic fallback; anything else is an unknown status.
			if (!isset(self::BUILTIN_DEFAULTS[$normalized])) {
				throw new \InvalidArgumentException('invalid_status');
			}
			return $normalized;
		}
		if (!$allowDisabled && $row->getIsEnabled() === false) {
			throw new \InvalidArgumentException('status_disabled');
		}
		return $normalized;
	}

	public function canTransition(?string $from, ?string $to): bool
	{
		$fromKey = $this->normalizeKey($from);
		$toKey = $this->normalizeKey($to);
		if ($fromKey === $toKey) {
			return true;
		}
		if (!$this->isEnabledKey($toKey)) {
			return false;
		}
		// Unknown/unparseable current status can move to any enabled target (repair escape hatch).
		$map = $this->map();
		$knownFrom = isset($map[$fromKey]) || isset(self::BUILTIN_DEFAULTS[$fromKey]);
		if (!$knownFrom) {
			return $this->isEnabledKey($toKey);
		}
		if ($this->isClosedKey($fromKey)) {
			return !$this->isClosedKey($toKey); // closed -> any enabled non-closed
		}
		// open/waiting -> any enabled target
		return $this->isValidKey($toKey);
	}

	/** @return list<string> */
	public function allowedTransitionTargets(?string $from): array
	{
		$fromKey = $this->normalizeKey($from);
		$targets = [];
		foreach ($this->listStatuses(false) as $status) {
			$key = (string)$status->getStatusKey();
			if ($key === $fromKey) {
				continue;
			}
			if ($this->canTransition($from, $key)) {
				$targets[] = $key;
			}
		}
		return $targets;
	}

	private function labelForRow(TicketStatus $status, ?string $locale): string
	{
		$key = (string)$status->getStatusKey();
		$labels = $status->getLabelsMap();
		$chain = $this->localeFallbackChain($locale);
		foreach ($chain as $candidate) {
			$label = trim((string)($labels[$candidate] ?? ''));
			if ($label !== '') {
				return $label;
			}
		}
		foreach ($labels as $label) {
			$label = trim((string)$label);
			if ($label !== '') {
				return $label;
			}
		}
		if ($status->getBuiltin() === true || isset(self::BUILTIN_DEFAULTS[$key])) {
			return $this->builtinLabel($key, $locale);
		}
		return $key;
	}

	private function builtinLabel(string $key, ?string $locale): string
	{
		$l10nKey = self::BUILTIN_DEFAULTS[$key]['l10n'] ?? ('status_' . $key);
		try {
			$l = $this->l10nFactory->get('ticketcheck', $this->normalizeLocale($locale) ?? $this->config->getSystemValueString('default_language', 'en'));
			$translated = $l->t($l10nKey);
			if (is_string($translated) && $translated !== '' && $translated !== $l10nKey) {
				return $translated;
			}
		} catch (\Throwable) {
			// fall through
		}
		// Final deterministic fallback.
		return match ($key) {
			'new' => 'New',
			'in_progress' => 'In progress',
			'waiting' => 'Waiting',
			'done' => 'Done',
			default => $key,
		};
	}

	/** @return list<string> */
	private function localeFallbackChain(?string $locale): array
	{
		$chain = [];
		$primary = $this->normalizeLocale($locale);
		if ($primary !== null) {
			$chain[] = $primary;
		}
		$system = $this->normalizeLocale($this->config->getSystemValueString('default_language', 'en'));
		if ($system !== null) {
			$chain[] = $system;
		}
		$chain[] = 'en';
		return array_values(array_unique($chain));
	}

	private function normalizeLocale(?string $locale): ?string
	{
		$locale = trim((string)$locale);
		if ($locale === '') {
			return null;
		}
		$locale = str_replace('-', '_', $locale);
		return $locale;
	}

	/** @return TicketStatus[] */
	private function syntheticBuiltins(): array
	{
		$out = [];
		foreach (self::BUILTIN_DEFAULTS as $key => $meta) {
			$row = new TicketStatus();
			$row->setId(0);
			$row->setStatusKey($key);
			$row->setLabels(null);
			$row->setPosition($meta['position']);
			$row->setStateClass($meta['state_class']);
			$row->setBuiltin(true);
			$row->setIsEnabled(true);
			$out[] = $row;
		}
		return $out;
	}

	/** @return list<string> */
	public function availableLocales(): array
	{
		if ($this->availableLocales !== null) {
			return $this->availableLocales;
		}
		$locales = [];
		$dir = dirname(__DIR__, 2) . '/l10n';
		foreach (glob($dir . '/*.json') ?: [] as $file) {
			$name = basename($file, '.json');
			if ($name !== '' && $name !== 'l10n') {
				$locales[] = $name;
			}
		}
		sort($locales);
		$this->availableLocales = array_values(array_unique($locales));
		return $this->availableLocales;
	}

	/** @return array{key:string,labels:array<string,string>,label:string,stateClass:string,builtin:bool,enabled:bool,position:int,ticketCount:int} */
	public function toDto(TicketStatus $status, ?string $locale = null, int $ticketCount = 0): array
	{
		return [
			'key' => (string)$status->getStatusKey(),
			'labels' => $status->getLabelsMap(),
			'label' => $this->labelForRow($status, $locale),
			'stateClass' => $this->stateClassFor((string)$status->getStatusKey()),
			'builtin' => $status->getBuiltin() === true,
			'enabled' => $status->getIsEnabled() !== false,
			'position' => (int)$status->getPosition(),
			'ticketCount' => $ticketCount,
		];
	}

	/** @return list<array{key:string,labels:array<string,string>,label:string,stateClass:string,builtin:bool,enabled:bool,position:int,ticketCount:int}> */
	public function listDtos(?string $locale = null): array
	{
		$counts = $this->safeTicketCounts();
		$out = [];
		foreach ($this->listStatuses(true) as $status) {
			$key = (string)$status->getStatusKey();
			$out[] = $this->toDto($status, $locale, $counts[$key] ?? 0);
		}
		return $out;
	}

	/** @return array<string,int> */
	private function safeTicketCounts(): array
	{
		try {
			return $this->mapper->countTicketsGrouped();
		} catch (\Throwable $e) {
			$this->logger->warning('TicketStatusService: ticket count query failed', ['exception' => $e]);
			return [];
		}
	}

	/** @param array<string,mixed> $labels */
	private function normalizeLabels(array $labels): array
	{
		$out = [];
		foreach ($labels as $locale => $label) {
			if (!is_string($locale) || !is_string($label)) {
				continue;
			}
			$locale = $this->normalizeLocale($locale);
			$label = trim($label);
			if ($locale === null || $label === '') {
				continue;
			}
			if (mb_strlen($label) > self::MAX_LABEL_LENGTH) {
				throw new \InvalidArgumentException('status_label_too_long');
			}
			$out[$locale] = $label;
		}
		return $out;
	}

	private function assertStateClass(string $stateClass): string
	{
		$stateClass = strtolower(trim($stateClass));
		if (!in_array($stateClass, [TicketStatus::STATE_OPEN, TicketStatus::STATE_WAITING, TicketStatus::STATE_CLOSED], true)) {
			throw new \InvalidArgumentException('invalid_state_class');
		}
		return $stateClass;
	}

	private function slugFromLabels(array $labels): string
	{
		$candidate = trim((string)($labels['en'] ?? ''));
		if ($candidate === '') {
			$candidate = trim((string)($this->config->getSystemValueString('default_language', 'en')));
			$candidate = trim((string)($labels[$candidate] ?? ''));
		}
		if ($candidate === '') {
			foreach ($labels as $label) {
				$candidate = trim((string)$label);
				if ($candidate !== '') {
					break;
				}
			}
		}
		$ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $candidate);
		$ascii = is_string($ascii) && $ascii !== '' ? $ascii : $candidate;
		$ascii = strtolower($ascii);
		$ascii = preg_replace('/[^a-z0-9]+/', '_', $ascii) ?? '';
		$ascii = trim($ascii, '_');
		if ($ascii === '') {
			$ascii = 'status';
		}
		if (strlen($ascii) > self::MAX_KEY_LENGTH) {
			$ascii = rtrim(substr($ascii, 0, self::MAX_KEY_LENGTH), '_');
		}
		return $ascii !== '' ? $ascii : 'status';
	}

	private function nextKey(string $base): string
	{
		$base = substr($base, 0, self::MAX_KEY_LENGTH);
		$base = rtrim($base, '_') ?: 'status';
		$candidate = $base;
		$n = 2;
		while ($this->keyExistsOrReserved($candidate)) {
			$suffix = '_' . $n;
			$trunc = substr($base, 0, max(1, self::MAX_KEY_LENGTH - strlen($suffix)));
			$trunc = rtrim($trunc, '_') ?: 'status';
			$candidate = $trunc . $suffix;
			$n++;
		}
		return $candidate;
	}

	private function keyExistsOrReserved(string $key): bool
	{
		if (isset(self::BUILTIN_DEFAULTS[$key]) || isset(self::LEGACY_ALIASES[$key])) {
			return true;
		}
		try {
			return $this->mapper->keyExists($key);
		} catch (\Throwable) {
			return true; // fail closed on collision check
		}
	}

	/**
	 * Persist every missing BUILTIN_DEFAULTS row so the registry invariant
	 * (the four reserved keys exist in the table) holds before a write.
	 *
	 * MUST be called inside withMutationLock(). Insert-only: pre-existing
	 * rows are never updated or overwritten, so admin-customized labels and
	 * positions survive. A unique-index race is caught per row and resolved
	 * with a re-check; total failure (e.g. the table is missing during
	 * install) is logged and swallowed — the read overlay keeps the registry
	 * usable and a later write/repair/migration can retry the seed.
	 */
	public function ensureBuiltinRowsPersisted(): void
	{
		try {
			$existing = [];
			foreach ($this->mapper->findAll() as $row) {
				$existing[(string)$row->getStatusKey()] = true;
			}
			$now = new \DateTime('now', new \DateTimeZone('UTC'));
			foreach (self::BUILTIN_DEFAULTS as $key => $meta) {
				if (isset($existing[$key])) {
					continue;
				}
				$row = new TicketStatus();
				$row->setStatusKey($key);
				$row->setLabels(null);
				$row->setPosition($meta['position']);
				$row->setStateClass($meta['state_class']);
				$row->setBuiltin(true);
				$row->setIsEnabled(true);
				$row->setCreatedAt($now);
				$row->setUpdatedAt($now);

				$persisted = false;
				try {
					$this->mapper->insert($row);
					$persisted = true;
				} catch (\Throwable $insertError) {
					// A concurrent seeder/request may have won the unique index.
					try {
						$persisted = $this->mapper->keyExists($key);
					} catch (\Throwable) {
						$persisted = false;
					}
					if (!$persisted) {
						$this->logger->warning('TicketStatusService: builtin status row not persisted: ' . $key, ['exception' => $insertError]);
					}
				}
				if ($persisted) {
					$existing[$key] = true;
				}
			}
			$this->clearCache();
		} catch (\Throwable $e) {
			// Table missing / DB unavailable (install in progress): never
			// break the caller; synthetic builtins still cover reads.
			$this->logger->warning('TicketStatusService: ensureBuiltinRowsPersisted skipped', ['exception' => $e]);
		}
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array{key:string,labels:array<string,string>,label:string,stateClass:string,builtin:bool,enabled:bool,position:int,ticketCount:int}
	 */
	public function createStatus(array $input, ?string $locale = null): array
	{
		return $this->withMutationLock(function () use ($input, $locale): array {
			$this->ensureBuiltinRowsPersisted();
			if ($this->mapper->countAll() >= self::MAX_STATUSES) {
				throw new \InvalidArgumentException('status_limit_reached');
			}
			$labels = $this->normalizeLabels(is_array($input['labels'] ?? null) ? $input['labels'] : []);
			if ($labels === []) {
				throw new \InvalidArgumentException('status_label_required');
			}
			$stateClass = $this->assertStateClass((string)($input['stateClass'] ?? $input['state_class'] ?? ''));
			$key = $this->nextKey($this->slugFromLabels($labels));
			$now = new \DateTime('now', new \DateTimeZone('UTC'));
			$row = new TicketStatus();
			$row->setStatusKey($key);
			$row->setLabels(json_encode($labels, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
			$row->setPosition($this->nextPosition());
			$row->setStateClass($stateClass);
			$row->setBuiltin(false);
			$row->setIsEnabled(true);
			$row->setCreatedAt($now);
			$row->setUpdatedAt($now);
			$this->mapper->insert($row);
			$this->clearCache();
			return $this->toDto($row, $locale, 0);
		});
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array{key:string,labels:array<string,string>,label:string,stateClass:string,builtin:bool,enabled:bool,position:int,ticketCount:int}
	 */
	public function updateStatus(string $key, array $input, ?string $locale = null): array
	{
		return $this->withMutationLock(function () use ($key, $input, $locale): array {
			$this->ensureBuiltinRowsPersisted();
			$key = $this->normalizeKey($key);
			$row = $this->mapper->findByKey($key);
			if (array_key_exists('labels', $input)) {
				$labels = $this->normalizeLabels(is_array($input['labels']) ? $input['labels'] : []);
				if ($labels === [] && $row->getBuiltin() !== true) {
					throw new \InvalidArgumentException('status_label_required');
				}
				$row->setLabels($labels === [] ? null : json_encode($labels, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
			}
			if (array_key_exists('position', $input) && is_numeric($input['position'])) {
				$row->setPosition(max(0, (int)$input['position']));
			}
			if (array_key_exists('stateClass', $input) || array_key_exists('state_class', $input)) {
				$requested = $this->assertStateClass((string)($input['stateClass'] ?? $input['state_class']));
				if ($requested !== (string)$row->getStateClass()) {
					throw new \InvalidArgumentException('state_class_immutable');
				}
			}
			if (array_key_exists('enabled', $input) || array_key_exists('isEnabled', $input)) {
				$enabled = $this->toBool($input['enabled'] ?? $input['isEnabled'] ?? true);
				if ($row->getBuiltin() === true && !$enabled) {
					throw new \InvalidArgumentException('builtin_status_cannot_be_disabled');
				}
				$row->setIsEnabled($enabled);
			}
			$row->setUpdatedAt(new \DateTime('now', new \DateTimeZone('UTC')));
			$this->mapper->update($row);
			$this->clearCache();
			$counts = $this->safeTicketCounts();
			return $this->toDto($row, $locale, $counts[$key] ?? 0);
		});
	}

	/** @return array{reassigned:int} */
	public function deleteStatus(string $key, ?string $reassignTo = null): array
	{
		return $this->withMutationLock(function () use ($key, $reassignTo): array {
			$this->ensureBuiltinRowsPersisted();
			$key = $this->normalizeKey($key);
			$row = $this->mapper->findByKey($key);
			if ($row->getBuiltin() === true) {
				throw new \InvalidArgumentException('builtin_status_cannot_be_deleted');
			}
			$counts = $this->safeTicketCounts();
			$inUse = (int)($counts[$key] ?? 0);
			$target = $reassignTo !== null && trim($reassignTo) !== '' ? $this->normalizeKey($reassignTo) : null;
			if ($inUse > 0) {
				if ($target === null) {
					$e = new \InvalidArgumentException('status_reassign_required');
					throw $e;
				}
				if ($target === $key || !$this->isValidKey($target) || !$this->isEnabledKey($target)) {
					throw new \InvalidArgumentException('invalid_reassign_target');
				}
			}
			$reassigned = 0;
			$this->db->beginTransaction();
			try {
				if ($inUse > 0 && $target !== null) {
					$qb = $this->db->getQueryBuilder();
					$qb->update('helpdesk_tickets')
						->set('status', $qb->createNamedParameter($target))
						->where($qb->expr()->eq('status', $qb->createNamedParameter($key)));
					$reassigned = $qb->executeStatement();
				}
				$this->mapper->delete($row);
				$this->db->commit();
			} catch (\Throwable $e) {
				$this->db->rollBack();
				throw $e;
			}
			$this->clearCache();
			return ['reassigned' => $reassigned, 'ticketCount' => $inUse];
		});
	}

	/** @param list<string> $orderedKeys */
	public function reorder(array $orderedKeys): void
	{
		$this->withMutationLock(function () use ($orderedKeys): void {
			// Overlay-only builtins have no row to update; persist them first
			// so every findByKey() below resolves (issue #39).
			$this->ensureBuiltinRowsPersisted();
			$existing = array_map(static fn(TicketStatus $s): string => (string)$s->getStatusKey(), $this->listStatuses(true));
			$normalized = array_values(array_map(fn(string $k): string => $this->normalizeKey($k), $orderedKeys));
			sort($existing);
			$sorted = $normalized;
			sort($sorted);
			if ($existing !== $sorted || count($normalized) !== count(array_unique($normalized))) {
				throw new \InvalidArgumentException('invalid_status_order');
			}
			foreach ($normalized as $position => $key) {
				$row = $this->mapper->findByKey($key);
				$row->setPosition($position);
				$row->setUpdatedAt(new \DateTime('now', new \DateTimeZone('UTC')));
				$this->mapper->update($row);
			}
			$this->clearCache();
		});
	}

	/** @return array{version:int,statuses:list<array<string,mixed>>} */
	public function exportSnapshot(?string $locale = null): array
	{
		$statuses = [];
		foreach ($this->listStatuses(true) as $status) {
			$statuses[] = [
				'key' => (string)$status->getStatusKey(),
				'labels' => $status->getLabelsMap(),
				'stateClass' => (string)$status->getStateClass(),
				'builtin' => $status->getBuiltin() === true,
				'enabled' => $status->getIsEnabled() !== false,
				'position' => (int)$status->getPosition(),
			];
		}
		return ['version' => 1, 'statuses' => $statuses];
	}

	/** @param array<string,mixed> $payload @return array{created:int,updated:int} */
	public function importSnapshot(array $payload, ?string $locale = null): array
	{
		return $this->withMutationLock(function () use ($payload): array {
			$this->ensureBuiltinRowsPersisted();
			$rows = $payload['statuses'] ?? null;
			if (!is_array($rows)) {
				throw new \InvalidArgumentException('invalid_import_payload');
			}
			$created = 0;
			$updated = 0;
			foreach ($rows as $item) {
				if (!is_array($item)) {
					throw new \InvalidArgumentException('invalid_import_payload');
				}
				$key = $this->normalizeKey((string)($item['key'] ?? ''));
				if ($key === '' || !preg_match('/^[a-z0-9]+(_[a-z0-9]+)*$/', $key) || strlen($key) > self::MAX_KEY_LENGTH) {
					throw new \InvalidArgumentException('invalid_status_key');
				}
				$labels = $this->normalizeLabels(is_array($item['labels'] ?? null) ? $item['labels'] : []);
				$stateClass = $this->assertStateClass((string)($item['stateClass'] ?? $item['state_class'] ?? ''));
				$enabled = array_key_exists('enabled', $item) ? $this->toBool($item['enabled']) : (array_key_exists('isEnabled', $item) ? $this->toBool($item['isEnabled']) : true);
				$position = is_numeric($item['position'] ?? null) ? max(0, (int)$item['position']) : $this->nextPosition();
				$existing = null;
				try { $existing = $this->mapper->findByKey($key); } catch (\Throwable) { $existing = null; }
				$now = new \DateTime('now', new \DateTimeZone('UTC'));
				if ($existing === null) {
					if ($this->mapper->countAll() >= self::MAX_STATUSES) {
						throw new \InvalidArgumentException('status_limit_reached');
					}
					if (isset(self::LEGACY_ALIASES[$key])) {
						throw new \InvalidArgumentException('reserved_status_key');
					}
					$row = new TicketStatus();
					$row->setStatusKey($key);
					$row->setLabels($labels === [] ? null : json_encode($labels, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
					$row->setPosition($position);
					$row->setStateClass($stateClass);
					$row->setBuiltin(isset(self::BUILTIN_DEFAULTS[$key]));
					$row->setIsEnabled($row->getBuiltin() === true ? true : $enabled);
					$row->setCreatedAt($now);
					$row->setUpdatedAt($now);
					$this->mapper->insert($row);
					$created++;
				} else {
					if ((string)$existing->getStateClass() !== $stateClass) {
						throw new \InvalidArgumentException('state_class_immutable');
					}
					if ($existing->getBuiltin() === true && !$enabled) {
						throw new \InvalidArgumentException('builtin_status_cannot_be_disabled');
					}
					if ($labels !== [] || $existing->getBuiltin() !== true) {
						$existing->setLabels($labels === [] ? null : json_encode($labels, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
					}
					$existing->setPosition($position);
					if ($existing->getBuiltin() !== true) {
						$existing->setIsEnabled($enabled);
					}
					$existing->setUpdatedAt($now);
					$this->mapper->update($existing);
					$updated++;
				}
			}
			$this->clearCache();
			return ['created' => $created, 'updated' => $updated];
		});
	}

	private function nextPosition(): int
	{
		$max = -1;
		foreach ($this->listStatuses(true) as $status) {
			$max = max($max, (int)$status->getPosition());
		}
		return $max + 1;
	}

	private function toBool(mixed $value): bool
	{
		if (is_bool($value)) return $value;
		if ($value === 1 || $value === '1' || $value === 'true') return true;
		if ($value === 0 || $value === '0' || $value === 'false') return false;
		throw new \InvalidArgumentException('invalid_boolean');
	}

	/** @template T @param callable():T $fn @return T */
	private function withMutationLock(callable $fn): mixed
	{
		$path = 'apps/ticketcheck/status-registry';
		$this->locking->acquireLock($path, ILockingProvider::LOCK_EXCLUSIVE, 'TicketCheck status registry');
		try {
			return $fn();
		} finally {
			try { $this->locking->releaseLock($path, ILockingProvider::LOCK_EXCLUSIVE); } catch (\Throwable) {}
		}
	}
}
