<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Controller;

use OCA\Ticketcheck\Exception\CompanionConflictException;
use OCA\Ticketcheck\Exception\CompanionNotFoundException;
use OCA\Ticketcheck\Exception\CompanionValidationException;
use OCA\Ticketcheck\Db\Ticket;
use OCA\Ticketcheck\Exception\RoleDeniedException;
use OCA\Ticketcheck\Service\AttachmentDeliveryService;
use OCA\Ticketcheck\Service\IdempotencyService;
use OCA\Ticketcheck\Service\PermissionService;
use OCA\Ticketcheck\Service\ProjectService;
use OCA\Ticketcheck\Service\RequestTemplateService;
use OCA\Ticketcheck\Service\RequesterTicketService;
use OCA\Ticketcheck\Service\TicketCategoryService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

class RequesterCompanionController extends Controller
{
    public function __construct(
        string $appName,
        IRequest $request,
        private readonly RequesterTicketService $tickets,
        private readonly CustomerPortalController $portal,
        private readonly IdempotencyService $idempotency,
        private readonly AttachmentDeliveryService $delivery,
        private readonly LoggerInterface $logger,
        private readonly ?RequestTemplateService $templateService = null,
        private readonly ?PermissionService $permissions = null,
        private readonly ?ProjectService $projects = null,
        private readonly ?TicketCategoryService $ticketCategories = null,
    ) {
        parent::__construct($appName, $request);
    }

    #[NoAdminRequired]
    #[PublicPage]  // agent tokens never create a session — requireUid() is the auth gate
    #[NoCSRFRequired]
    public function index(): Response
    {
        return $this->respond(function (): Response {
            $cursor = $this->request->getParam('cursor');
            if ($cursor !== null && !is_string($cursor)) {
                throw new CompanionValidationException('invalid_cursor');
            }
            return new JSONResponse(['ok' => true] + $this->tickets->listing($cursor, (int)$this->request->getParam('limit', 25)));
        });
    }

    #[NoAdminRequired]
    #[PublicPage]  // agent tokens never create a session — requireUid() is the auth gate
    #[NoCSRFRequired]
    public function show(int $id): Response
    {
        return $this->respond(fn (): Response => new JSONResponse(['ok' => true] + $this->tickets->detail($id)));
    }

    #[NoAdminRequired]
    #[PublicPage]  // agent tokens never create a session — requireUid() is the auth gate
    #[NoCSRFRequired]
    public function create(): Response
    {
        return $this->respond(function (): Response {
            $uid = $this->tickets->requireUid();
            $result = $this->idempotency->run($uid, 'requester.create', $this->key(), function (): array {
                $response = $this->portal->storeTicket();
                $data = $this->successfulWrite($response);
                return ['id' => (int)$data['ticket']->getId()];
            });
            return new JSONResponse(['ok' => true] + $this->tickets->detail((int)$result['id']), 201);
        });
    }

    #[NoAdminRequired]
    #[PublicPage]  // agent tokens never create a session — requireUid() is the auth gate
    #[NoCSRFRequired]
    public function reply(int $id): Response
    {
        return $this->respond(function () use ($id): Response {
            $uid = $this->tickets->requireUid();
            $this->tickets->visibleTicket($id);
            $this->idempotency->run($uid, 'requester.reply.' . $id, $this->key(), function () use ($id): array {
                $this->successfulWrite($this->portal->addReply($id));
                return ['success' => true];
            });
            return new JSONResponse(['ok' => true] + $this->tickets->detail($id));
        });
    }

    #[NoAdminRequired]
    #[PublicPage]  // agent tokens never create a session — requireUid() is the auth gate
    #[NoCSRFRequired]
    public function download(int $id, int $attachmentId): Response
    {
        return $this->respond(function () use ($id, $attachmentId): Response {
            $attachment = $this->tickets->attachment($id, $attachmentId);
            $result = $this->delivery->buildStreamResponse($attachment, (int)$attachment->getTicketId(), false);
            if (!($result['ok'] ?? false)) {
                throw new CompanionNotFoundException('NOT_FOUND');
            }
            return $result['response'];
        });
    }

