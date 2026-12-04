<?php

declare(strict_types=1);

/**
 * Time capture entity for TicketCheck
 *
 * @copyright Copyright (c) 2026, Nextcloud GmbH
 * @license AGPL-3.0-or-later
 */

namespace OCA\Ticketcheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * Time capture entity
 *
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
 *   string getSyncState()
 * @method void setSyncState(string $syncState)
 *   string getSyncError()
 * @method void setSyncError(string $syncError)
 *   int getSyncAttempts()
 * @method void setSyncAttempts(int $syncAttempts)
 *   string getSyncNextAt()
 * @method void setSyncNextAt(string $syncNextAt)
 *   string getCreatedAt()
 * @method void setCreatedAt(string $createdAt)
 *   string getUpdatedAt()
 * @method void setUpdatedAt(string $updatedAt)
 */
class TcTimeCaptures extends Entity
{
	/** @var int */
	protected $id;

	/** @var string */
	protected $uuid;

	/** @var string|null */
	protected $createPayloadHash;

	/** @var int */
	protected $ticketId;

	/** @var string */
	protected $ticketNumber;

	/** @var string */
	protected $userId;

	/** @var string */
	protected $state;

	/** @var string */
	protected $startedAt;

	/** @var int */
	protected $accumulatedSeconds;

	/** @var string|null */
	protected $stoppedAt;

	/** @var string|null */
	protected $workDate;

	/** @var int|null */
	protected $durationMinutes;

	/** @var string|null */
	protected $description;

	/** @var int|null */
	protected $pcProjectId;

	/** @var int|null */
	protected $pcTimeEntryId;

	/** @var string */
	protected $syncState;

	/** @var string|null */
	protected $syncError;

	/** @var int */
	protected $syncAttempts;

	/** @var string|null */
	protected $syncNextAt;

	/** @var string */
	protected $createdAt;

	/** @var string */
	protected $updatedAt;

	/**
	 * Entity constructor.
	 */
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
}