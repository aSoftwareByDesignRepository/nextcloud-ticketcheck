<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Service;

use OCA\Ticketcheck\Db\TcTicketPcProject;
use OCA\Ticketcheck\Db\TcTicketPcProjectMapper;
use OCP\App\IAppManager;
use OCP\IConfig;
use OCP\IUserManager;
use OCP\Server;
use Psr\Log\LoggerInterface;

/**
 * Optional, guarded bridge to ProjectCheck public facades.
 * TicketCheck never reads or writes pc_* tables; every cross-app operation goes
 * through ProjectCheck's server-only facade contract.
 */
class ProjectCheckIntegrationService
{
    public const SOURCE_APP = 'ticketcheck';

    public function __construct(
        private readonly IAppManager $appManager,
        private readonly IConfig $config,
        private readonly TcTicketPcProjectMapper $billingMapper,
        private readonly LoggerInterface $logger,
        private readonly IUserManager $userManager,
    ) {
    }

    public function isTimeCaptureEnabled(): bool
    {
        return $this->strictFlag('timecapture_enabled', '1');
    }

    public function isProjectCheckSyncEnabled(?string $actorUid = null): bool
    {
        return $this->strictFlag('timecapture_projectcheck_enabled', '0')
            && $this->appEnabledForActor($actorUid);
    }

    public function isProjectRequired(): bool
    {
        return $this->strictFlag('timecapture_require_project', '0');
    }

    /** @return array{timeCapture:bool,timeCaptureProjectCheckSync:bool,timeCaptureRequireProject:bool,projectCheckAvailable:bool,minimumServerVersion:string} */
    public function capabilities(string $actorUid): array
    {
        $syncEnabled = $this->strictFlag('timecapture_projectcheck_enabled', '0');
        return [
            'timeCapture' => $this->isTimeCaptureEnabled(),
            'timeCaptureProjectCheckSync' => $syncEnabled && $this->facadeAvailable($actorUid),
            'timeCaptureRequireProject' => $this->isProjectRequired(),
            'projectCheckAvailable' => $syncEnabled && $this->appEnabledForActor($actorUid),
            'minimumServerVersion' => '2.7.0',
        ];
    }

    private function strictFlag(string $key, string $default): bool
    {
        $value = $this->config->getAppValue('ticketcheck', $key, $default);
        if ($value === '1') {
            return true;
        }
        if ($value === '0') {
            return false;
        }
        $this->logger->warning('Invalid TimeCapture configuration flag; treating as disabled', ['app' => 'ticketcheck', 'key' => $key]);
        return false;
    }

    private function appEnabledForActor(?string $actorUid): bool
    {
        $user = $actorUid === null ? null : $this->userManager->get($actorUid);
        if ($actorUid !== null && $user === null) {
            return false;
        }
        return $this->appManager->isEnabledForUser('projectcheck', $user);
    }

    private function facadeAvailable(string $actorUid): bool
    {
        if (!$this->appEnabledForActor($actorUid)) {
            return false;
        }
        if (!class_exists(\OCA\ProjectCheck\Public\ProjectTimeReadFacade::class)
            || !class_exists(\OCA\ProjectCheck\Public\ProjectTimeWriteFacade::class)
            || !class_exists(\OCA\ProjectCheck\Public\ProjectTimeWriteRequest::class)) {
            return false;
        }
        if (\OCA\ProjectCheck\Public\ProjectTimeReadFacade::FACADE_VERSION < 1
            || \OCA\ProjectCheck\Public\ProjectTimeWriteFacade::FACADE_VERSION < 1) {
            return false;
        }
        try {
            Server::get(\OCA\ProjectCheck\Public\ProjectTimeReadFacade::class);
            Server::get(\OCA\ProjectCheck\Public\ProjectTimeWriteFacade::class);
            return true;
        } catch (\Throwable $e) {
            $this->logger->info('ProjectCheck facade resolution failed', ['app' => 'ticketcheck', 'error' => $e::class]);
            return false;
        }
    }

