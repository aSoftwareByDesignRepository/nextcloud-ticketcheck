<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Controller;

use OCA\Ticketcheck\Db\TicketMapper;
use OCA\Ticketcheck\Exception\CaptureIdempotencyMismatchException;
use OCA\Ticketcheck\Exception\CaptureNotFoundException;
use OCA\Ticketcheck\Exception\CaptureTransitionBusyException;
use OCA\Ticketcheck\Exception\CaptureVersionConflictException;
use OCA\Ticketcheck\Exception\PermissionDeniedException;
use OCA\Ticketcheck\Exception\ValidationException;
use OCA\Ticketcheck\Service\IdempotencyService;
use OCA\Ticketcheck\Service\PermissionService;
use OCA\Ticketcheck\Service\ProjectCheckIntegrationService;
use OCA\Ticketcheck\Service\TimerStateMachine;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;
use OCP\L10N\IFactory;

/** Staff web API for server-authoritative time capture. */
class TimeCaptureController extends Controller
{
    private const MUTATION_KEY_PATTERN = '/^[a-z0-9-]{8,64}$/';

    public function __construct(
        string $appName,
        IRequest $request,
        private readonly IUserSession $userSession,
        private readonly TicketMapper $ticketMapper,
        private readonly PermissionService $permissions,
        private readonly TimerStateMachine $stateMachine,
        private readonly ProjectCheckIntegrationService $projectCheck,
        private readonly IdempotencyService $idempotency,
        private readonly IFactory $l10nFactory,
    ) {
        parent::__construct($appName, $request);
    }

    #[NoAdminRequired]
    public function listCaptures(int $ticketId): JSONResponse
    {
        try {
            $actor = $this->requireStaffUid();
            $this->requireTicket($ticketId, false);
            $includeTeam = $this->boolParam('includeTeam', false);
            if ($includeTeam && !$this->permissions->isHelpdeskAdmin()) {
                return $this->error('permission_denied', Http::STATUS_FORBIDDEN);
            }
            return $this->ok($this->stateMachine->listCaptures(
                $ticketId,
                $actor,
                $includeTeam,
                $this->offsetParam(),
                $this->limitParam(),
            ));
        } catch (\Throwable $e) {
            return $this->mapException($e);
        }
    }

    #[NoAdminRequired]
    public function startCapture(int $ticketId): JSONResponse
    {
        try {
            $actor = $this->requireStaffUid();
            $this->requireTicket($ticketId, false);
            $capture = $this->stateMachine->startCapture($ticketId, $actor, $this->stringParam('clientCaptureId'));
            return $this->mutationOk($capture, $actor, Http::STATUS_CREATED);
        } catch (\Throwable $e) {
            return $this->mapException($e);
        }
    }

    #[NoAdminRequired]
    public function createManual(int $ticketId): JSONResponse
    {
        try {
            $actor = $this->requireStaffUid();
            $this->requireTicket($ticketId, false);
            $capture = $this->stateMachine->createManualCapture(
                $ticketId,
                $actor,
                $this->stringParam('clientCaptureId'),
                $this->stringParam('workDate'),
                $this->intParam('durationMinutes'),
                $this->stringParam('description', false),
                $this->nullableIntParam('pcProjectId'),
                $this->optionalStringParam('workDateTimezone'),
            );
            return $this->mutationOk($capture, $actor, Http::STATUS_CREATED);
        } catch (\Throwable $e) {
            return $this->mapException($e);
        }
    }

    #[NoAdminRequired]
    public function pauseCapture(int $id): JSONResponse
    {
        return $this->transition(fn(string $actor) => $this->stateMachine->pauseCapture($id, $actor, $this->optionalStringParam('expectedUpdatedAt')));
    }

    #[NoAdminRequired]
    public function resumeCapture(int $id): JSONResponse
    {
        return $this->transition(fn(string $actor) => $this->stateMachine->resumeCapture($id, $actor, $this->optionalStringParam('expectedUpdatedAt')));
    }

