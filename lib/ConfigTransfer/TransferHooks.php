<?php

declare(strict_types=1);

/**
 * TicketCheck wiring for the shared transfer engine. Access door lives in
 * app-local appconfig — there is no platform restriction mirror, so the
 * app has no mirrored keys (the door fails closed on empty scopes, hence
 * no cross-key invariant needs an atomic writer either).
 *
 *  - requireTransferAdmin gates on the app's real door-admin role
 *    (PermissionService::isAppAdmin — NC system admins, helpdesk_admins
 *    group members and configured app-admin uids).
 *  - validateValue/normalizeValue run the SAME rules the settings write
 *    paths apply (SettingsController::normalizeYesNo, GuestAuthConfig
 *    enums + clamps, SlaPolicyService formats, the cat_key slug, CSV
 *    group lists — import grants no bypass, NN-08).
 *  - validateTableRow() applies the request-template service's own
 *    validators to hd_req_templates rows (import grants no bypass).
 *  - securityRelevantKeys/settingsSectionForKey delegate to the manifest
 *    so the wire contract stays the single source of truth.
 *  - createSafetySnapshot delegates to UpgradeBackupService (FS-2).
 *  - auditEvent writes to the app log — TicketCheck has no admin audit
 *    table (helpdesk_guest_audit covers the guest subsystem only).
 */

namespace OCA\Ticketcheck\ConfigTransfer;

use OCA\Ticketcheck\Exception\PermissionDeniedException;
use OCA\Ticketcheck\Service\EmailHeaderSanitizer;
use OCA\Ticketcheck\Service\PermissionService;
use OCA\Ticketcheck\Service\RequestTemplateService;
use OCA\Ticketcheck\Service\SlaPolicyService;
use OCA\Ticketcheck\Service\TicketWorkflowLock;
use OCA\Ticketcheck\Service\UpgradeBackupService;
use Psr\Log\LoggerInterface;

final class TransferHooks implements ConfigTransferHooks
{
	/** 'yes'/'no' booleans — SettingsController::normalizeYesNo storage form. */
	private const YESNO_KEYS = [
		'app_access_helpdesk_admins',
		'app_access_helpdesk_agents',
		'app_access_helpdesk_customers',
		'app_access_helpdesk_requesters',
		'app_access_requester_all_users',
		'app_access_requester_project_access',
		'app_access_requester_require_project',
		'kb_enabled',
		'kb_portal_enabled',
		'kb_feedback_enabled',
		'kb_comments_enabled',
		'email_notifications_enabled',
		'daily_digest_enabled',
		'weekly_digest_enabled',
		'ticket_assignment_email_enabled',
		'new_ticket_in_project_email_enabled',
		'customer_reply_email_enabled',
		'project_member_added_email_enabled',
		'guest_ticket_created_email_enabled',
		'guest_ticket_updated_email_enabled',
		'guest_ticket_status_changed_email_enabled',
		'guest_ticket_comment_email_enabled',
		'external_customer_mail_enabled',
		'email_attachments_enabled',
		'sla_business_hours_enabled',
		'inbound_imap_process_backlog',
		'inbound_imap_require_reply_token',
		'inbound_imap_static_reply_to',
		'inbound_imap_dsgvo_ack',
	];

	/** '1'/'0' booleans — the write path stores digits, not yes/no. */
	private const FLAG_KEYS = [
		'access_restriction_enabled',
		'companion_push_enabled',
	];

	/** JSON list-of-strings storage (uid/gid lists). */
	private const ID_LIST_KEYS = [
		'access_allowed_user_ids',
		'app_admin_user_ids',
		'app_access_requester_groups',
		'guest_nc_fallback',
	];

	private const CATEGORY_KEY_PATTERN = '/^[a-z0-9]([a-z0-9-]{0,30}[a-z0-9])?$/';
	private const TIME_PATTERN = '/^([01]\d|2[0-3]):[0-5]\d$/';
	private const DATE_PATTERN = '/^(\d{4})-(\d{2})-(\d{2})$/';
	private const LOCALE_PATTERN = '/^[a-zA-Z]{2,3}([_-][a-zA-Z0-9]{2,8})*$/';
	private const MAX_VALUE_LENGTH = 65536;
	private const MAX_HOLIDAYS = 366;

	/** @var array<string,true> normalized template names seen in the current plan */
	private array $seenTransferTemplateNames = [];

