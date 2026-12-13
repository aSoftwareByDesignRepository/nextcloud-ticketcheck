<?php

declare(strict_types=1);

/**
 * Per-project request templates (spec: request-templates-2026-12-12 FM-03).
 *
 * One writer per entity: all validation and persistence for
 * hd_req_templates. Mutations serialize on the same project-members
 * workflow lock as intake links. Templates are client-side prefill
 * only — this service never touches the ticket write path (NN-04).
 *
 * @copyright Copyright (c) 2026, Lara Raffel, Alexander Mäule and Hauke Klünder
 * @license AGPL-3.0-or-later
 */

namespace OCA\Ticketcheck\Service;

use OCA\Ticketcheck\Db\RequestTemplate;
use OCA\Ticketcheck\Db\RequestTemplateMapper;
use OCA\Ticketcheck\Db\Ticket;
use OCA\Ticketcheck\Exception\ValidationException;
use OCP\DB\Exception as DbException;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

class RequestTemplateService
{
	public const MAX_PER_PROJECT = 25;
	public const MAX_DELIVERED = 50;
	// Cumulative delivery budget (all string fields): 50 × 64 KiB
	// bodies would embed ~3.2 MiB in the portal page (NFR bound).
	public const MAX_DELIVERED_BYTES = 262144;
	public const MAX_BODY_BYTES = 65536;
	public const MAX_SORT_ORDER = 9999;

	private RequestTemplateMapper $templateMapper;
	private IUserSession $userSession;
	private PermissionService $permissionService;
	private TicketWorkflowLock $workflowLock;
	private ProjectService $projectService;
	private TicketCategoryService $categoryService;
	private ?LoggerInterface $logger;

	public function __construct(
		RequestTemplateMapper $templateMapper,
		IUserSession $userSession,
		PermissionService $permissionService,
		TicketWorkflowLock $workflowLock,
		ProjectService $projectService,
		TicketCategoryService $categoryService,
		?LoggerInterface $logger = null
	) {
		$this->templateMapper = $templateMapper;
		$this->userSession = $userSession;
		$this->permissionService = $permissionService;
		$this->workflowLock = $workflowLock;
		$this->projectService = $projectService;
		$this->categoryService = $categoryService;
		$this->logger = $logger;
	}

	/**
	 * Create a template. `created_by` is always the session actor —
	 * any `created_by` key in $fields is ignored (never trusted).
	 *
	 * @param array<string,mixed> $fields
	 * @return array<string,mixed> decorated row
	 * @throws ValidationException field-map vocabulary
	 * @throws \Exception 'Project not found' | 'Access denied' | 'User not authenticated'
	 */
	public function create(int $projectId, array $fields): array
	{
		return $this->workflowLock->withExclusiveKey(
			self::projectMembersLockKey($projectId),
			function () use ($projectId, $fields): array {
				// Authorize BEFORE validating (audit S-4): an unauthorized
				// caller must not learn validation/category-registry
				// outcomes. Mirrors update()'s gate order.
				$this->assertProjectExists($projectId);
				$actor = $this->assertActorMayManage($projectId);
				$values = $this->validateFields($fields, true, null);

				if ($this->templateMapper->countByProject($projectId) >= self::MAX_PER_PROJECT) {
					throw new ValidationException(
						['name' => 'template_limit_reached'],
						'template_limit_reached'
					);
				}
				$this->assertNameAvailable($projectId, $values['name'], null);

				$now = new \DateTime();
				$template = new RequestTemplate();
				$template->setProjectId($projectId);
				$template->setName($values['name']);
				$template->setHint($values['hint']);
				$template->setSubject($values['subject']);
				$template->setBody($values['body']);
				$template->setCategoryKey($values['category_key']);
				$template->setPriority($values['priority']);
				$template->setSortOrder($values['sort_order']);
				$template->setIsActive($values['is_active']);
				$template->setCreatedBy($actor);
				$template->setCreatedAt($now);
				$template->setUpdatedAt($now);

				try {
					$template = $this->templateMapper->insert($template);
				} catch (DbException $e) {
					if ($this->isUniqueViolation($e)) {
						throw new ValidationException(
							['name' => 'template_name_exists'],
							'template_name_exists'
						);
					}
					throw $e;
				}

				return $this->decorate($template);
			},
			'Project request template create'
		);
	}

