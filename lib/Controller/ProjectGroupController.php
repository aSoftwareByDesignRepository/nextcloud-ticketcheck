<?php

declare(strict_types=1);

/**
 * Project group-link API (spec: project-group-membership-2026-11-29 §9.2).
 *
 * All endpoints are additive. Gate failures collapse to a uniform 404
 * (NN-05 / TH-01): "project does not exist" and "you may not see it"
 * are byte-identical — no existence oracles. The same shape carries
 * `group_not_found` once the caller has passed the gate.
 *
 * @copyright Copyright (c) 2026, Lara Raffel, Alexander Mäule and Hauke Klünder
 * @license AGPL-3.0-or-later
 */

namespace OCA\Ticketcheck\Controller;

use OCA\Ticketcheck\Service\ActivityEventService;
use OCA\Ticketcheck\Service\PermissionService;
use OCA\Ticketcheck\Service\ProjectGroupService;
use OCA\Ticketcheck\Service\ProjectService;
use OCA\Ticketcheck\Service\TicketWorkflowLock;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;
use OCP\L10N\IFactory;
use Psr\Log\LoggerInterface;

class ProjectGroupController extends Controller
{
	public function __construct(
		string $appName,
		IRequest $request,
		private ProjectGroupService $projectGroupService,
		private ProjectService $projectService,
		private PermissionService $permissionService,
		private ActivityEventService $activityEventService,
		private IFactory $l10nFactory,
		private LoggerInterface $logger,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * GET /api/projects/{projectId}/groups — decorated link rows.
	 */
	#[NoAdminRequired]
	public function listGroups(int $projectId): DataResponse
	{
		if (($resp = $this->denyUnlessCanRead($projectId)) !== null) {
			return $resp;
		}
		return new DataResponse([
			'success' => true,
			'groups' => $this->projectGroupService->getProjectGroupLinks($projectId),
		]);
	}

	/**
	 * GET /api/projects/{projectId}/groups/search?q= — linkable groups.
	 */
	#[NoAdminRequired]
	public function searchGroups(int $projectId): DataResponse
	{
		if (($resp = $this->denyUnlessCanManage($projectId)) !== null) {
			return $resp;
		}
		$query = (string)$this->request->getParam('q', '');
		return new DataResponse([
			'success' => true,
			'groups' => $this->projectGroupService->searchGroups($query),
		]);
	}

	/**
	 * POST /api/projects/{projectId}/groups — idempotent link upsert.
	 */
	#[NoAdminRequired]
	public function linkGroup(int $projectId): DataResponse
	{
		if (($resp = $this->denyUnlessCanManage($projectId)) !== null) {
			return $resp;
		}

		$payload = $this->readJsonPayload();
		$groupId = $payload['group_id'] ?? $this->request->getParam('group_id');
		$role = $payload['role'] ?? $this->request->getParam('role', 'Support User');

		if (!is_string($groupId) || trim($groupId) === '') {
			return $this->errorResponse('invalid_group_id', 422, ['group_id' => $this->l()->t('invalid_group_id')]);
		}
		$role = is_string($role) && trim($role) !== '' ? $role : 'Support User';

		try {
			$link = $this->projectGroupService->linkGroup($projectId, trim($groupId), $role);
			$this->emitLinkEvent($projectId, 'project_group_linked', [
				'group_id' => $link['group_id'],
				'role' => $link['role'],
			]);
			return new DataResponse(['success' => true, 'link' => $link]);
		} catch (\Throwable $e) {
			return $this->mapServiceError($e);
		}
	}

	/**
	 * PUT /api/projects/{projectId}/groups/{groupId} — role change.
	 */
	#[NoAdminRequired]
	public function updateGroupRole(int $projectId, string $groupId): DataResponse
	{
		if (($resp = $this->denyUnlessCanManage($projectId)) !== null) {
			return $resp;
		}

		$payload = $this->readJsonPayload();
		$role = $payload['role'] ?? $this->request->getParam('role');

		try {
			$link = $this->projectGroupService->updateLinkRole(
				$projectId,
				$this->decodeGroupId($groupId),
				is_string($role) ? $role : ''
			);
			$this->emitLinkEvent($projectId, 'project_group_role_changed', [
				'group_id' => $link['group_id'],
				'role' => $link['role'],
			]);
			return new DataResponse(['success' => true, 'link' => $link]);
		} catch (\Throwable $e) {
			return $this->mapServiceError($e);
		}
	}

	/**
	 * DELETE /api/projects/{projectId}/groups/{groupId} — unlink.
	 */
	#[NoAdminRequired]
	public function unlinkGroup(int $projectId, string $groupId): DataResponse
	{
		if (($resp = $this->denyUnlessCanManage($projectId)) !== null) {
			return $resp;
		}

		try {
			$this->projectGroupService->unlinkGroup($projectId, $this->decodeGroupId($groupId));
			$this->emitLinkEvent($projectId, 'project_group_unlinked', [
				'group_id' => $this->decodeGroupId($groupId),
			]);
			return new DataResponse(['success' => true]);
		} catch (\Throwable $e) {
			return $this->mapServiceError($e);
		}
	}

	/**
	 * GET /api/projects/{projectId}/members/effective — expanded roster
	 * with provenance (direct ∪ group legs, capped, customers excluded).
	 */
	#[NoAdminRequired]
	public function getEffectiveMembers(int $projectId): DataResponse
	{
		if (($resp = $this->denyUnlessCanRead($projectId)) !== null) {
			return $resp;
		}
		return new DataResponse([
			'success' => true,
			'members' => $this->projectGroupService->getEffectiveMembers($projectId),
		]);
	}

	// ── gates & helpers ───────────────────────────────────────────────────

	/**
	 * Reads match GET /members gating (spec §9.2): guests denied, then
	 * canAccessProject — collapsed into one uniform 404.
	 */
	private function denyUnlessCanRead(int $projectId): ?DataResponse
	{
		if ($this->permissionService->isGuest()
			|| !$this->permissionService->canAccessProject($projectId)
			|| $this->projectService->getProject($projectId) === null) {
			return $this->uniformNotFound();
		}
		return null;
	}

	private function denyUnlessCanManage(int $projectId): ?DataResponse
	{
		if ($this->permissionService->isGuest()
			|| !$this->permissionService->canManageProjectMembers($projectId)
			|| $this->projectService->getProject($projectId) === null) {
			return $this->uniformNotFound();
		}
		return null;
	}

	/**
	 * One body for every "cannot see/touch this" outcome (TH-02).
	 */
	private function uniformNotFound(): DataResponse
	{
		return new DataResponse([
			'success' => false,
			'error_code' => 'project_not_found',
			'error' => $this->l()->t('project_not_found'),
		], 404);
	}

	/**
	 * Map service exception text to the stable error-code vocabulary
	 * (spec §9.3) with a fields map for the field-errors pack.
	 */
	private function mapServiceError(\Throwable $e): DataResponse
	{
		$message = strtolower(trim($e->getMessage()));
		$l = $this->l();

		return match (true) {
			str_contains($message, 'invalid role') =>
				$this->errorResponse('invalid_role', 422, ['role' => $l->t('invalid_member_role')]),
			str_contains($message, 'invalid group id') =>
				$this->errorResponse('invalid_group_id', 422, ['group_id' => $l->t('invalid_group_id')]),
			str_contains($message, 'reserved') =>
				$this->errorResponse('group_reserved', 422, ['group_id' => $l->t('group_reserved')]),
			str_contains($message, 'group link limit') =>
				$this->errorResponse('group_limit_reached', 422, ['group_id' => $l->t('group_limit_reached')]),
			str_contains($message, 'group not found'), str_contains($message, 'group link not found') =>
				$this->errorResponse('group_not_found', 404),
			str_contains($message, 'project not found') =>
				$this->errorResponse('project_not_found', 404),
			str_contains($message, 'access denied'),
			str_contains($message, 'cannot change a group link'),
			str_contains($message, 'only project or app administrators'),
			str_contains($message, 'user not authenticated') =>
				$this->errorResponse('access_denied', 403),
			TicketWorkflowLock::isContention($e) =>
				$this->errorResponse('save_in_progress', 409),
			default => $this->errorResponse('an_error_occurred', 400),
		};
	}

	/**
	 * @param array<string, string>|null $fields
	 */
	private function errorResponse(string $code, int $status, ?array $fields = null): DataResponse
	{
		$body = [
			'success' => false,
			'error_code' => $code,
			'error' => $this->l()->t($code),
		];
		if ($fields !== null) {
			$body['fields'] = $fields;
		}
		return new DataResponse($body, $status);
	}

	/**
	 * NC's dispatcher already decodes route params — decoding again would
	 * corrupt gids containing a literal '%' (double-decode). Pass through.
	 */
	private function decodeGroupId(string $groupId): string
	{
		return $groupId;
	}

	/**
	 * Audit event for link mutations; never fails the request.
	 *
	 * @param array<string, string> $extra
	 */
	private function emitLinkEvent(int $projectId, string $subject, array $extra): void
	{
		try {
			$actor = $this->permissionService->getCurrentUserId() ?? '';
			$project = $this->projectService->getProject($projectId);
			$projectName = is_array($project) ? (string)($project['name'] ?? '') : '';
			$this->activityEventService->logProjectGroupEvent(
				$actor,
				$projectId,
				$projectName,
				$subject,
				$extra
			);
		} catch (\Throwable $e) {
			$this->logWarning('Failed to emit project group activity', $e);
		}
	}

	/**
	 * @return array<string, mixed>
	 */
	private function readJsonPayload(): array
	{
		$raw = file_get_contents('php://input');
		if ($raw === false || $raw === '' || strlen($raw) > 8192) {
			return [];
		}
		$decoded = json_decode($raw, true);
		return is_array($decoded) ? $decoded : [];
	}

	private function l(): \OCP\IL10N
	{
		return $this->l10nFactory->get('ticketcheck');
	}

	private function logWarning(string $message, \Throwable $e): void
	{
		try {
			$this->logger->warning('[project-groups] ' . $message, ['exception' => $e]);
		} catch (\Throwable $ignored) {
		}
	}
}