	public function __construct(
		private readonly PermissionService $permissions,
		private readonly TransferManifest $manifest,
		private readonly UpgradeBackupService $backups,
		private readonly EmailHeaderSanitizer $headerSanitizer,
		private readonly LoggerInterface $logger,
		private readonly ?RequestTemplateService $requestTemplates = null,
		private readonly ?TicketWorkflowLock $workflowLock = null,
	) {
	}

	public function requireTransferAdmin(string $uid): void
	{
		if ($uid === '' || !$this->permissions->isAppAdmin($uid)) {
			throw new PermissionDeniedException();
		}
	}

	public function validateValue(string $key, string $value): ?string
	{
		try {
			$this->normalize($key, $value);
			return null;
		} catch (\InvalidArgumentException $e) {
			return $e->getMessage() !== '' ? $e->getMessage() : 'INVALID_VALUE';
		} catch (\JsonException) {
			return 'INVALID_JSON';
		} catch (\Throwable) {
			return 'INVALID_VALUE';
		}
	}

	public function normalizeValue(string $key, string $value): string
	{
		try {
			return $this->normalize($key, $value);
		} catch (\Throwable) {
			return $value; // validateValue already rejected bad input
		}
	}

	/**
	 * Optional engine seam: called at the start of every buildPlan() so
	 * per-plan duplicate tracking cannot leak into a later dry-run/apply
	 * in the same process.
	 */
	public function resetTableRowValidation(): void
	{
		$this->seenTransferTemplateNames = [];
	}

	/**
	 * Semantic row validation for manifest rows with a `row_validator`.
	 * Returns an error code (reported + skipped by the planner) or null.
	 * Fails closed when no validator service is wired.
	 *
	 * @param array<string,mixed> $row DB-shaped source row
	 * @param array<string,mixed> $context planner context (lookup/mode/actor)
	 */
	public function validateTableRow(string $table, string $validator, array $row, array $context = []): ?string
	{
		if ($table !== 'hd_req_templates' || $validator !== 'request_templates') {
			return 'unknown_validator';
		}
		if ($this->requestTemplates === null) {
			return 'validator_unavailable';
		}

		$lookup = is_array($context['lookup'] ?? null) ? $context['lookup'] : [];
		$targetProjectId = $lookup['project_id'] ?? $row['project_id'] ?? null;
		$mode = (string)($context['mode'] ?? TransferService::MODE_MERGE);
		$phase = (string)($context['phase'] ?? 'plan');
		$isInsert = ($context['targetId'] ?? null) === null;
		$bundleTables = is_array($context['bundleTables'] ?? null) ? $context['bundleTables'] : [];
		$error = $this->requestTemplates->validateTransferRow(
			$row,
			is_int($targetProjectId) || is_string($targetProjectId) ? $targetProjectId : null,
			$mode === TransferService::MODE_MERGE,
			$this->bundleCategoryKeys($bundleTables),
			$phase === 'apply' && $isInsert,
		);
		if ($error !== null) {
			return $error;
		}

		// Apply-time backstop (SF2): the planner counted the cap at plan
		// time — recount committed state now (the members lock acquired
		// via acquireTableApplyLocks keeps online writers out of this
		// window, and this validation runs inside the apply transaction).
		if ($phase === 'apply' && $isInsert) {
			$targetInt = is_string($targetProjectId) && preg_match('/^\d+$/', trim($targetProjectId)) === 1
				? (int)trim($targetProjectId)
				: $targetProjectId;
			if (is_int($targetInt) && $this->requestTemplates->transferCapReached($targetInt)) {
				return 'template_limit_reached';
			}
		}

		// SF-1: apply-phase merge-update target identity. The planner
		// targeted a specific row by natural key at plan time; a rename
		// or delete between plan and apply must abort, not silently
		// write onto the wrong row (or 0 rows). Runs under the members
		// lock the engine acquired for this table.
		if ($phase === 'apply' && !$isInsert) {
			$targetId = $context['targetId'] ?? null;
			if (is_array($targetId)) {
				$identityError = $this->requestTemplates->assertTransferMergeTargetIdentity(
					$targetId,
					$row,
					$targetProjectId,
				);
				if ($identityError !== null) {
					return $identityError;
				}
			}
		}

		// Bundle-internal duplicate tracking is a PLAN-phase guard; at
		// apply the same row would false-positive against its own plan
		// entry. Apply-phase clashes are covered by the DB checks above.
		if ($phase === 'apply') {
			return null;
		}
		$group = is_int($targetProjectId) || is_string($targetProjectId) ? (string)$targetProjectId : 'invalid';
		$key = $group . '|' . $this->requestTemplates->transferNameKey((string)$row['name']);
		if (isset($this->seenTransferTemplateNames[$key])) {
			return 'template_name_exists';
		}
		$this->seenTransferTemplateNames[$key] = true;
		return null;
	}