	/**
	 * Update a template in its own project. A template id from another
	 * project is indistinguishable from a missing one.
	 *
	 * @param array<string,mixed> $fields only present keys are replaced
	 * @return array<string,mixed> decorated row
	 * @throws ValidationException field-map vocabulary
	 * @throws \Exception 'Project not found' | 'Template not found' | 'Access denied'
	 */
	public function update(int $projectId, int $templateId, array $fields): array
	{
		return $this->workflowLock->withExclusiveKey(
			self::projectMembersLockKey($projectId),
			function () use ($projectId, $templateId, $fields): array {
				$this->assertProjectExists($projectId);
				$this->assertActorMayManage($projectId);

				$template = $this->templateMapper->findInProject($projectId, $templateId);
				if ($template === null) {
					throw new \Exception('Template not found');
				}

				$values = $this->validateFields($fields, false, $template);

				// Audit S-9: a payload that resolves to the stored values
				// is a no-op — reject instead of bumping updated_at and
				// emitting a misleading "updated" activity event.
				if ($this->valuesMatchExisting($values, $template)) {
					throw new ValidationException(['_' => 'no_changes'], 'no_changes');
				}

				if (array_key_exists('name', $values)) {
					$this->assertNameAvailable($projectId, $values['name'], (int)$template->getId());
				}

				foreach ($values as $key => $value) {
					match ($key) {
						'name' => $template->setName($value),
						'hint' => $template->setHint($value),
						'subject' => $template->setSubject($value),
						'body' => $template->setBody($value),
						'category_key' => $template->setCategoryKey($value),
						'priority' => $template->setPriority($value),
						'sort_order' => $template->setSortOrder($value),
						'is_active' => $template->setIsActive($value),
						default => null,
					};
				}
				$template->setUpdatedAt(new \DateTime());

				try {
					$template = $this->templateMapper->update($template);
				} catch (DbException $e) {
					if ($this->isUniqueViolation($e)) {
						throw new ValidationException(
							['name' => 'template_name_exists'],
							'template_name_exists'
						);
					}
					throw $e;
				}

				return $this->decorate($template);
			},
			'Project request template update'
		);
	}

	/**
	 * @return string deleted template name (for the audit event; read
	 *         under the lock so a concurrent rename cannot stale it)
	 * @throws \Exception 'Project not found' | 'Template not found' | 'Access denied'
	 */
	public function delete(int $projectId, int $templateId): string
	{
		return $this->workflowLock->withExclusiveKey(
			self::projectMembersLockKey($projectId),
			function () use ($projectId, $templateId): string {
				$this->assertProjectExists($projectId);
				$this->assertActorMayManage($projectId);

				$template = $this->templateMapper->findInProject($projectId, $templateId);
				if ($template === null) {
					throw new \Exception('Template not found');
				}
				$name = (string)$template->getName();
				$this->templateMapper->delete($template);
				return $name;
			},
			'Project request template delete'
		);
	}

	/**
	 * Full rows (incl. inactive) for the admin card.
	 *
	 * @return list<array<string,mixed>>
	 */
	public function listForProjectAdmin(int $projectId): array
	{
		return array_map(
			fn (RequestTemplate $t): array => $this->decorate($t),
			$this->templateMapper->findByProject($projectId)
		);
	}

