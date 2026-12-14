<?php
declare(strict_types=1);
namespace OCA\Ticketcheck\Exception;
/** FM-24 (#24): a live identity actor hit /portal/** while external access is off. */
class PortalDoorClosedException extends \Exception
{
}
