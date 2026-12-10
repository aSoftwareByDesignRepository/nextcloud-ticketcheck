<?php

declare(strict_types=1);

/**
 * Project ↔ Nextcloud-group requester-intake link
 * (spec: requester-intake-2026-12-09 FM-02).
 *
 * A row means "members of group_id may submit tickets into project_id"
 * when the project's `requester_intake` mode is `groups`. Intake is a
 * submission predicate only — this table is intentionally separate from
 * hd_proj_groups so it can never feed EffectiveProjectRoleResolver or any
 * staff access leg (NN-01/NN-02).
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
 * @method \DateTime getAddedAt()
 * @method void setAddedAt(\DateTime $addedAt)
 * @method string getAddedBy()
 * @method void setAddedBy(string $addedBy)
 */
class ProjectRequesterGroup extends Entity
{
	protected $projectId;
	protected $groupId;
	protected $addedAt;
	protected $addedBy;

	public function __construct()
	{
		$this->addType('projectId', 'integer');
		$this->addType('groupId', 'string');
		$this->addType('addedAt', 'datetime');
		$this->addType('addedBy', 'string');
	}
}
