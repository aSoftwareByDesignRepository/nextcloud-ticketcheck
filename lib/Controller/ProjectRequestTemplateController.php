<?php

declare(strict_types=1);

/**
 * Per-project request-template API (spec: request-templates-2026-12-12 FM-04).
 *
 * Audience gates (spec AC-1..3, superseding the sibling intake
 * controller's uniform-404-for-manage-denial): an actor who cannot see
 * the project at all gets the uniform `project_not_found` 404 (byte-
 * identical to a missing project — no existence oracle); an actor who
 * can see the project but may not manage it gets `access_denied` 403.
 * A template id from another project is `template_not_found` 404.
 * List and every mutation are manage-gated (NN-01).
 *
 * @copyright Copyright (c) 2026, Lara Raffel, Alexander Mäule and Hauke Klünder
 * @license AGPL-3.0-or-later
 */

namespace OCA\Ticketcheck\Controller;

use OCA\Ticketcheck\Exception\ValidationException;
use OCA\Ticketcheck\Service\ActivityEventService;
use OCA\Ticketcheck\Service\PermissionService;
use OCA\Ticketcheck\Service\ProjectService;
use OCA\Ticketcheck\Service\RequestTemplateService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;
use OCP\L10N\IFactory;
use Psr\Log\LoggerInterface;

class ProjectRequestTemplateController extends Controller
{
	/**
	 * Wire cap (audit S-8): counts JSON-escaped bytes — a legal 64 KiB body
	 * of non-ASCII text costs up to ~6 wire bytes/char as \uXXXX, so the
	 * cap must sit well above 128 KiB; the decoded 64 KiB body check in
	 * the service remains the authoritative limit.
	 */
	private const MAX_PAYLOAD_BYTES = 262144;