    /**
     * Requester create options: exactly the active projects this uid may
     * submit into, plus the enabled category/priority vocabulary needed to
     * keep every prefilled template field editable on the companion.
     * Project lookup failures fail closed to an empty project list — the
     * general no-project request remains legal and no existence detail is
     * exposed. Additive read contract; no idempotency key.
     */
    #[NoAdminRequired]
    #[PublicPage]  // agent tokens never create a session — requireUid() is the auth gate
    #[NoCSRFRequired]
    public function createOptions(): Response
    {
        return $this->respond(function (): Response {
            $uid = $this->tickets->requireUid();
            $projects = [];
            if ($this->permissions !== null && $this->projects !== null) {
                try {
                    foreach ($this->permissions->getRequesterSubmittableProjectIds($uid) as $projectId) {
                        $project = $this->projects->getProject((int)$projectId);
                        if ($project !== null
                            && (int)($project['active'] ?? 0) === 1
                            && (int)($project['id'] ?? 0) > 0
                            && trim((string)($project['name'] ?? '')) !== '') {
                            $projects[] = [
                                'id' => (int)$project['id'],
                                'name' => (string)$project['name'],
                            ];
                        }
                    }
                    usort($projects, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));
                } catch (\Throwable $e) {
                    $this->logger->warning('Requester companion create options: project list failed', ['exception' => $e, 'app' => 'ticketcheck']);
                    $projects = [];
                }
            }

            $categories = [];
            try {
                if ($this->ticketCategories !== null) {
                    $categories = $this->ticketCategories->options();
                }
            } catch (\Throwable $e) {
                $this->logger->warning('Requester companion create options: category list failed', ['exception' => $e, 'app' => 'ticketcheck']);
            }
            if ($categories === []) {
                foreach (Ticket::getCategories() as $key) {
                    $categories[] = ['key' => $key, 'label' => $key];
                }
            }

            return new JSONResponse([
                'ok' => true,
                'projects' => $projects,
                'priorities' => Ticket::getPriorities(),
                'categories' => $categories,
                'defaultCategory' => $this->ticketCategories?->defaultKey() ?? Ticket::CATEGORY_GENERAL,
            ]);
        });
    }

    /**
     * Active request templates for one project the uid may submit into
     * (spec FM-08). Shares the web embed's read path
     * (RequestTemplateService::listForSubmittableProjects) so the two
     * transports cannot drift. Any access failure collapses to the
     * uniform NOT_FOUND shape — identical to a missing project.
     */
    #[NoAdminRequired]
    #[PublicPage]  // agent tokens never create a session — requireUid() is the auth gate
    #[NoCSRFRequired]
    public function templates(int $projectId): Response
    {
        return $this->respond(function () use ($projectId): Response {
            $uid = $this->tickets->requireUid();
            if ($this->templateService === null || $this->permissions === null || $projectId <= 0) {
                throw new CompanionNotFoundException('NOT_FOUND');
            }
            // Fail closed when the project lookup is unavailable —
            // never skip the existence/active check (uniform NOT_FOUND).
            $project = $this->projects?->getProject($projectId);
            if ($project === null
                || (int)($project['active'] ?? 0) !== 1) {
                throw new CompanionNotFoundException('NOT_FOUND');
            }
            $submittable = $this->permissions->getRequesterSubmittableProjectIds($uid);
            if (!in_array($projectId, $submittable, true)
                && !$this->permissions->requesterIntakeAccessForUid($uid, $projectId)) {
                throw new CompanionNotFoundException('NOT_FOUND');
            }
            $byProject = $this->templateService->listForSubmittableProjects([$projectId]);
            return new JSONResponse(['ok' => true, 'templates' => $byProject[$projectId] ?? []]);
        });
    }

    private function key(): string
    {
        $key = $this->idempotency->normalizeKey((string)$this->request->getHeader(IdempotencyService::HEADER));
        if ($key === null) {
            throw new CompanionValidationException('idempotency_key_required');
        }
        return $key;
    }

    private function successfulWrite(JSONResponse $response): array
    {
        $data = $response->getData();
        if ($response->getStatus() >= 400 || !is_array($data) || empty($data['success'])) {
            if ($response->getStatus() === 404) {
                throw new CompanionNotFoundException('NOT_FOUND');
            }
            $message = is_array($data) && is_string($data['error'] ?? null) ? $data['error'] : 'request_failed';
            throw new CompanionValidationException('request_failed', $message, max(400, $response->getStatus()));
        }
        return $data;
    }

    private function respond(callable $action): Response
    {
        try {
            $this->tickets->requireUid();
            return $action();
        } catch (CompanionNotFoundException) {
            return new JSONResponse(['success' => false, 'error' => 'NOT_FOUND', 'message' => 'Not found.', 'fields' => (object)[]], 404);
        } catch (RoleDeniedException) {
            return new JSONResponse(['ok' => false, 'error' => ['code' => 'ROLE_DENIED']], 403);
        } catch (CompanionConflictException $e) {
            return new JSONResponse(['ok' => false, 'error' => ['code' => $e->getErrorCode()]], 409);
        } catch (CompanionValidationException $e) {
            return new JSONResponse(['ok' => false, 'error' => ['code' => $e->getErrorCode(), 'message' => $e->getMessage()]], $e->getHttpStatus());
        } catch (\Throwable $e) {
            $this->logger->error('Requester companion action failed', ['exception' => $e, 'app' => 'ticketcheck']);
            return new JSONResponse(['ok' => false, 'error' => ['code' => 'operation_failed']], 500);
        }
    }
}
