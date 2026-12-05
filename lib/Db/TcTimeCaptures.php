<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method int getId()
 * @method void setId(int $id)
 * @method string getUuid()
 * @method void setUuid(string $uuid)
 * @method string|null getCreatePayloadHash()
 * @method void setCreatePayloadHash(string|null $createPayloadHash)
 * @method int getTicketId()
 * @method void setTicketId(int $ticketId)
 * @method string getTicketNumber()
 * @method void setTicketNumber(string $ticketNumber)
 * @method string getUserId()
 * @method void setUserId(string $userId)
 * @method string getState()
 * @method void setState(string $state)
 * @method string getStartedAt()
 * @method void setStartedAt(string $startedAt)
 * @method int getAccumulatedSeconds()
 * @method void setAccumulatedSeconds(int $accumulatedSeconds)
 * @method string|null getStoppedAt()
 * @method void setStoppedAt(string|null $stoppedAt)
 * @method string|null getWorkDate()
 * @method void setWorkDate(string|null $workDate)
 * @method int|null getDurationMinutes()
 * @method void setDurationMinutes(int|null $durationMinutes)
 * @method string|null getDescription()
 * @method void setDescription(string|null $description)
 * @method int|null getPcProjectId()
 * @method void setPcProjectId(int|null $pcProjectId)
 * @method int|null getPcTimeEntryId()
 * @method void setPcTimeEntryId(int|null $pcTimeEntryId)
 * @method string getSyncState()
 * @method void setSyncState(string $syncState)
 * @method string|null getSyncError()
 * @method void setSyncError(string|null $syncError)
 * @method int getSyncAttempts()
 * @method void setSyncAttempts(int $syncAttempts)
 * @method string|null getSyncNextAt()
 * @method void setSyncNextAt(string|null $syncNextAt)
 * @method string getCreatedAt()
 * @method void setCreatedAt(string $createdAt)
 * @method string getUpdatedAt()
 * @method void setUpdatedAt(string $updatedAt)
 */
class TcTimeCaptures extends Entity
{
    public const TABLE_NAME = 'tc_time_captures';

    public const STATE_RUNNING = 'running';
    public const STATE_PAUSED = 'paused';
    public const STATE_STOPPED = 'stopped';
    public const STATE_BOOKED = 'booked';
    public const STATE_CANCELLED = 'cancelled';

    public const SYNC_NONE = 'none';
    public const SYNC_PENDING = 'pending';
    public const SYNC_SYNCED = 'synced';
    public const SYNC_FAILED = 'failed';
    public const SYNC_BLOCKED = 'blocked';

    protected $uuid;
    protected $createPayloadHash;
    protected $ticketId;
    protected $ticketNumber;
    protected $userId;
    protected $state;
    protected $startedAt;
    protected $accumulatedSeconds;
    protected $stoppedAt;
    protected $workDate;
    protected $durationMinutes;
    protected $description;
    protected $pcProjectId;
    protected $pcTimeEntryId;
    protected $syncState;
    protected $syncError;
    protected $syncAttempts;
    protected $syncNextAt;
    protected $createdAt;
    protected $updatedAt;

    public function __construct()
    {
        $this->addType('id', 'integer');
        $this->addType('uuid', 'string');
        $this->addType('createPayloadHash', 'string');
        $this->addType('ticketId', 'integer');
        $this->addType('ticketNumber', 'string');
        $this->addType('userId', 'string');
        $this->addType('state', 'string');
        $this->addType('startedAt', 'string');
        $this->addType('accumulatedSeconds', 'integer');
        $this->addType('stoppedAt', 'string');
        $this->addType('workDate', 'string');
        $this->addType('durationMinutes', 'integer');
        $this->addType('description', 'string');
        $this->addType('pcProjectId', 'integer');
        $this->addType('pcTimeEntryId', 'integer');
        $this->addType('syncState', 'string');
        $this->addType('syncError', 'string');
        $this->addType('syncAttempts', 'integer');
        $this->addType('syncNextAt', 'string');
        $this->addType('createdAt', 'string');
        $this->addType('updatedAt', 'string');
    }

    public function isMutableLocal(): bool
    {
        return in_array($this->getState(), [self::STATE_RUNNING, self::STATE_PAUSED, self::STATE_STOPPED], true);
    }

    /**
     * Second-precision columns still need a strictly advancing version token.
     * Two mutations in one wall-clock second must never compare equal.
     */
    public static function nextUpdatedAt(string $current, \DateTimeInterface $now): string
    {
        $nowText = $now->format('Y-m-d H:i:s');
        $currentDate = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $current, $now->getTimezone());
        if ($currentDate === false) {
            return $nowText;
        }
        $minNext = $currentDate->modify('+1 second')->format('Y-m-d H:i:s');
        return strcmp($nowText, $minNext) >= 0 ? $nowText : $minNext;
    }

    public function toApiArray(bool $includeDescription = true): array
    {
        return [
            'id' => $this->getId(),
            'uuid' => $this->getUuid(),
            'ticketId' => $this->getTicketId(),
            'ticketNumber' => $this->getTicketNumber(),
            'userId' => $this->getUserId(),
            'state' => $this->getState(),
            'startedAt' => $this->getStartedAt(),
            'accumulatedSeconds' => $this->getAccumulatedSeconds(),
            'stoppedAt' => $this->getStoppedAt(),
            'workDate' => $this->getWorkDate(),
            'durationMinutes' => $this->getDurationMinutes(),
            'description' => $includeDescription ? $this->getDescription() : null,
            'pcProjectId' => $this->getPcProjectId(),
            'pcTimeEntryId' => $this->getPcTimeEntryId(),
            'syncState' => $this->getSyncState(),
            'syncError' => $this->getSyncError(),
            'syncAttempts' => $this->getSyncAttempts(),
            'syncNextAt' => $this->getSyncNextAt(),
            'createdAt' => $this->getCreatedAt(),
            'updatedAt' => $this->getUpdatedAt(),
        ];
    }
}