	/**
	 * Active-only delivery shape shared by the web embed (FM-06) and
	 * the companion endpoint (FM-08) — one read path, two transports.
	 * Bounded at MAX_DELIVERED total; truncation logs a warning
	 * (never logs template content).
	 *
	 * @param int[] $projectIds exactly the projects the actor may submit into
	 * @return array<int, list<array{id:int,name:string,hint:?string,subject:?string,body:?string,category_key:?string,priority:?string}>>
	 */
	public function listForSubmittableProjects(array $projectIds): array
	{
		$ids = array_values(array_unique(array_filter(
			array_map('intval', $projectIds),
			static fn (int $id): bool => $id > 0
		)));
		if ($ids === []) {
			return [];
		}

		// SF-3 lazy fetch: walk projects in input order, fetching only
		// as many rows as the remaining budget allows (+1 breaker row to
		// detect truncation). Never load 51×N rows upfront.
		$byProject = [];
		$kept = 0;
		$bytes = 0;
		$truncated = false;
		foreach ($ids as $pid) {
			if ($kept >= self::MAX_DELIVERED) {
				$truncated = true;
				break;
			}
			$remaining = self::MAX_DELIVERED - $kept;
			$templates = $this->templateMapper->findActiveByProjectLimited($pid, $remaining + 1);
			$limited = [];
			foreach ($templates as $template) {
				$row = [
					'id' => (int)$template->getId(),
					'name' => (string)$template->getName(),
					'hint' => $template->getHint() !== null ? (string)$template->getHint() : null,
					'subject' => $template->getSubject() !== null ? (string)$template->getSubject() : null,
					'body' => $template->getBody() !== null ? (string)$template->getBody() : null,
					'category_key' => $template->getCategoryKey() !== null ? (string)$template->getCategoryKey() : null,
					'priority' => $template->getPriority() !== null ? (string)$template->getPriority() : null,
				];
				$rowBytes = strlen((string)($row['body'] ?? '')) + strlen((string)$row['name'])
					+ strlen((string)($row['hint'] ?? '')) + strlen((string)($row['subject'] ?? ''));
				if ($kept >= self::MAX_DELIVERED
					|| $bytes + $rowBytes > self::MAX_DELIVERED_BYTES) {
					$truncated = true;
					break;
				}
				$limited[] = $row;
				$kept++;
				$bytes += $rowBytes;
			}
			if (count($templates) > count($limited)) {
				$truncated = true;
			}
			if ($limited !== []) {
				$byProject[$pid] = $limited;
			}
		}
		if ($truncated) {
			try {
				$this->logger?->warning('[request-templates] delivery truncated at cap', [
					'cap' => self::MAX_DELIVERED,
					'kept' => $kept,
					'bytes' => $bytes,
					'byte_cap' => self::MAX_DELIVERED_BYTES,
				]);
			} catch (\Throwable $ignored) {
			}
		}

		return $byProject;
	}

