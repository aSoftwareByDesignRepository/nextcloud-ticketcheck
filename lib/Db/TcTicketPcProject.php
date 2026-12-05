<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method int getId()
 * @method void setId(int $id)
 * @method int getTicketId()
 * @method void setTicketId(int $ticketId)
 * @method int getPcProjectId()
 * @method void setPcProjectId(int $pcProjectId)
 * @method string getUpdatedBy()
 * @method void setUpdatedBy(string $updatedBy)
 * @method string getCreatedAt()
 * @method void setCreatedAt(string $createdAt)
 * @method string getUpdatedAt()
 * @method void setUpdatedAt(string $updatedAt)
 */
class TcTicketPcProject extends Entity
{
    public const TABLE_NAME = 'tc_ticket_pc_project';
    protected $ticketId;
    protected $pcProjectId;
    protected $updatedBy;
    protected $createdAt;
    protected $updatedAt;

    public function __construct()
    {
        $this->addType('ticketId', 'integer');
        $this->addType('pcProjectId', 'integer');
        $this->addType('updatedBy', 'string');
        $this->addType('createdAt', 'string');
        $this->addType('updatedAt', 'string');
    }
}
