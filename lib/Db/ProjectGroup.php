<?php

declare(strict_types=1);

/**
 * Project ↔ Nextcloud-group link (spec: project-group-membership-2026-11-29).
 *
 * A row means "every live member of group_id holds the linked project role"
 * — resolved through EffectiveProjectRoleResolver, never as a physical
 * member row. Stale rows (group deleted upstream) are kept and surfaced
 * with a badge in the UI; they contribute no access leg.
 *
 * @copyright Copyright (c) 2026, Lara Raffel, Alexander Mäule and Hauke Klünder
 * @license AGPL-3.0-or-later
 */

namespace OCA\Ticketcheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method int getProjectId()
 * @method void setProjectId(int $projectId)
 * @method string getGroupId()
 * @method void setGroupId(string $groupId)
 * @method string getRole()
 * @method void setRole(string $role)
 * @method \DateTime getAddedAt()
 * @method void setAddedAt(\DateTime $addedAt)
 * @method string getAddedBy()
 * @method void setAddedBy(string $addedBy)
 */
class ProjectGroup extends Entity
{
	protected $projectId;
	protected $groupId;
	protected $role;
	protected $addedAt;
	protected $addedBy;

	public function __construct()
	{
		$this->addType('projectId', 'integer');
		$this->addType('groupId', 'string');
		$this->addType('role', 'string');
		$this->addType('addedAt', 'datetime');
		$this->addType('addedBy', 'string');
	}
}