	/**
	 * Validate one DB-shaped row for config-transfer import (spec FM-07 /
	 * audit MF-1). Import must grant no invariant bypass: the same field
	 * validators as the online write path run here, plus DB-shape checks
	 * for provenance/timestamps and an optional merge-mode clash check
	 * against already-stored rows on the target project. The transfer
	 * planner enforces the cumulative per-project cap separately.
	 *
	 * @param array<string,mixed> $row
	 * @param int|string|null $targetProjectId mapped target id, or a
	 *        planner placeholder (`new:N`) for a parent inserted by the
	 *        same bundle (no stored rows can exist for those yet)
	 * @return string|null validation/error code, or null when importable
	 */
	public function validateTransferRow(array $row, int|string|null $targetProjectId = null, bool $checkExistingNames = false, array $extraKnownCategoryKeys = [], bool $exactNameIsClash = false): ?string
	{
		// MF-1 (audit): the planner's mapped ids come from raw PDO fetches
		// and arrive string-typed on PostgreSQL ("70"); planned-new parents
		// arrive as 'new:N' placeholders. Normalize digit strings to int so
		// the stored-name clash check below actually runs in production,
		// and treat placeholders as "no stored rows to clash with yet".
		if (is_string($targetProjectId)) {
			$trimmedTarget = trim($targetProjectId);
			$targetProjectId = preg_match('/^\d+$/', $trimmedTarget) === 1 ? (int)$trimmedTarget : null;
		}
		$required = [
			'project_id', 'name', 'hint', 'subject', 'body', 'category_key',
			'priority', 'sort_order', 'is_active', 'created_by',
			'created_at', 'updated_at',
		];
		foreach ($required as $column) {
			if (!array_key_exists($column, $row)) {
				return 'invalid_transfer_row';
			}
		}
		$allowed = array_merge($required, ['id']);
		foreach (array_keys($row) as $column) {
			if (!in_array((string)$column, $allowed, true)) {
				return 'invalid_transfer_row';
			}
		}

		$projectId = $row['project_id'];
		if (!(is_int($projectId) || (is_string($projectId) && preg_match('/^\d+$/', trim($projectId)) === 1)) || (int)$projectId <= 0) {
			return 'invalid_transfer_row';
		}
		if (!in_array($row['is_active'], [0, 1, '0', '1'], true)) {
			return 'invalid_is_active';
		}

		// Stored rows are already in the online write path's normalized
		// form (trimmed single-line fields, null for empty optionals).
		foreach (['name', 'hint', 'subject', 'category_key'] as $field) {
			$value = $row[$field];
			if ($value !== null && (!is_string($value) || trim($value) !== $value)) {
				return 'invalid_characters';
			}
		}
		foreach (['hint', 'subject', 'body', 'category_key', 'priority'] as $field) {
			if ($row[$field] === '') {
				return 'invalid_transfer_row';
			}
		}

		try {
			$this->validateFields($row, true, null, $extraKnownCategoryKeys);
		} catch (ValidationException $e) {
			return $e->getErrorCode();
		}

		$createdBy = $row['created_by'];
		if (!is_string($createdBy) || trim($createdBy) !== $createdBy || $createdBy === ''
			|| $this->strLength($createdBy) > 64 || $this->hasSingleLineControlChars($createdBy)) {
			return 'invalid_created_by';
		}

		$createdAt = $this->parseTransferTimestamp($row['created_at']);
		$updatedAt = $this->parseTransferTimestamp($row['updated_at']);
		if ($createdAt === null || $updatedAt === null || $updatedAt < $createdAt) {
			return 'invalid_timestamp';
		}

		if ($checkExistingNames && is_int($targetProjectId) && $targetProjectId > 0) {
			$key = $this->nameKey((string)$row['name']);
			foreach ($this->templateMapper->findByProject($targetProjectId) as $existing) {
				$sameSpelling = (string)$existing->getName() === (string)$row['name'];
				// Apply-time inserts pass $exactNameIsClash: by then the
				// row was planned as an insert, so ANY stored normalized
				// match (incl. the exact spelling an online create just
				// committed) is a clash. Plan/merge checks keep the
				// exact-match exemption (that row IS the merge target).
				if ((!$sameSpelling || $exactNameIsClash)
					&& $this->nameKey((string)$existing->getName()) === $key) {
					return 'template_name_exists';
				}
			}
		}

		return null;
	}

	/** Normalized uniqueness key shared with the transfer hooks. */
	public function transferNameKey(string $name): string
	{
		return $this->nameKey($name);
	}

