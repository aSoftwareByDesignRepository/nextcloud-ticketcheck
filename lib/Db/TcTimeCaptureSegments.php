<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method int getId()
 * @method void setId(int $id)
 * @method int getCaptureId()
 * @method void setCaptureId(int $captureId)
 * @method string getStartedAt()
 * @method void setStartedAt(string $startedAt)
 * @method string|null getEndedAt()
 * @method void setEndedAt(string|null $endedAt)
 */
class TcTimeCaptureSegments extends Entity
{
    public const TABLE_NAME = 'tc_time_capture_segments';

    protected $captureId;
    protected $startedAt;
    protected $endedAt;

    public function __construct()
    {
        $this->addType('id', 'integer');
        $this->addType('captureId', 'integer');
        $this->addType('startedAt', 'string');
        $this->addType('endedAt', 'string');
    }

    public function isOpen(): bool
    {
        return $this->getEndedAt() === null || $this->getEndedAt() === '';
    }

    public function durationSeconds(): int
    {
        if (!$this->isOpen()) {
            return max(0, strtotime((string)$this->getEndedAt()) - strtotime($this->getStartedAt()));
        }
        return max(0, time() - strtotime($this->getStartedAt()));
    }

    public function toApiArray(): array
    {
        return [
            'id' => $this->getId(),
            'captureId' => $this->getCaptureId(),
            'startedAt' => $this->getStartedAt(),
            'endedAt' => $this->getEndedAt(),
            'durationSeconds' => $this->durationSeconds(),
        ];
    }
}