	/**
	 * Category keys carried by this bundle's own
	 * `helpdesk_ticket_categories` rows (SF3): a fresh-instance import
	 * creates the category and a template referencing it in the same
	 * bundle, but at plan time the target registry does not know the
	 * key yet. The category rows themselves are validated when their
	 * table applies; accepting the key here grants no shape bypass.
	 *
	 * SF-5: keys are shape-validated (slug pattern, ≤100 chars matching
	 * the `category_key` VARCHAR(100) column) so a malformed bundle row
	 * cannot smuggle an oversize/invalid key past template validation
	 * only to fail loudly at insert or dangle.
	 *
	 * @param array<string,mixed> $bundleTables
	 * @return list<string>
	 */
	private function bundleCategoryKeys(array $bundleTables): array
	{
		$categories = $bundleTables['helpdesk_ticket_categories'] ?? null;
		$rows = is_array($categories) ? ($categories['rows'] ?? null) : null;
		if (!is_array($rows)) {
			return [];
		}
		$keys = [];
		foreach ($rows as $row) {
			if (!is_array($row) || !isset($row['cat_key']) || !is_string($row['cat_key'])) {
				continue;
			}
			$key = $row['cat_key'];
			// Shape bound mirroring category validation: non-empty slug,
			// ≤100 chars (column width). Overlong/invalid keys are simply
			// not "known" — a template referencing one fails validation
			// at plan time instead of aborting at insert.
			if ($key === '' || strlen($key) > 100) {
				continue;
			}
			if (preg_match('/^[a-z0-9]([a-z0-9-]{0,98}[a-z0-9])?$/', $key) !== 1) {
				continue;
			}
			$keys[] = $key;
		}
		return $keys;
	}

	/**
	 * Engine hook (duck-typed, called by TransferService::applyTablePlan):
	 * hold the same project-members locks the online template write path
	 * uses for the whole hd_req_templates apply window, so a concurrent
	 * online create cannot slip between cap counting and our inserts
	 * (SF2). Parent id maps are resolved by apply time, so target
	 * project ids are known here. Returns the release callable, or null
	 * when this table needs no app locks / no lock service is wired.
	 *
	 * @param list<array<string,mixed>> $rows planned row outcomes
	 * @param array<string,array<int|string,int|string>> $idMaps sourceId => targetId per table
	 */
	public function acquireTableApplyLocks(string $table, array $rows, array $idMaps, string $mode): ?callable
	{
		if ($table !== 'hd_req_templates' || $this->workflowLock === null) {
			return null;
		}
		$projectIds = [];
		foreach ($rows as $rowPlan) {
			if (($rowPlan['action'] ?? 'skip') === 'skip') {
				continue;
			}
			$sourceProjectId = $rowPlan['row']['project_id'] ?? null;
			$mapped = $sourceProjectId !== null ? ($idMaps['helpdesk_projects'][$sourceProjectId] ?? null) : null;
			if ($mapped === null && isset($rowPlan['targetId']['project_id'])) {
				$mapped = $rowPlan['targetId']['project_id'];
			}
			$id = is_int($mapped) ? $mapped : (is_string($mapped) && preg_match('/^\d+$/', trim($mapped)) === 1 ? (int)trim($mapped) : 0);
			if ($id > 0) {
				$projectIds[$id] = $id;
			}
		}
		if ($projectIds === []) {
			return null;
		}
		$projectIds = array_values($projectIds);
		sort($projectIds, SORT_NUMERIC);
		$keys = array_map(static fn (int $id): string => RequestTemplateService::projectMembersLockKey($id), $projectIds);
		$this->workflowLock->acquireExclusiveKeys($keys, 'config transfer apply');
		return function () use ($keys): void {
			$this->workflowLock->releaseExclusiveKeys($keys);
		};
	}