	/**
	 * SF-1 apply-time merge-target identity check: under the members
	 * lock (acquired by the transfer engine before apply), the row the
	 * planner targeted for update must still carry the mapped bundle
	 * identity (project_id + exact name). A concurrent rename between
	 * plan and apply would otherwise silently write bundle fields onto
	 * the wrong row (or 0 rows) while the receipt counts "updated".
	 *
	 * @param array<string,mixed> $targetPk pk map from findByNaturalKey
	 * @param array<string,mixed> $row fully-mapped bundle row
	 * @return string|null error code, or null when identity holds
	 */
	public function assertTransferMergeTargetIdentity(array $targetPk, array $row, int|string|null $targetProjectId): ?string
	{
		$targetId = $targetPk['id'] ?? null;
		if (!is_int($targetId) && !(is_string($targetId) && preg_match('/^\d+$/', trim($targetId)) === 1)) {
			return 'invalid_transfer_row';
		}
		$expectedProjectId = is_string($targetProjectId) && preg_match('/^\d+$/', trim($targetProjectId)) === 1
			? (int)trim($targetProjectId)
			: $targetProjectId;
		if (!is_int($expectedProjectId) || $expectedProjectId <= 0) {
			return 'invalid_transfer_row';
		}
		$existing = $this->templateMapper->findInProject($expectedProjectId, (int)$targetId);
		if ($existing === null) {
			// Target deleted (or moved) between plan and apply — abort
			// loudly instead of silently updating 0 rows.
			return 'template_not_found';
		}
		if ((string)$existing->getName() !== (string)($row['name'] ?? '')) {
			// Target renamed between plan and apply — the bundle row
			// would land on the wrong record. Abort the whole apply.
			return 'template_name_exists';
		}
		return null;
	}

	/**
	 * Apply-time transfer backstop (SF2): has the target project reached
	 * the per-project cap in committed DB state right now? The planner
	 * counts at plan time; online writes landing between plan and apply
	 * must not push an insert over the cap.
	 */
	public function transferCapReached(int $projectId): bool
	{
		return $projectId > 0
			&& $this->templateMapper->countByProject($projectId) >= self::MAX_PER_PROJECT;
	}

	/**
	 * Unique-violation detection for the insert/update backstop. The
	 * typed DbException reason is authoritative when the driver reports
	 * one; drivers that report none fall back to SQLSTATE / vendor-code
	 * markers in the message so the 409 mapping does not silently depend
	 * on per-engine reason reporting (audit SF: error mapping).
	 */
	private function isUniqueViolation(DbException $e): bool
	{
		if ($e->getReason() === DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
			return true;
		}
		$message = $e->getMessage();
		foreach (['Duplicate entry', 'unique constraint', '23505', '1062'] as $marker) {
			if (stripos($message, $marker) !== false) {
				return true;
			}
		}
		return false;
	}

	private function parseTransferTimestamp(mixed $value): ?\DateTimeImmutable
	{
		if ($value instanceof \DateTimeInterface) {
			return \DateTimeImmutable::createFromInterface($value);
		}
		if (!is_string($value) || trim($value) !== $value || $value === '') {
			return null;
		}
		$formats = [
			'Y-m-d H:i:s',
			'Y-m-d H:i:s.u',
			\DateTimeInterface::ATOM,
			\DateTimeInterface::W3C,
			'c',
		];
		foreach ($formats as $format) {
			$parsed = \DateTimeImmutable::createFromFormat($format, $value);
			if ($parsed === false) {
				continue;
			}
			$errors = \DateTimeImmutable::getLastErrors();
			if ($errors === false || ((int)($errors['warning_count'] ?? 0) === 0 && (int)($errors['error_count'] ?? 0) === 0)) {
				return $parsed;
			}
		}
		return null;
	}

	// ── validation ───────────────────────────────────────────────────────