    #[NoAdminRequired]
    public function stopCapture(int $id): JSONResponse
    {
        return $this->transition(fn(string $actor) => $this->stateMachine->stopCapture($id, $actor, $this->optionalStringParam('expectedUpdatedAt')));
    }

    #[NoAdminRequired]
    public function bookCapture(int $id): JSONResponse
    {
        return $this->idempotentMutation('book', $id, function (string $actor) use ($id) {
            $payload = [
                'expectedUpdatedAt' => $this->requiredCasParam(),
                'workDate' => $this->stringParam('workDate'),
                'durationMinutes' => $this->intParam('durationMinutes'),
                'description' => $this->stringParam('description', false),
                'pcProjectId' => $this->nullableIntParam('pcProjectId'),
                'workDateTimezone' => $this->optionalStringParam('workDateTimezone'),
            ];
            return [$payload, fn() => $this->stateMachine->bookCapture($id, $actor, ...array_values($payload))];
        });
    }

    #[NoAdminRequired]
    public function correctCapture(int $id): JSONResponse
    {
        return $this->idempotentMutation('correct', $id, function (string $actor) use ($id) {
            $payload = [
                'expectedUpdatedAt' => $this->requiredCasParam(),
                'workDate' => $this->stringParam('workDate'),
                'durationMinutes' => $this->intParam('durationMinutes'),
                'description' => $this->stringParam('description', false),
                'pcProjectId' => $this->nullableIntParam('pcProjectId'),
                'confirmRemoveAccounting' => $this->boolParam('confirmRemoveAccounting', false),
                'workDateTimezone' => $this->optionalStringParam('workDateTimezone'),
            ];
            return [$payload, fn() => $this->stateMachine->correctCapture(
                $id,
                $actor,
                $payload['expectedUpdatedAt'],
                $payload['workDate'],
                $payload['durationMinutes'],
                $payload['description'],
                $payload['pcProjectId'],
                $payload['confirmRemoveAccounting'],
                $payload['workDateTimezone'],
            )];
        });
    }

    #[NoAdminRequired]
    public function cancelCapture(int $id): JSONResponse
    {
        return $this->transition(fn(string $actor) => $this->stateMachine->cancelCapture($id, $actor, $this->optionalStringParam('expectedUpdatedAt')));
    }

    #[NoAdminRequired]
    public function voidCapture(int $id): JSONResponse
    {
        return $this->idempotentMutation('void', $id, function (string $actor) use ($id) {
            $payload = ['expectedUpdatedAt' => $this->requiredCasParam()];
            return [$payload, fn() => $this->stateMachine->voidCapture($id, $actor, $payload['expectedUpdatedAt'])];
        });
    }

    #[NoAdminRequired]
    public function retrySync(int $id): JSONResponse
    {
        return $this->transition(fn(string $actor) => $this->stateMachine->retrySync($id, $actor));
    }

    #[NoAdminRequired]
    public function searchProjects(): JSONResponse
    {
        try {
            $actor = $this->requireStaffUid();
            $query = $this->optionalStringParam('q');
            if (strlen($query) > 100) {
                throw new ValidationException(['q' => 'invalid_query']);
            }
            $result = $this->projectCheck->searchProjects($actor, $query, 20);
            if (!$result['ok']) {
                return $this->error('projectcheck_unavailable', Http::STATUS_SERVICE_UNAVAILABLE);
            }
            return $this->ok(['projects' => $result['projects'], 'count' => count($result['projects'])]);
        } catch (\Throwable $e) {
            return $this->mapException($e);
        }
    }

    #[NoAdminRequired]
    public function setBillingProject(int $ticketId): JSONResponse
    {
        try {
            $actor = $this->requireStaffUid();
            $this->requireTicket($ticketId, true);
            $projectId = $this->intParam('pcProjectId');
            try {
                $this->projectCheck->setDefaultProjectId($ticketId, $projectId, $actor);
            } catch (\InvalidArgumentException) {
                throw new ValidationException(['pcProjectId' => 'invalid_project'], 'invalid_project');
            }
            return $this->ok(['pcProjectId' => $projectId]);
        } catch (\Throwable $e) {
            return $this->mapException($e);
        }
    }

