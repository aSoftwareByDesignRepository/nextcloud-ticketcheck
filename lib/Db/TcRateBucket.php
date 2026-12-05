<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method string getBucket()
 * @method void setBucket(string $bucket)
 * @method int getWindowStart()
 * @method void setWindowStart(int $windowStart)
 * @method int getCnt()
 * @method void setCnt(int $cnt)
 */
class TcRateBucket extends Entity
{
	protected $bucket = '';
	protected $windowStart = 0;
	protected $cnt = 0;

	public function __construct()
	{
		$this->addType('id', 'integer');
		$this->addType('windowStart', 'integer');
		$this->addType('cnt', 'integer');
	}
}