	/**
	 * Validate + normalize request fields. On create ($isCreate) every
	 * field resolves to a value (defaults applied); on update only
	 * present keys resolve, absent keys keep the stored value.
	 * `created_by` is never read from $fields.
	 *
	 * @param array<string,mixed> $fields
	 * @return array<string,mixed>
	 * @throws ValidationException
	 */
	private function validateFields(array $fields, bool $isCreate, ?RequestTemplate $existing, array $extraKnownCategoryKeys = []): array
	{
		$errors = [];
		$values = [];

		// An update carrying no recognized field is a client error, not
		// a silent 200 no-op (unknown-keys payloads must not bump
		// updated_at or emit an "updated" activity event).
		if (!$isCreate && array_intersect(
			['name', 'hint', 'subject', 'body', 'category_key', 'priority', 'sort_order', 'is_active'],
			array_keys($fields)
		) === []) {
			$errors['_'] = 'no_changes';
		}

		// name — required, trimmed, single-line
		if ($isCreate || array_key_exists('name', $fields)) {
			$raw = $fields['name'] ?? null;
			$name = is_string($raw) ? trim($raw) : '';
			if ($name === '') {
				$errors['name'] = 'name_required';
			} elseif ($this->hasSingleLineControlChars($name)) {
				$errors['name'] = 'invalid_characters';
			} elseif ($this->strLength($name) > 100) {
				$errors['name'] = 'name_too_long';
			} else {
				$values['name'] = $name;
			}
		}

		// hint / subject — optional single-line
		foreach (['hint', 'subject'] as $field) {
			if ($isCreate || array_key_exists($field, $fields)) {
				$raw = $fields[$field] ?? null;
				if ($raw === null || $raw === '') {
					$values[$field] = null;
				} elseif (!is_string($raw)) {
					$errors[$field] = 'invalid_characters';
				} else {
					$trimmed = trim($raw);
					if ($this->hasSingleLineControlChars($trimmed)) {
						$errors[$field] = 'invalid_characters';
					} elseif ($this->strLength($trimmed) > 255) {
						$errors[$field] = $field . '_too_long';
					} else {
						$values[$field] = $trimmed === '' ? null : $trimmed;
					}
				}
			}
		}

		// body — optional plain text, newlines allowed, NUL rejected
		if ($isCreate || array_key_exists('body', $fields)) {
			$raw = $fields['body'] ?? null;
			if ($raw === null || $raw === '') {
				$values['body'] = null;
			} elseif (!is_string($raw)) {
				$errors['body'] = 'invalid_characters';
			} elseif (str_contains($raw, "\0") || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F-\x9F\x{2028}\x{2029}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{200E}\x{200F}\x{061C}\x{2060}\x{FEFF}]/u', $raw) !== 0) {
				$errors['body'] = 'invalid_characters';
			} elseif (strlen($raw) > self::MAX_BODY_BYTES) {
				$errors['body'] = 'body_too_long';
			} else {
				$values['body'] = $raw;
			}
		}

		// priority — null or exact enum (case-sensitive)
		if ($isCreate || array_key_exists('priority', $fields)) {
			$raw = $fields['priority'] ?? null;
			if ($raw === null || $raw === '') {
				$values['priority'] = null;
			} elseif (!is_string($raw) || !in_array($raw, Ticket::getPriorities(), true)) {
				$errors['priority'] = 'invalid_priority';
			} else {
				$values['priority'] = $raw;
			}
		}

		// category_key — null or a key known to the registry at write time
		// (isValidKey covers listCategories() rows plus builtin fallbacks;
		// a category disabled later fails soft at render, FM-06).
		if ($isCreate || array_key_exists('category_key', $fields)) {
			$raw = $fields['category_key'] ?? null;
			if ($raw === null || $raw === '') {
				$values['category_key'] = null;
			} elseif (!is_string($raw) || !$this->isKnownCategoryKey(trim($raw), $extraKnownCategoryKeys)) {
				$errors['category_key'] = 'invalid_category_key';
			} else {
				$values['category_key'] = trim($raw);
			}
		}

		// sort_order — strict integer coercion (form strings allowed)
		if ($isCreate || array_key_exists('sort_order', $fields)) {
			if (!$isCreate && !array_key_exists('sort_order', $fields)) {
				// unreachable (guarded above), kept for clarity
			} else {
				$parsed = $this->parseSortOrder($fields['sort_order'] ?? ($isCreate ? 0 : null));
				if ($parsed === null) {
					$errors['sort_order'] = 'invalid_sort_order';
				} else {
					$values['sort_order'] = $parsed;
				}
			}
		}