	private function normalize(string $key, string $value): string
	{
		return match (true) {
			in_array($key, self::YESNO_KEYS, true) => $this->normalizeYesNo($value),
			in_array($key, self::FLAG_KEYS, true) => $this->normalizeFlag($value),
			in_array($key, self::ID_LIST_KEYS, true) => $this->normalizeIdList($value),
			$key === 'app_access_extra_groups' => $this->normalizeGroupCsv($value),
			$key === 'guest_provisioning' => in_array($value, ['nc_account', 'identity'], true)
				? $value
				: throw new \InvalidArgumentException('INVALID_PROVISIONING_MODE'),
			$key === 'nc_guest_portal_login' => in_array($value, ['allowed', 'refused'], true)
				? $value
				: throw new \InvalidArgumentException('INVALID_PORTAL_LOGIN_FLAG'),
			$key === 'inbound_imap_unknown_sender_policy' => strtolower(trim($value)) === 'ignore' ? 'ignore' : 'create',
			$key === 'inbound_imap_verify_policy' => strtolower(trim($value)) === 'review' ? 'review' : 'mark',
			$key === 'guest_otp_ttl_min' => $this->normalizeRangedInt($value, 5, 30),
			$key === 'guest_portal_sess_days' => $this->normalizeRangedInt($value, 1, 365),
			$key === 'max_attachment_size' => $this->normalizeRangedInt($value, 1, PHP_INT_MAX),
			$key === 'email_attachments_max_total_bytes' => $this->normalizeRangedInt($value, 0, 26214400),
			$key === 'comment_edit_window_minutes' => $this->normalizeRangedInt($value, 0, 100000),
			$key === 'sla_alert_cooldown_hours' => $this->normalizeRangedInt($value, 1, PHP_INT_MAX),
			$key === 'email_from_name' => $this->headerSanitizer->sanitizeWithDefault($value, 'Helpdesk'),
			$key === 'default_category' => preg_match(self::CATEGORY_KEY_PATTERN, $value) === 1
				? $value
				: throw new \InvalidArgumentException('INVALID_CATEGORY_KEY'),
			$key === 'default_locale' => $value === '' || preg_match(self::LOCALE_PATTERN, $value) === 1
				? $value
				: throw new \InvalidArgumentException('INVALID_LOCALE'),
			$key === 'sla_targets' => $this->normalizeSlaTargets($value),
			$key === 'sla_timezone' => $value === '' || in_array($value, \DateTimeZone::listIdentifiers(), true)
				? $value
				: throw new \InvalidArgumentException('INVALID_TIMEZONE'),
			$key === 'sla_business_days' => $this->normalizeSlaDays($value),
			$key === 'sla_business_start', $key === 'sla_business_end' => preg_match(self::TIME_PATTERN, $value) === 1
				? $value
				: throw new \InvalidArgumentException('INVALID_TIME'),
			$key === 'sla_holidays' => $this->normalizeSlaHolidays($value),
			default => strlen($value) <= self::MAX_VALUE_LENGTH
				? $value
				: throw new \InvalidArgumentException('TOO_LONG'),
		};
	}

	/**
	 * SettingsController::normalizeYesNo — 'yes','1','true','on' (ci) → 'yes',
	 * everything else → 'no'. The app's own write path coerces, never rejects.
	 */
	private function normalizeYesNo(string $value): string
	{
		return in_array(strtolower(trim($value)), ['yes', '1', 'true', 'on'], true) ? 'yes' : 'no';
	}

	/** Same truthiness rule, digit storage form. */
	private function normalizeFlag(string $value): string
	{
		return in_array(strtolower(trim($value)), ['yes', '1', 'true', 'on'], true) ? '1' : '0';
	}

	/** JSON list of non-empty strings, deduped — the uid/gid allowlist form. */
	private function normalizeIdList(string $value): string
	{
		$list = json_decode($value, true, 8, JSON_THROW_ON_ERROR);
		if (!is_array($list) || !array_is_list($list)) {
			throw new \InvalidArgumentException('INVALID_ID_LIST');
		}
		$clean = [];
		foreach ($list as $id) {
			if ((is_string($id) || is_int($id)) && trim((string)$id) !== '') {
				$clean[] = trim((string)$id);
			}
		}
		return json_encode(array_values(array_unique($clean)), JSON_THROW_ON_ERROR);
	}

	/** CSV gid list — SettingsController::parseGroupList storage form. */
	private function normalizeGroupCsv(string $value): string
	{
		$groups = [];
		foreach (explode(',', $value) as $gid) {
			$gid = trim($gid);
			if ($gid !== '' && !in_array($gid, $groups, true)) {
				$groups[] = $gid;
			}
		}
		return implode(',', $groups);
	}

	private function normalizeRangedInt(string $value, int $min, int $max): string
	{
		if (preg_match('/^-?\d+$/', trim($value)) !== 1) {
			throw new \InvalidArgumentException('INVALID_INT');
		}
		return (string)max($min, min($max, (int)trim($value)));
	}

