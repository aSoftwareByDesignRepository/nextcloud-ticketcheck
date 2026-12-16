<?php

declare(strict_types=1);

/**
 * Per-project requester-intake API (spec: requester-intake-2026-12-09 FM-04).
 *
 * All endpoints are additive. Gate failures collapse to the same uniform
 * 404 body as ProjectGroupController (TH-02/NN-04): "project does not
 * exist" and "you may not see it" are byte-identical — no existence
 * oracle. Service validation maps to the stable error vocabulary.
 *
 * @copyright Copyright (c) 2026, Lara Raffel, Alexander Mäule and Hauke Klünder
 * @license AGPL-3.0-or-later
 */

namespace OCA\Ticketcheck\Controller;

use OCA\Ticketcheck\Service\ActivityEventService;
use OCA\Ticketcheck\Service\PermissionService;
use OCA\Ticketcheck\Service\ProjectRequesterIntakeService;
use OCA\Ticketcheck\Service\ProjectService;
use OCA\Ticketcheck\Service\TicketWorkflowLock;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;
use OCP\L10N\IFactory;
use Psr\Log\LoggerInterface;

class ProjectRequesterIntakeController extends Controller
{
	public function __construct(
		string $appName,
		IRequest $request,
		private ProjectRequesterIntakeService $intakeService,
		private ProjectService $projectService,
		private PermissionService $permissionService,
		private ActivityEventService $activityEventService,
		private IFactory $l10nFactory,
		private LoggerInterface $logger,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * GET /api/projects/{projectId}/intake — current mode + links.
	 */
	#[NoAdminRequired]
	public function getIntake(int $projectId): DataResponse
	{
		if (($resp = $this->denyUnlessCanRead($projectId)) !== null) {
			return $resp;
		}
		return new DataResponse([
			'success' => true,
			'mode' => $this->intakeService->getProjectIntakeMode($projectId),
			'groups' => $this->intakeService->getRequesterGroupLinks($projectId),
		]);
	}

	/**
	 * PUT /api/projects/{projectId}/intake — set closed|all|groups.
	 */
	#[NoAdminRequired]
	public function updateIntake(int $projectId): DataResponse
	{
		if (($resp = $this->denyUnlessCanManage($projectId)) !== null) {
			return $resp;
		}

		$payload = $this->readJsonPayload();
		$mode = $payload['mode'] ?? $payload['requester_intake'] ?? $this->request->getParam('mode', $this->request->getParam('requester_intake', ''));

		try {
			$mode = $this->intakeService->updateProjectIntake($projectId, is_string($mode) ? $mode : '');
			$this->emitIntakeEvent($projectId, 'requester_intake_mode_changed', ['mode' => $mode]);
			return new DataResponse(['success' => true, 'mode' => $mode]);
		} catch (\Throwable $e) {
			return $this->mapServiceError($e);
		}
	}

	/**
	 * GET /api/projects/{projectId}/requester-groups — decorated link rows.
	 */
	#[NoAdminRequired]
	public function listRequesterGroups(int $projectId): DataResponse
	{
		if (($resp = $this->denyUnlessCanRead($projectId)) !== null) {
			return $resp;
		}
		return new DataResponse([
			'success' => true,
			'groups' => $this->intakeService->getRequesterGroupLinks($projectId),
		]);
	}

	/**
	 * POST /api/projects/{projectId}/requester-groups — link a group.
	 */
	#[NoAdminRequired]
	public function linkRequesterGroup(int $projectId): DataResponse
	{
		if (($resp = $this->denyUnlessCanManage($projectId)) !== null) {
			return $resp;
		}

		$payload = $this->readJsonPayload();
		$groupId = $payload['group_id'] ?? $this->request->getParam('group_id');
		if (!is_string($groupId) || trim($groupId) === '') {
			return $this->errorResponse('invalid_group_id', 422, ['group_id' => $this->l()->t('invalid_group_id')]);
		}

		try {
			$link = $this->intakeService->linkGroup($projectId, trim($groupId));
			$this->emitIntakeEvent($projectId, 'requester_intake_group_linked', [
				'group_id' => $link['group_id'],
			]);
			return new DataResponse(['success' => true, 'link' => $link]);
		} catch (\Throwable $e) {
			return $this->mapServiceError($e);
		}
	}

	/**
	 * DELETE /api/projects/{projectId}/requester-groups/{groupId} — unlink.
	 */
	#[NoAdminRequired]
	public function unlinkRequesterGroup(int $projectId, string $groupId): DataResponse
	{
		if (($resp = $this->denyUnlessCanManage($projectId)) !== null) {
			return $resp;
		}

		try {
			$this->intakeService->unlinkGroup($projectId, $groupId);
			$this->emitIntakeEvent($projectId, 'requester_intake_group_unlinked', [
				'group_id' => $groupId,
			]);
			return new DataResponse(['success' => true]);
		} catch (\Throwable $e) {
			return $this->mapServiceError($e);
		}
	}

	// ── gates & helpers ───────────────────────────────────────────────────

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

	private function mapServiceError(\Throwable $e): DataResponse
	{
		$message = strtolower(trim($e->getMessage()));
		$l = $this->l();

		return match (true) {
			str_contains($message, 'invalid intake mode') =>
				$this->errorResponse('invalid_intake_mode', 422, ['requester_intake' => $l->t('invalid_intake_mode')]),
			str_contains($message, 'invalid group id') =>
				$this->errorResponse('invalid_group_id', 422, ['group_id' => $l->t('invalid_group_id')]),
			str_contains($message, 'reserved') =>
				$this->errorResponse('group_reserved', 422, ['group_id' => $l->t('group_reserved')]),
			str_contains($message, 'group link limit') =>
				$this->errorResponse('group_limit_reached', 422, ['group_id' => $l->t('group_limit_reached')]),
			str_contains($message, 'group link exists') =>
				$this->errorResponse('group_link_exists', 409, ['group_id' => $l->t('group_link_exists')]),
			str_contains($message, 'group link not found') =>
				$this->errorResponse('group_link_not_found', 404),
			str_contains($message, 'group not found') =>
				$this->errorResponse('group_not_found', 404),
			str_contains($message, 'project not found') =>
				$this->errorResponse('project_not_found', 404),
			str_contains($message, 'access denied'),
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
	 * @param array<string, string> $extra
	 */
	private function emitIntakeEvent(int $projectId, string $subject, array $extra): void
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
			try {
				$this->logger->warning('[project-intake] Failed to emit activity event', ['exception' => $e]);
			} catch (\Throwable $ignored) {
			}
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
}
