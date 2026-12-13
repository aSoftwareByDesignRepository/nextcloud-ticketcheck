<?php

declare(strict_types=1);

/**
 * Per-project request template (spec: request-templates-2026-12-12 FM-02).
 *
 * Admin-authored preset that pre-fills the portal create form
 * client-side. Rows are strictly project-scoped; `category_key` is a
 * loose reference into the ticket-category registry (validated at
 * write time, fail-soft at render).
 *
 * @copyright Copyright (c) 2026, Lara Raffel, Alexander Mäule and Hauke Klünder
 * @license AGPL-3.0-or-later
 */

namespace OCA\Ticketcheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method int getProjectId()
 * @method void setProjectId(int $projectId)
 * @method string getName()
 * @method void setName(string $name)
 * @method string|null getHint()
 * @method void setHint(?string $hint)
 * @method string|null getSubject()
 * @method void setSubject(?string $subject)
 * @method string|null getBody()
 * @method void setBody(?string $body)
 * @method string|null getCategoryKey()
 * @method void setCategoryKey(?string $categoryKey)
 * @method string|null getPriority()
 * @method void setPriority(?string $priority)
 * @method int getSortOrder()
 * @method void setSortOrder(int $sortOrder)
 * @method int getIsActive()
 * @method void setIsActive(int $isActive)
 * @method string getCreatedBy()
 * @method void setCreatedBy(string $createdBy)
 * @method \DateTime getCreatedAt()
 * @method void setCreatedAt(\DateTime $createdAt)
 * @method \DateTime getUpdatedAt()
 * @method void setUpdatedAt(\DateTime $updatedAt)
 */
class RequestTemplate extends Entity
{
	protected $projectId;
	protected $name;
	protected $hint;
	protected $subject;
	protected $body;
	protected $categoryKey;
	protected $priority;
	protected $sortOrder;
	protected $isActive;
	protected $createdBy;
	protected $createdAt;
	protected $updatedAt;

	public function __construct()
	{
		$this->addType('projectId', 'integer');
		$this->addType('name', 'string');
		$this->addType('hint', 'string');
		$this->addType('subject', 'string');
		$this->addType('body', 'string');
		$this->addType('categoryKey', 'string');
		$this->addType('priority', 'string');
		$this->addType('sortOrder', 'integer');
		$this->addType('isActive', 'integer');
		$this->addType('createdBy', 'string');
		$this->addType('createdAt', 'datetime');
		$this->addType('updatedAt', 'datetime');
	}
}