		// is_active — explicit boolean coercion; "false" must not be truthy
		if ($isCreate || array_key_exists('is_active', $fields)) {
			$raw = $fields['is_active'] ?? null;
			if ($raw === null && $isCreate && !array_key_exists('is_active', $fields)) {
				$values['is_active'] = 1;
			} else {
				$parsed = $this->parseIsActive($raw);
				if ($parsed === null) {
					$errors['is_active'] = 'invalid_is_active';
				} else {
					$values['is_active'] = $parsed;
				}
			}
		}

		if ($errors !== []) {
			$firstCode = (string)reset($errors);
			throw new ValidationException($errors, $firstCode);
		}

		return $values;
	}

	private function isKnownCategoryKey(string $key, array $extraKnownCategoryKeys = []): bool
	{
		if ($key === '') {
			return false;
		}
		// Transfer import: keys the bundle itself carries (a category
		// created by this same import is not in the target registry at
		// plan time — SF3). Strict string membership, no shape bypass:
		// the category row itself is validated when its table applies.
		if ($extraKnownCategoryKeys !== [] && in_array($key, $extraKnownCategoryKeys, true)) {
			return true;
		}
		// Spec: key exists in listCategories() at write time. isValidKey()
		// additionally accepts the builtin fallback keys (parity with the
		// write-path resolver) — a category existing but disabled stays
		// acceptable here and fails soft at render time.
		try {
			if ($this->categoryService->isValidKey($key)) {
				return true;
			}
			foreach ($this->categoryService->listCategories() as $cat) {
				if ((string)$cat->getCatKey() === $key) {
					return true;
				}
			}
		} catch (\Throwable $e) {
			try {
				$this->logger?->warning('[request-templates] category lookup failed; rejecting key', [
					'exception_class' => get_class($e),
					'exception_message' => $e->getMessage(),
				]);
			} catch (\Throwable $ignored) {
			}
			return false;
		}
		return false;
	}

	private function parseSortOrder(mixed $raw): ?int
	{
		if (is_int($raw)) {
			$value = $raw;
		} elseif (is_string($raw) && preg_match('/^-?\d+$/', trim($raw)) === 1) {
			// Guard overflow before casting: >10 digits cannot fit the range.
			$digits = ltrim(trim($raw), '-');
			if (strlen($digits) > 9) {
				return null;
			}
			$value = (int)trim($raw);
		} else {
			return null;
		}
		return ($value >= 0 && $value <= self::MAX_SORT_ORDER) ? $value : null;
	}

	private function parseIsActive(mixed $raw): ?int
	{
		if ($raw === true || $raw === 1 || $raw === '1' || $raw === 'true') {
			return 1;
		}
		if ($raw === false || $raw === 0 || $raw === '0' || $raw === 'false') {
			return 0;
		}
		if (is_string($raw)) {
			$lower = strtolower(trim($raw));
			if ($lower === 'true' || $lower === '1') {
				return 1;
			}
			if ($lower === 'false' || $lower === '0') {
				return 0;
			}
		}
		return null;
	}

	private function hasSingleLineControlChars(string $value): bool
	{
		// C0/DEL/C1 controls, line/paragraph separators, bidi
		// overrides, directional marks (LRM/RLM/ALM), word joiner,
		// BOM/ZWNBSP — matched as Unicode codepoints (byte ranges
		// would corrupt multibyte text). ZWJ/ZWNJ stay allowed for
		// legitimate scripts/emoji. preg_match=false (invalid
		// UTF-8) rejects too.
		return preg_match('/[\x00-\x1F\x7F-\x9F\x{2028}\x{2029}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{200E}\x{200F}\x{061C}\x{2060}\x{FEFF}]/u', $value) !== 0;
	}

	private function strLength(string $value): int
	{
		return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
	}

	/** @param array<string,mixed> $values normalized update values */
	private function valuesMatchExisting(array $values, RequestTemplate $template): bool
	{
		foreach ($values as $key => $value) {
			$current = match ($key) {
				'name' => $template->getName() !== null ? (string)$template->getName() : null,
				'hint' => $template->getHint() !== null ? (string)$template->getHint() : null,
				'subject' => $template->getSubject() !== null ? (string)$template->getSubject() : null,
				'body' => $template->getBody() !== null ? (string)$template->getBody() : null,
				'category_key' => $template->getCategoryKey() !== null ? (string)$template->getCategoryKey() : null,
				'priority' => $template->getPriority() !== null ? (string)$template->getPriority() : null,
				'sort_order' => (int)$template->getSortOrder(),
				'is_active' => (int)$template->getIsActive(),
				default => null,
			};
			if ($value !== $current) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Name uniqueness is enforced on a normalized key (trimmed, NFC,
	 * case-folded) under the project-members lock — audit S-2: DB collation
	 * alone lets `Foo`/`foo` and NFC/NFD variants coexist on binary-collation
	 * engines (e.g. PostgreSQL), which reads as picker spoofing. The DB
	 * unique index remains as the race backstop (mapped in create/update).
	 */
	private function assertNameAvailable(int $projectId, string $name, ?int $excludeId): void
	{
		$key = $this->nameKey($name);
		foreach ($this->templateMapper->findByProject($projectId) as $existing) {
			if ($excludeId !== null && (int)$existing->getId() === $excludeId) {
				continue;
			}
			if ($this->nameKey((string)$existing->getName()) === $key) {
				throw new ValidationException(
					['name' => 'template_name_exists'],
					'template_name_exists'
				);
			}
		}
	}

	private function nameKey(string $name): string
	{
		$n = trim($name);
		if (class_exists(\Normalizer::class)) {
			$normalized = \Normalizer::normalize($n, \Normalizer::FORM_C);
			if (is_string($normalized)) {
				$n = $normalized;
			}
		}
		return function_exists('mb_strtolower') ? mb_strtolower($n, 'UTF-8') : strtolower($n);
	}

	// ── gates / decoration ───────────────────────────────────────────────

	private function assertProjectExists(int $projectId): void
	{
		if ($this->projectService->getProject($projectId) === null) {
			throw new \Exception('Project not found');
		}
	}

	/**
	 * @return string actor uid
	 */
	private function assertActorMayManage(int $projectId): string
	{
		$actor = $this->userSession->getUser();
		if ($actor === null) {
			throw new \Exception('User not authenticated');
		}
		if ($this->permissionService->isGuest()) {
			throw new \Exception('Access denied');
		}
		if (!$this->permissionService->canManageProjectMembers($projectId)) {
			throw new \Exception('Access denied');
		}
		return (string)$actor->getUID();
	}

	/**
	 * @return array<string,mixed>
	 */
	private function decorate(RequestTemplate $template): array
	{
		$createdAt = $template->getCreatedAt();
		$updatedAt = $template->getUpdatedAt();
		return [
			'id' => (int)$template->getId(),
			'project_id' => (int)$template->getProjectId(),
			'name' => (string)$template->getName(),
			'hint' => $template->getHint() !== null ? (string)$template->getHint() : null,
			'subject' => $template->getSubject() !== null ? (string)$template->getSubject() : null,
			'body' => $template->getBody() !== null ? (string)$template->getBody() : null,
			'category_key' => $template->getCategoryKey() !== null ? (string)$template->getCategoryKey() : null,
			'priority' => $template->getPriority() !== null ? (string)$template->getPriority() : null,
			'sort_order' => (int)$template->getSortOrder(),
			'is_active' => (int)$template->getIsActive() === 1,
			'created_by' => (string)$template->getCreatedBy(),
			'created_at' => $createdAt instanceof \DateTimeInterface ? $createdAt->format(\DateTimeInterface::ATOM) : null,
			'updated_at' => $updatedAt instanceof \DateTimeInterface ? $updatedAt->format(\DateTimeInterface::ATOM) : null,
		];
	}

	public static function projectMembersLockKey(int $projectId): string
	{
		return 'ticketcheck_proj_members_' . $projectId;
	}
}