	/**
	 * SlaPolicyService::save storage form — canonical JSON keyed by priority,
	 * {response,resolution} hours in 1..MAX_HOURS. Unknown priorities are
	 * dropped (they cannot be addressed by the UI either); every declared
	 * priority must be present and complete, like the settings form.
	 */
	private function normalizeSlaTargets(string $value): string
	{
		$decoded = json_decode($value, true, 16, JSON_THROW_ON_ERROR);
		if (!is_array($decoded)) {
			throw new \InvalidArgumentException('INVALID_SLA_TARGETS');
		}
		$clean = [];
		foreach (SlaPolicyService::PRIORITIES as $priority) {
			$row = $decoded[$priority] ?? null;
			$response = is_array($row) ? $this->slaHours($row['response'] ?? null) : null;
			$resolution = is_array($row) ? $this->slaHours($row['resolution'] ?? null) : null;
			if ($response === null || $resolution === null) {
				throw new \InvalidArgumentException('INVALID_SLA_TARGETS');
			}
			if ($response > $resolution) {
				throw new \InvalidArgumentException('SLA_RESPONSE_AFTER_RESOLUTION');
			}
			$clean[$priority] = ['response' => $response, 'resolution' => $resolution];
		}
		return json_encode($clean, JSON_THROW_ON_ERROR);
	}

	private function slaHours(mixed $value): ?int
	{
		$hours = is_int($value)
			? $value
			: (is_string($value) && preg_match('/^\s*\d+\s*$/', $value) === 1 ? (int)trim($value) : null);
		return $hours !== null && $hours >= 1 && $hours <= SlaPolicyService::MAX_HOURS ? $hours : null;
	}

	/** CSV ISO weekdays 1–7, deduped + sorted — SlaPolicyService storage form. */
	private function normalizeSlaDays(string $value): string
	{
		$days = [];
		foreach (explode(',', $value) as $part) {
			$part = trim($part);
			if ($part !== '' && ctype_digit($part) && (int)$part >= 1 && (int)$part <= 7) {
				$days[] = (int)$part;
			}
		}
		$days = array_values(array_unique($days));
		sort($days);
		return implode(',', $days);
	}

	/**
	 * Newline-separated Y-m-d list — SlaPolicyService::save accepts
	 * whitespace/comma-separated input and stores one date per line,
	 * deduped and sorted.
	 */
	private function normalizeSlaHolidays(string $value): string
	{
		$dates = [];
		foreach (preg_split('/[\s,]+/', $value) ?: [] as $date) {
			if ($date === '') {
				continue;
			}
			if (preg_match(self::DATE_PATTERN, $date, $m) !== 1
				|| !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
				throw new \InvalidArgumentException('INVALID_HOLIDAY_DATE');
			}
			$dates[] = $date;
		}
		$dates = array_values(array_unique($dates));
		sort($dates);
		if (count($dates) > self::MAX_HOLIDAYS) {
			throw new \InvalidArgumentException('TOO_MANY_HOLIDAYS');
		}
		return implode("\n", $dates);
	}

	public function validateMirrored(array $keyValues): ?string
	{
		return $keyValues === [] ? null : 'NO_MIRRORED_KEYS';
	}

	public function writeMirrored(array $keyValues): void
	{
		if ($keyValues !== []) {
			throw new \InvalidArgumentException('NO_MIRRORED_KEYS');
		}
	}

	public function securityRelevantKeys(): array
	{
		$out = [];
		foreach ($this->manifest->keys() as $key => $spec) {
			if (($spec['security'] ?? false) === true) {
				$out[] = (string)$key;
			}
		}
		return $out;
	}

	public function createSafetySnapshot(string $reason): ?string
	{
		try {
			$result = $this->backups->createSnapshot($reason);
			return (string)($result['id'] ?? '');
		} catch (\Throwable) {
			// No data to back up yet (fresh instance) — not an error, but no
			// snapshot id either; the apply must not be silently unprotected
			// when tables DO exist, so rethrow real failures on non-empty DBs.
			if ($this->backups->hasDataToBackup()) {
				throw new \RuntimeException('TRANSFER_SNAPSHOT_FAILED');
			}
			return null;
		}
	}

	public function settingsSectionForKey(string $key): ?string
	{
		$section = ($this->manifest->keySpec($key) ?? [])['section'] ?? null;
		return is_string($section) && $section !== '' ? $section : null;
	}

	public function auditEvent(string $action, string $actor, array $details): void
	{
		try {
			$this->logger->info('ticketcheck: config transfer ' . $action, [
				'app' => 'ticketcheck',
				'actor' => $actor === '' ? 'cli' : $actor,
				'details' => $details,
			]);
		} catch (\Throwable) {
			// audit must never fail the transfer itself
		}
	}
}
