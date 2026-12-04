<?php

declare(strict_types=1);

/**
 * Time capture segment entity for TicketCheck
 *
 * @copyright Copyright (c) 2026, Nextcloud GmbH
 * @license AGPL-3.0-or-later
 */

namespace OCA\Ticketcheck\Db;

/**
 * Time capture segment entity
 *
 * @method int getId()
 * @method void setId(int $id)
 * @method int getCaptureId()
 * @method void setCaptureId(int $captureId)
 *   string getStartedAt()
 * @method void setStartedAt(string $startedAt)
 *   string|null getEndedAt()
 * @method void setEndedAt(string|null $endedAt)
 */
class TcTimeCaptureSegments extends \OCP\AppFramework\Db\Entity
{
	/** @var int */
	protected $id;

	/** @var int */
	protected $captureId;

	/** @var string */
	protected $startedAt;

	/** @var string|null */
	protected $endedAt;

	/**
	 * Entity constructor.
	 */
	public function __construct()
	{
		$this->addType('id', 'integer');
		$this->addType('captureId', 'integer');
		$this->addType('startedAt', 'string');
		$this->addType('endedAt', 'string');
	}
}