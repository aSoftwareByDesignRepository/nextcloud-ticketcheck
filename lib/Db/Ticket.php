<?php

declare(strict_types=1);

/**
 * Ticket entity for helpdesk app
 *
 * @copyright Copyright (c) 2025, Nextcloud GmbH
 * @license AGPL-3.0-or-later
 */

namespace OCA\Ticketcheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * Ticket entity
 *
 * @method int getId()
 * @method void setId(int $id)
 * @method string getTicketNumber()
 * @method void setTicketNumber(string $ticketNumber)
 * @method string getTitle()
 * @method void setTitle(string $title)
 * @method string getDescription()
 * @method void setDescription(string $description)
 * @method int|null getCustomerId()
 * @method void setCustomerId(int|null $customerId)
 * @method string getCustomerEmail()
 * @method void setCustomerEmail(string $customerEmail)
 * @method string getCustomerName()
 * @method void setCustomerName(string $customerName)
 * @method int|null getProjectId()
 * @method void setProjectId(int|null $projectId)
 * @method string getCategory()
 * @method void setCategory(string $category)
 * @method string getPriority()
 * @method void setPriority(string $priority)
 * @method string getStatus()
 * @method void setStatus(string $status)
 * @method string|null getAssignedTo()
 * @method void setAssignedTo(string|null $assignedTo)
 * @method \DateTime|null getSlaResponseDue()
 * @method void setSlaResponseDue(\DateTime|null $slaResponseDue)
 * @method \DateTime|null getSlaResolutionDue()
 * @method void setSlaResolutionDue(\DateTime|null $slaResolutionDue)
 * @method \DateTime|null getSlaResponseAlertedAt()
 * @method void setSlaResponseAlertedAt(\DateTime|null $slaResponseAlertedAt)
 * @method \DateTime|null getSlaResolutionAlertedAt()
 * @method void setSlaResolutionAlertedAt(\DateTime|null $slaResolutionAlertedAt)
 * @method \DateTime getCreatedAt()
 * @method void setCreatedAt(\DateTime $createdAt)
 * @method \DateTime getUpdatedAt()
 * @method void setUpdatedAt(\DateTime $updatedAt)
 * @method \DateTime|null getClosedAt()
 * @method void setClosedAt(\DateTime|null $closedAt)
 * @method string getCreatedBy()
 * @method void setCreatedBy(string $createdBy)
 * @method bool getCreatedByGuest()
 * @method void setCreatedByGuest(bool $createdByGuest)
 * @method int|null getMergedIntoId()
 * @method void setMergedIntoId(int|null $mergedIntoId)
 * @method float|null getGeoLat()
 * @method void setGeoLat(float|null $geoLat)
 * @method float|null getGeoLng()
 * @method void setGeoLng(float|null $geoLng)
 * @method string|null getSourceRef()
 * @method void setSourceRef(string|null $sourceRef)
 * @method string|null getInboundMsgHash()
 * @method void setInboundMsgHash(string|null $inboundMsgHash)
 * @method bool getSenderUnverified()
 * @method void setSenderUnverified(bool $senderUnverified)
 */
class Ticket extends Entity
{
    /** @var string */
    protected $ticketNumber;

    /** @var string */
    protected $title;

    /** @var string */
    protected $description;

    /** @var int|null */
    protected $customerId;

    /** @var string */
    protected $customerEmail;

    /** @var string */
    protected $customerName;

    /** @var int|null */
    protected $projectId;

    /** @var string */
    protected $category;

    /** @var string */
    protected $priority;

    /** @var string */
    protected $status;

    /** @var string|null */
    protected $assignedTo;

    /** @var \DateTime|null */
    protected $slaResponseDue;

    /** @var \DateTime|null */
    protected $slaResolutionDue;

    /** @var \DateTime|null */
    protected $slaResponseAlertedAt;

    /** @var \DateTime|null */
    protected $slaResolutionAlertedAt;

