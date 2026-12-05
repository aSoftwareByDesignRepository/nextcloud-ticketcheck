<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * Dynamic, admin-managed ticket status.
 *
 * The immutable {@see getStatusKey()} is the API/DB contract stored in
 * tickets.status. Labels are a per-locale JSON map; builtin rows fall back
 * to shipped l10n keys status_*.
 *
 * @method int getId()
 * @method void setId(int $id)
 * @method string getStatusKey()
 * @method void setStatusKey(string $statusKey)
 * @method string|null getLabels()
 * @method void setLabels(?string $labels)
 * @method int getPosition()
 * @method void setPosition(int $position)
 * @method string getStateClass()
 * @method void setStateClass(string $stateClass)
 * @method bool getBuiltin()
 * @method void setBuiltin(bool $builtin)
 * @method bool getIsEnabled()
 * @method void setIsEnabled(bool $isEnabled)
 * @method \DateTime getCreatedAt()
 * @method void setCreatedAt(\DateTime $createdAt)
 * @method \DateTime getUpdatedAt()
 * @method void setUpdatedAt(\DateTime $updatedAt)
 */
class TicketStatus extends Entity
{
	public const STATE_OPEN = 'open';
	public const STATE_WAITING = 'waiting';
	public const STATE_CLOSED = 'closed';

	protected $statusKey;
	protected $labels;
	protected $position;
	protected $stateClass;
	protected $builtin;
	protected $isEnabled;
	protected $createdAt;
	protected $updatedAt;

	public function __construct()
	{
		$this->addType('statusKey', 'string');
		$this->addType('labels', 'string');
		$this->addType('position', 'integer');
		$this->addType('stateClass', 'string');
		$this->addType('builtin', 'boolean');
		$this->addType('isEnabled', 'boolean');
		$this->addType('createdAt', 'datetime');
		$this->addType('updatedAt', 'datetime');
	}

	/** @return array<string, string> */
	public function getLabelsMap(): array
	{
		$raw = $this->getLabels();
		if (!is_string($raw) || trim($raw) === '') {
			return [];
		}
		$decoded = json_decode($raw, true);
		if (!is_array($decoded)) {
			return [];
		}
		$out = [];
		foreach ($decoded as $locale => $label) {
			if (is_string($locale) && is_string($label) && trim($label) !== '') {
				$out[$locale] = $label;
			}
		}
		return $out;
	}
}