    #[NoAdminRequired]
    public function clearBillingProject(int $ticketId): JSONResponse
    {
        try {
            $this->requireStaffUid();
            $this->requireTicket($ticketId, true);
            $this->projectCheck->clearDefaultProjectId($ticketId);
            return $this->ok(['pcProjectId' => null]);
        } catch (\Throwable $e) {
            return $this->mapException($e);
        }
    }

    /** @param callable(string):\OCA\Ticketcheck\Db\TcTimeCaptures $operation */
    private function transition(callable $operation): JSONResponse
    {
        try {
            $actor = $this->requireStaffUid();
            return $this->mutationOk($operation($actor), $actor);
        } catch (\Throwable $e) {
            return $this->mapException($e);
        }
    }

    /**
     * Wrap offline-capable mutations in the established TicketCheck idempotency store.
     * @param callable(string):array{array,callable():\OCA\Ticketcheck\Db\TcTimeCaptures} $factory
     */
    private function idempotentMutation(string $action, int $id, callable $factory): JSONResponse
    {
        try {
            $actor = $this->requireStaffUid();
            $key = $this->stringParam('clientMutationId');
            if (!preg_match(self::MUTATION_KEY_PATTERN, $key)) {
                throw new ValidationException(['clientMutationId' => 'invalid_idempotency_key'], 'invalid_idempotency_key');
            }
            [$payload, $operation] = $factory($actor);
            $payloadHash = $this->stateMachine->mutationPayloadHash($action, $id, $payload);
            $result = $this->idempotency->run(
                $actor,
                'timecapture.' . $action . '.' . $id,
                $key,
                function () use ($operation, $actor): array {
                    $capture = $operation();
                    return [
                        'serverNow' => gmdate('c'),
                        'capture' => $this->stateMachine->serializeCapture($capture, $actor),
                    ];
                },
                $payloadHash,
            );
            return $this->ok($result);
        } catch (\Throwable $e) {
            return $this->mapException($e);
        }
    }

    private function mutationOk(\OCA\Ticketcheck\Db\TcTimeCaptures $capture, string $actor, int $status = Http::STATUS_OK): JSONResponse
    {
        return $this->ok([
            'serverNow' => gmdate('c'),
            'capture' => $this->stateMachine->serializeCapture($capture, $actor),
        ], $status);
    }

    private function requireStaffUid(): string
    {
        $user = $this->userSession->getUser();
        if ($user === null) {
            throw new PermissionDeniedException('not_authenticated');
        }
        $uid = $user->getUID();
        if (!$this->permissions->isAgent() && !$this->permissions->isHelpdeskAdmin()) {
            throw new PermissionDeniedException();
        }
        return $uid;
    }

    private function requireTicket(int $ticketId, bool $edit): void
    {
        try {
            $ticket = $this->ticketMapper->find($ticketId);
        } catch (\Throwable) {
            throw new CaptureNotFoundException();
        }
        $allowed = $edit ? $this->permissions->canEditTicket($ticket) : $this->permissions->canViewTicket($ticket);
        if (!$allowed) {
            throw new CaptureNotFoundException();
        }
    }

    private function requiredCasParam(): string
    {
        $value = $this->optionalStringParam('expectedUpdatedAt');
        if ($value === '') {
            throw new CaptureVersionConflictException();
        }
        return $value;
    }

    private function stringParam(string $name, bool $required = true): string
    {
        $value = $this->request->getParam($name);
        if ($value === null || $value === '') {
            if ($required) {
                throw new ValidationException([$name => 'required']);
            }
            return '';
        }
        if (!is_string($value)) {
            throw new ValidationException([$name => 'invalid_type']);
        }
        return trim($value);
    }