    /** @var \DateTime */
    protected $createdAt;

    /** @var \DateTime */
    protected $updatedAt;

    /** @var \DateTime|null */
    protected $closedAt;

    /** @var string */
    protected $createdBy;

    /** @var bool */
    protected $createdByGuest;

    /** @var int|null */
    protected $mergedIntoId;

    /** @var float|null Latitude of the reported location (null = no geo data) */
    protected $geoLat;

    /** @var float|null Longitude of the reported location */
    protected $geoLng;

    /** @var string|null Upstream source reference (e.g. defectcheck report code) */
    protected $sourceRef;

    /** @var string|null Inbound dedupe hash of the mail that created this ticket (effects ledger) */
    protected $inboundMsgHash;

    /** @var bool Inbound From was not authenticated; customer_id stays unbound (W1 PM-01) */
    protected $senderUnverified;

    // Available statuses (simplified)
    public const STATUS_NEW = 'new';
    public const STATUS_IN_PROGRESS = 'in_progress';
    public const STATUS_WAITING = 'waiting';
    public const STATUS_DONE = 'done';

    // Available priorities
    public const PRIORITY_LOW = 'low';
    public const PRIORITY_NORMAL = 'normal';
    public const PRIORITY_HIGH = 'high';
    public const PRIORITY_URGENT = 'urgent';

    // Available categories
    public const CATEGORY_TECHNICAL = 'technical';
    public const CATEGORY_BUG = 'bug';
    public const CATEGORY_FEATURE = 'feature';
    public const CATEGORY_GENERAL = 'general';
    public const CATEGORY_BILLING = 'billing';

    /**
     * Ticket constructor
     */
    public function __construct()
    {
        $this->addType('ticketNumber', 'string');
        $this->addType('title', 'string');
        $this->addType('description', 'string');
        $this->addType('customerId', 'integer');
        $this->addType('customerEmail', 'string');
        $this->addType('customerName', 'string');
        $this->addType('projectId', 'integer');
        $this->addType('category', 'string');
        $this->addType('priority', 'string');
        $this->addType('status', 'string');
        $this->addType('assignedTo', 'string');
        $this->addType('slaResponseDue', 'datetime');
        $this->addType('slaResolutionDue', 'datetime');
        $this->addType('slaResponseAlertedAt', 'datetime');
        $this->addType('slaResolutionAlertedAt', 'datetime');
        $this->addType('createdAt', 'datetime');
        $this->addType('updatedAt', 'datetime');
        $this->addType('closedAt', 'datetime');
        $this->addType('createdBy', 'string');
        $this->addType('createdByGuest', 'boolean');
        $this->addType('mergedIntoId', 'integer');
        $this->addType('geoLat', 'float');
        $this->addType('geoLng', 'float');
        $this->addType('sourceRef', 'string');
        $this->addType('inboundMsgHash', 'string');
        $this->addType('senderUnverified', 'boolean');
    }

    /**
     * Get all valid statuses
     *
     * @return list<string>
     */
    public static function getStatuses(): array
    {
        return [
            self::STATUS_NEW,
            self::STATUS_IN_PROGRESS,
            self::STATUS_WAITING,
            self::STATUS_DONE,
        ];
    }

    /**
     * Get all valid priorities
     *
     * @return list<string>
     */
    public static function getPriorities(): array
    {
        return [
            self::PRIORITY_LOW,
            self::PRIORITY_NORMAL,
            self::PRIORITY_HIGH,
            self::PRIORITY_URGENT,
        ];
    }

    /**
     * Get all valid categories
     *
     * @return list<string>
     */
    public static function getCategories(): array
    {
        return [
            self::CATEGORY_TECHNICAL,
            self::CATEGORY_BUG,
            self::CATEGORY_FEATURE,
            self::CATEGORY_GENERAL,
            self::CATEGORY_BILLING,
        ];
    }