    /** @return array{ok:bool,code?:string,projects?:array} */
    public function searchProjects(string $actorUid, string $query, int $limit): array
    {
        if (!$this->isProjectCheckSyncEnabled($actorUid) || !$this->facadeAvailable($actorUid)) {
            return ['ok' => false, 'code' => 'integration_unavailable', 'projects' => []];
        }
        try {
            $facade = Server::get(\OCA\ProjectCheck\Public\ProjectTimeReadFacade::class);
            $result = $facade->listBookableProjects($actorUid, $query, min(20, max(1, $limit)));
            if (!$result->ok) {
                return ['ok' => false, 'code' => (string)$result->code, 'projects' => []];
            }
            return ['ok' => true, 'projects' => array_values((array)($result->data['projects'] ?? []))];
        } catch (\Throwable $e) {
            $this->logger->warning('ProjectCheck project search facade unavailable', ['app' => 'ticketcheck', 'error' => $e::class]);
            return ['ok' => false, 'code' => 'integration_unavailable', 'projects' => []];
        }
    }

    public function canBookProject(string $actorUid, int $projectId): bool
    {
        if (!$this->isProjectCheckSyncEnabled($actorUid) || !$this->facadeAvailable($actorUid)) {
            return false;
        }
        try {
            $facade = Server::get(\OCA\ProjectCheck\Public\ProjectTimeReadFacade::class);
            $result = $facade->canBookProject($actorUid, $projectId);
            return $result->ok && (bool)($result->data['allowed'] ?? false);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Resolve display identities for already-linked projects through ProjectCheck's
     * public read facade. Missing/revoked/non-bookable links fail closed as
     * unavailable; no direct ProjectCheck tables or internal services are read here.
     *
     * @param list<int> $projectIds
     * @return array<int,array<string,mixed>>
     */
    public function describeProjects(string $actorUid, array $projectIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $projectIds), static fn(int $id): bool => $id > 0)));
        if ($ids === [] || !$this->isProjectCheckSyncEnabled($actorUid) || !$this->facadeAvailable($actorUid)) {
            return [];
        }
        try {
            $facade = Server::get(\OCA\ProjectCheck\Public\ProjectTimeReadFacade::class);
            if (!method_exists($facade, 'describeProjectsForTimeActor')) {
                return [];
            }
            $result = $facade->describeProjectsForTimeActor($actorUid, $ids);
            if (!$result->ok) {
                return [];
            }
            $rows = [];
            foreach ((array)($result->data['projects'] ?? []) as $id => $row) {
                $projectId = (int)$id;
                if ($projectId > 0 && is_array($row)) {
                    $rows[$projectId] = $row;
                }
            }
            return $rows;
        } catch (\Throwable $e) {
            $this->logger->info('ProjectCheck project identity facade unavailable', ['app' => 'ticketcheck', 'error' => $e::class]);
            return [];
        }
    }

    /** @return array{ok:bool,code?:string,data?:array|null} */
    public function upsertCapture(string $actorUid, ?int $existingPcEntryId, int $projectId, string $workDate, int $durationMinutes, string $description, string $sourceKey): array
    {
        if (!$this->isProjectCheckSyncEnabled($actorUid) || !$this->facadeAvailable($actorUid)) {
            return ['ok' => false, 'code' => 'integration_unavailable'];
        }
        try {
            [$request, $error] = \OCA\ProjectCheck\Public\ProjectTimeWriteRequest::tryFromArray([
                'actorUid' => $actorUid,
                'billableUid' => $actorUid,
                'existingPcEntryId' => $existingPcEntryId,
                'projectId' => $projectId,
                'workDate' => $workDate,
                'durationMinutes' => $durationMinutes,
                'description' => $description,
                'sourceApp' => self::SOURCE_APP,
                'sourceKey' => $sourceKey,
            ]);
            if ($request === null) {
                return ['ok' => false, 'code' => (string)($error->code ?? 'validation_failed'), 'data' => $error->data ?? null];
            }
            $facade = Server::get(\OCA\ProjectCheck\Public\ProjectTimeWriteFacade::class);
            $result = $facade->upsertCapture($request);
            return ['ok' => $result->ok, 'code' => (string)($result->code ?? ''), 'data' => $result->data ?? null];
        } catch (\Throwable $e) {
            $this->logger->warning('ProjectCheck time write facade unavailable', ['app' => 'ticketcheck', 'error' => $e::class]);
            return ['ok' => false, 'code' => 'integration_unavailable'];
        }
    }

    /** @return array{ok:bool,code?:string,data?:array|null} */
    public function deleteCapture(string $actorUid, int $pcTimeEntryId): array
    {
        if (!$this->isProjectCheckSyncEnabled($actorUid) || !$this->facadeAvailable($actorUid)) {
            return ['ok' => false, 'code' => 'integration_unavailable'];
        }
        try {
            $facade = Server::get(\OCA\ProjectCheck\Public\ProjectTimeWriteFacade::class);
            $result = $facade->deleteCapture($actorUid, $actorUid, $pcTimeEntryId);
            return ['ok' => $result->ok, 'code' => (string)($result->code ?? ''), 'data' => $result->data ?? null];
        } catch (\Throwable $e) {
            $this->logger->warning('ProjectCheck time delete facade unavailable', ['app' => 'ticketcheck', 'error' => $e::class]);
            return ['ok' => false, 'code' => 'integration_unavailable'];
        }
    }

    /** @param list<int> $ids @return array<int,array<string,mixed>> */
    public function inspectCaptureLinks(string $actorUid, array $ids): array
    {
        if (!$this->isProjectCheckSyncEnabled($actorUid) || !$this->facadeAvailable($actorUid) || $ids === []) {
            return [];
        }
        try {
            $facade = Server::get(\OCA\ProjectCheck\Public\ProjectTimeReadFacade::class);
            $result = $facade->inspectCaptureLinks($actorUid, $ids);
            return $result->ok ? (array)($result->data['links'] ?? []) : [];
        } catch (\Throwable) {
            return [];
        }
    }

    public function getDefaultProjectId(int $ticketId): ?int
    {
        return $this->billingMapper->findByTicketId($ticketId)?->getPcProjectId();
    }

    /**
     * Spec FM-04: prefill the ticket default only when the current actor may
     * book time on it. The stored default stays in place for other actors.
     *
     * @return array{projectId:?int,unavailable:bool}
     */
    public function defaultProjectForActor(int $ticketId, string $actorUid): array
    {
        $stored = $this->getDefaultProjectId($ticketId);
        if ($stored === null) {
            return ['projectId' => null, 'unavailable' => false];
        }
        if (!$this->canBookProject($actorUid, $stored)) {
            return ['projectId' => null, 'unavailable' => true];
        }
        return ['projectId' => $stored, 'unavailable' => false];
    }

    public function setDefaultProjectId(int $ticketId, int $projectId, string $actorUid): void
    {
        if (!$this->canBookProject($actorUid, $projectId)) {
            throw new \InvalidArgumentException('project_not_bookable');
        }
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $row = $this->billingMapper->findByTicketId($ticketId);
        if ($row === null) {
            $row = new TcTicketPcProject();
            $row->setTicketId($ticketId);
            $row->setPcProjectId($projectId);
            $row->setUpdatedBy($actorUid);
            $row->setCreatedAt($now);
            $row->setUpdatedAt($now);
            try {
                $this->billingMapper->insert($row);
                return;
            } catch (\OCP\DB\Exception $e) {
                if ($e->getReason() !== \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                    throw $e;
                }
                $row = $this->billingMapper->findByTicketId($ticketId);
                if ($row === null) {
                    throw $e;
                }
            }
        }
        $row->setPcProjectId($projectId);
        $row->setUpdatedBy($actorUid);
        $row->setUpdatedAt($now);
        $this->billingMapper->update($row);
    }

    public function clearDefaultProjectId(int $ticketId): void
    {
        $this->billingMapper->deleteByTicketId($ticketId);
    }
}