    private function optionalStringParam(string $name): string
    {
        return $this->stringParam($name, false);
    }

    private function intParam(string $name): int
    {
        $value = $this->request->getParam($name);
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^\d+$/', $value)) {
            return (int)$value;
        }
        throw new ValidationException([$name => 'invalid_type']);
    }

    private function nullableIntParam(string $name): ?int
    {
        $value = $this->request->getParam($name);
        if ($value === null || $value === '') {
            return null;
        }
        $int = $this->intParam($name);
        if ($int <= 0) {
            throw new ValidationException([$name => 'invalid_project']);
        }
        return $int;
    }

    private function boolParam(string $name, bool $default): bool
    {
        $value = $this->request->getParam($name);
        if ($value === null || $value === '') {
            return $default;
        }
        if (is_bool($value)) {
            return $value;
        }
        if ($value === '1' || $value === 'true') {
            return true;
        }
        if ($value === '0' || $value === 'false') {
            return false;
        }
        throw new ValidationException([$name => 'invalid_boolean']);
    }

    private function offsetParam(): int
    {
        $value = $this->request->getParam('offset');
        if ($value === null || $value === '') {
            return 0;
        }
        if ((is_int($value) || (is_string($value) && preg_match('/^\d+$/', $value))) && (int)$value >= 0) {
            return (int)$value;
        }
        throw new ValidationException(['offset' => 'invalid_type']);
    }

    private function limitParam(): int
    {
        $value = $this->request->getParam('limit');
        if ($value === null || $value === '') {
            return 50;
        }
        if ((is_int($value) || (is_string($value) && preg_match('/^\d+$/', $value))) && (int)$value >= 1 && (int)$value <= 50) {
            return (int)$value;
        }
        throw new ValidationException(['limit' => 'invalid_type']);
    }

    /** @param array<string,mixed> $data */
    private function ok(array $data, int $status = Http::STATUS_OK): JSONResponse
    {
        return new JSONResponse(['ok' => true, 'success' => true] + $data, $status);
    }

    /** @param array<string,string> $fields */
    private function error(string $code, int $status, array $fields = []): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        return new JSONResponse([
            'ok' => false,
            'success' => false,
            'error' => ['code' => $code, 'message' => $l->t($code), 'fields' => $fields],
            'error_code' => $code,
            'fields' => $fields,
        ], $status);
    }

    private function mapException(\Throwable $e): JSONResponse
    {
        if ($e instanceof CaptureNotFoundException) {
            return $this->error('not_found', Http::STATUS_NOT_FOUND);
        }
        if ($e instanceof PermissionDeniedException) {
            return $this->error($e->getMessage() === 'not_authenticated' ? 'not_authenticated' : 'permission_denied', $e->getMessage() === 'not_authenticated' ? Http::STATUS_UNAUTHORIZED : Http::STATUS_FORBIDDEN);
        }
        if ($e instanceof ValidationException) {
            $fields = [];
            foreach ($e->getErrors() as $key => $value) {
                $fields[is_string($key) ? $key : (string)$value] = is_string($key) ? (string)$value : 'invalid';
            }
            return $this->error($e->getErrorCode(), in_array($e->getErrorCode(), ['capture_not_editable', 'invalid_capture_state'], true) ? Http::STATUS_CONFLICT : Http::STATUS_UNPROCESSABLE_ENTITY, $fields);
        }
        if ($e instanceof CaptureVersionConflictException) {
            return $this->error('capture_version_conflict', Http::STATUS_CONFLICT);
        }
        if ($e instanceof CaptureIdempotencyMismatchException) {
            return $this->error('capture_idempotency_mismatch', Http::STATUS_CONFLICT);
        }
        if ($e instanceof CaptureTransitionBusyException) {
            return $this->error('capture_transition_busy', Http::STATUS_CONFLICT);
        }
        throw $e;
    }
}