    /**
     * Monotonic updated_at for optimistic locking (companion CAS).
     * Second-precision DB columns must still advance on every mutation so two
     * updates in the same wall-clock second cannot share a version token.
     */
    public static function nextUpdatedAt(?\DateTimeInterface $current = null): \DateTime
    {
        $now = new \DateTime();
        if ($current === null) {
            return $now;
        }
        $minNext = \DateTime::createFromInterface($current)->modify('+1 second');
        return $now >= $minNext ? $now : $minNext;
    }

    /**
     * Check if ticket is open (not closed or resolved)
     *
     * @return bool
     */
    public function isOpen(): bool
    {
        // Legacy rows may carry 'resolved'/'closed' — normalize before comparing
        // so they count as done like TicketMapper::DONE_STATUSES expects.
        return self::normalizeStatus($this->getStatus()) !== self::STATUS_DONE;
    }

    /**
     * Check if ticket is overdue for response
     *
     * @return bool
     */
    public function isResponseOverdue(): bool
    {
        if (!$this->getSlaResponseDue()) {
            return false;
        }
        return $this->getSlaResponseDue() < new \DateTime();
    }

    /**
     * Check if ticket is overdue for resolution
     *
     * @return bool
     */
    public function isResolutionOverdue(): bool
    {
        if (!$this->getSlaResolutionDue()) {
            return false;
        }
        return $this->getSlaResolutionDue() < new \DateTime();
    }

    /**
     * Get priority badge color
     *
     * @return string
     */
    public function getPriorityColor(): string
    {
        $colors = [
            self::PRIORITY_LOW => 'info',
            self::PRIORITY_NORMAL => 'secondary',
            self::PRIORITY_HIGH => 'warning',
            self::PRIORITY_URGENT => 'error',
        ];
        return $colors[$this->getPriority()] ?? 'secondary';
    }

    /**
     * Get status badge color
     *
     * @return string
     */
    public function getStatusColor(): string
    {
        $colors = [
            self::STATUS_NEW => 'info',
            self::STATUS_IN_PROGRESS => 'primary',
            self::STATUS_WAITING => 'secondary',
            self::STATUS_DONE => 'success',
        ];
        return $colors[$this->getStatus()] ?? 'secondary';
    }

    /**
     * Legal forward transitions. `done` is terminal except reopen to
     * in_progress — a resolved ticket is never "new" again and cannot skip
     * straight back into a wait state. same→same is a legal no-op so
     * idempotent writes (re-asserting the current status) never fail.
     */
    private const TRANSITIONS = [
        self::STATUS_NEW => [self::STATUS_IN_PROGRESS, self::STATUS_WAITING, self::STATUS_DONE],
        self::STATUS_IN_PROGRESS => [self::STATUS_NEW, self::STATUS_WAITING, self::STATUS_DONE],
        self::STATUS_WAITING => [self::STATUS_NEW, self::STATUS_IN_PROGRESS, self::STATUS_DONE],
        self::STATUS_DONE => [self::STATUS_IN_PROGRESS],
    ];

    /**
     * Forward targets a ticket in $current may move to (current excluded —
     * callers render "move to …" menus from this list).
     * @return list<string>
     */
    public static function allowedTransitionTargets(?string $current): array
    {
        $from = self::normalizeStatus($current) ?? '';
        if (!isset(self::TRANSITIONS[$from])) {
            // Unknown/legacy raw value: do not wedge the row — allow the full set.
            return self::getStatuses();
        }
        return self::TRANSITIONS[$from];
    }

    /**
     * Is a transition from→to legal? Legacy aliases normalize first; an
     * unparseable `from` allows any target (escape hatch so a corrupted row
     * can always be repaired) while an unparseable `to` always fails.
     */
    public static function canTransition(?string $from, ?string $to): bool
    {
        $f = self::normalizeStatus($from);
        $t = self::normalizeStatus($to);
        if ($t === null || !in_array($t, self::getStatuses(), true)) {
            return false;
        }
        if ($f === $t) {
            return true;
        }
        $targets = self::TRANSITIONS[$f ?? ''] ?? self::getStatuses();
        return in_array($t, $targets, true);
    }