	public function __construct(
		string $appName,
		IRequest $request,
		private RequestTemplateService $templateService,
		private ProjectService $projectService,
		private PermissionService $permissionService,
		private ActivityEventService $activityEventService,
		private IFactory $l10nFactory,
		private LoggerInterface $logger,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * GET /api/projects/{projectId}/request-templates — admin list.
	 */
	#[NoAdminRequired]
	public function listTemplates(int $projectId): DataResponse
	{
		if (($resp = $this->denyUnlessCanManage($projectId)) !== null) {
			return $resp;
		}
		try {
			$templates = $this->templateService->listForProjectAdmin($projectId);
		} catch (\Throwable $e) {
			return $this->mapServiceError($e);
		}
		return new DataResponse([
			'success' => true,
			'templates' => $templates,
		]);
	}

	/**
	 * POST /api/projects/{projectId}/request-templates — create.
	 * `created_by` in the payload is ignored (service sets it server-side).
	 */
	#[NoAdminRequired]
	public function createTemplate(int $projectId): DataResponse
	{
		if (($resp = $this->denyUnlessCanManage($projectId)) !== null) {
			return $resp;
		}
		$payload = $this->readJsonPayload();
		if ($payload instanceof DataResponse) {
			return $payload;
		}

		try {
			$template = $this->templateService->create($projectId, $payload);
			$this->emitTemplateEvent($projectId, 'request_template_created', (string)$template['name']);
			return new DataResponse(['success' => true, 'template' => $template]);
		} catch (ValidationException $e) {
			return $this->mapValidationError($e);
		} catch (\Throwable $e) {
			return $this->mapServiceError($e);
		}
	}

	/**
	 * PUT /api/projects/{projectId}/request-templates/{templateId} — update.
	 */
	#[NoAdminRequired]
	public function updateTemplate(int $projectId, int $templateId): DataResponse
	{
		if (($resp = $this->denyUnlessCanManage($projectId)) !== null) {
			return $resp;
		}
		$payload = $this->readJsonPayload();
		if ($payload instanceof DataResponse) {
			return $payload;
		}

		try {
			$template = $this->templateService->update($projectId, $templateId, $payload);
			$this->emitTemplateEvent($projectId, 'request_template_updated', (string)$template['name']);
			return new DataResponse(['success' => true, 'template' => $template]);
		} catch (ValidationException $e) {
			return $this->mapValidationError($e);
		} catch (\Throwable $e) {
			return $this->mapServiceError($e);
		}
	}

	/**
	 * DELETE /api/projects/{projectId}/request-templates/{templateId}.
	 * Only the template name (no body) reaches the activity event.
	 */
	#[NoAdminRequired]
	public function deleteTemplate(int $projectId, int $templateId): DataResponse
	{
		if (($resp = $this->denyUnlessCanManage($projectId)) !== null) {
			return $resp;
		}

		try {
			// Name read under the service lock (audit accuracy).
			$name = $this->templateService->delete($projectId, $templateId);
			$this->emitTemplateEvent($projectId, 'request_template_deleted', $name);
			return new DataResponse(['success' => true]);
		} catch (ValidationException $e) {
			return $this->mapValidationError($e);
		} catch (\Throwable $e) {
			return $this->mapServiceError($e);
		}
	}

	// ── gates ────────────────────────────────────────────────────────────

	/**
	 * Audience split (FM-04 AC-1/2): no project access (or missing
	 * project, or guest) → uniform project_not_found 404; project
	 * access without manage rights → access_denied 403. Manage rights
	 * satisfy access (SF-7): a dedicated app-admin uid who can manage
	 * the project but is not a member/agent must not 404.
	 */
	private function denyUnlessCanManage(int $projectId): ?DataResponse
	{
		$canManage = $this->permissionService->canManageProjectMembers($projectId);
		if ($this->permissionService->isGuest()
			|| $this->projectService->getProject($projectId) === null
			|| (!$canManage && !$this->permissionService->canAccessProject($projectId))) {
			return $this->errorResponse('project_not_found', 404);
		}
		if (!$canManage) {
			return $this->errorResponse('access_denied', 403);
		}
		return null;
	}

	// ── error mapping ────────────────────────────────────────────────────

	private function mapValidationError(ValidationException $e): DataResponse
	{
		$code = $e->getErrorCode();
		$status = in_array($code, ['template_limit_reached', 'template_name_exists'], true) ? 409 : 422;

		$fields = [];
		foreach ($e->getErrors() as $field => $fieldCode) {
			$fieldCode = (string)$fieldCode;
			$fields[(string)$field] = $this->l()->t($fieldCode);
		}

		return $this->errorResponse($code, $status, $fields);
	}

	private function mapServiceError(\Throwable $e): DataResponse
	{
		$message = strtolower(trim($e->getMessage()));

		return match (true) {
			// Exact equality against this service's own message literals:
			// substring matching would let a wrapped PDO failure that
			// merely mentions e.g. "access denied" masquerade as a clean
			// domain error and hide the real (logged) failure.
			$message === 'template not found' =>
				$this->errorResponse('template_not_found', 404),
			$message === 'project not found' =>
				$this->errorResponse('project_not_found', 404),
			$message === 'access denied',
			$message === 'user not authenticated' =>
				$this->errorResponse('access_denied', 403),
			// Workflow-lock contention: retryable — 409, not opaque 400.
			// (Message carries a sentence, so prefix/substring is right here.)
			str_contains($message, 'already in progress') =>
				$this->errorResponse('save_in_progress', 409),
			default => $this->logAndError($e),
		};
	}

	/**
	 * Unmapped service failures are logged (class + message only — never
	 * payload content) instead of vanishing silently (audit S-5).
	 */
	private function logAndError(\Throwable $e): DataResponse
	{
		try {
			$this->logger->warning('[request-templates] unmapped service error', [
				'exception_class' => get_class($e),
				'exception_message' => $e->getMessage(),
			]);
		} catch (\Throwable $ignored) {
		}
		return $this->errorResponse('an_error_occurred', 400);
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

	private function emitTemplateEvent(int $projectId, string $subject, string $templateName): void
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
				['template_name' => $templateName]
			);
		} catch (\Throwable $e) {
			try {
				$this->logger->warning('[request-templates] Failed to emit activity event', [
					'exception_class' => get_class($e),
					'exception_message' => $e->getMessage(),
				]);
			} catch (\Throwable $ignored) {
			}
		}
	}

	/**
	 * Bounded payload read (never slurps unbounded input). Oversize,
	 * malformed, or non-object bodies become an error response instead
	 * of collapsing to [] — a silent empty update must not return 200.
	 *
	 * @return array<string,mixed>|DataResponse
	 */
	private function readJsonPayload(): array|DataResponse
	{
		$handle = fopen('php://input', 'r');
		$raw = $handle === false ? false : stream_get_contents($handle, self::MAX_PAYLOAD_BYTES + 1);
		if ($handle !== false) {
			fclose($handle);
		}
		if ($raw === false) {
			// Stream failure must not collapse into an empty payload (which
			// downstream would read as "no changes" on update) — audit S-5.
			return $this->errorResponse('malformed_json', 422, ['body' => $this->l()->t('malformed_json')]);
		}
		return $this->decodeJsonPayload($raw);
	}

	/**
	 * @return array<string,mixed>|DataResponse
	 */
	private function decodeJsonPayload(string $raw): array|DataResponse
	{
		if ($raw === '') {
			return [];
		}
		if (strlen($raw) > self::MAX_PAYLOAD_BYTES) {
			return $this->errorResponse('body_too_long', 422, ['body' => $this->l()->t('body_too_long')]);
		}
		$decoded = json_decode($raw, true);
		if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
			return $this->errorResponse('malformed_json', 422, ['body' => $this->l()->t('malformed_json')]);
		}
		return $decoded;
	}

	private function l(): \OCP\IL10N
	{
		return $this->l10nFactory->get('ticketcheck');
	}
}