    /**
     * Map legacy statuses to the new simplified model
     */
    public static function normalizeStatus(?string $status): ?string
    {
        if ($status === null) {
            return null;
        }
        $status = strtolower(trim($status));
        switch ($status) {
            case 'new':
            case 'open':
                return self::STATUS_NEW;
            case 'in_progress':
            case 'working': // legacy
            case 'inprogress': // alias
                return self::STATUS_IN_PROGRESS;
            case 'waiting_customer':
                return self::STATUS_WAITING;
            case 'resolved':
            case 'closed':
                return self::STATUS_DONE;
            case 'waiting':
            case 'done':
                return $status;
            default:
                return $status;
        }
    }

    /**
     * Validate ticket data
     *
     * @return array Array of validation errors
     */
    public function validate(): array
    {
        $errors = [];

        // Validate title
        if (empty($this->getTitle())) {
            $errors['title'] = 'Title is required';
        } elseif (strlen($this->getTitle()) > 255) {
            $errors['title'] = 'Title must be 255 characters or less';
        }

        // Validate description
        if (empty($this->getDescription())) {
            $errors['description'] = 'Description is required';
        }

        // Validate customer email
        if (empty($this->getCustomerEmail())) {
            $errors['customerEmail'] = 'Customer email is required';
        } elseif (!filter_var($this->getCustomerEmail(), FILTER_VALIDATE_EMAIL)) {
            $errors['customerEmail'] = 'Invalid email format';
        }

        // Validate customer name
        if (empty($this->getCustomerName())) {
            $errors['customerName'] = 'Customer name is required';
        }

        // Validate category — categories are dynamic rows now, so the
        // entity can only enforce the key shape; membership/enabled checks
        // live in TicketCategoryService (write-path trust boundary).
        $category = (string) $this->getCategory();
        if ($category === '' || preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/', $category) !== 1) {
            $errors['category'] = 'Invalid category';
        }

        // Validate priority
        if (!in_array($this->getPriority(), self::getPriorities())) {
            $errors['priority'] = 'Invalid priority';
        }

        // Validate status — custom statuses are registry-backed; entity enforces key shape only.
        $status = (string)$this->getStatus();
        if ($status === '' || strlen($status) > 32 || preg_match('/^[a-z0-9]+(_[a-z0-9]+)*$/', $status) !== 1) {
            $errors['status'] = 'Invalid status';
        }

        // Geo pair: both null or both set, in-range (lat=0/lng=0 is valid —
        // never test presence by falsiness).
        $geoLat = $this->getGeoLat();
        $geoLng = $this->getGeoLng();
        if (($geoLat === null) !== ($geoLng === null)) {
            $errors['geo'] = 'Geo coordinates must be set as a pair';
        } elseif ($geoLat !== null && ($geoLat < -90.0 || $geoLat > 90.0)) {
            $errors['geoLat'] = 'Latitude out of range';
        } elseif ($geoLng !== null && ($geoLng < -180.0 || $geoLng > 180.0)) {
            $errors['geoLng'] = 'Longitude out of range';
        }

        return $errors;
    }

    /**
     * Check if ticket data is valid
     *
     * @return bool
     */
    public function isValid(): bool
    {
        return empty($this->validate());
    }

    /**
     * Generate a unique ticket number
     *
     * @return string
     */
    public static function generateTicketNumber(): string
    {
        $date = date('Ymd');
        // CSPRNG: better uniqueness under concurrent creates than rand().
        $random = str_pad((string)random_int(0, 99999), 5, '0', STR_PAD_LEFT);
        return 'HD-' . $date . '-' . $random;
    }
}
