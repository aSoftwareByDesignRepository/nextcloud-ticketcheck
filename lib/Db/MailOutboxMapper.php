<?php

declare(strict_types=1);

/**
 * Passwordless guest portal (spec: passwordless-guests-2026-11 §10.1).
 *
 * @copyright Copyright (c) 2026, Nextcloud GmbH
 * @license AGPL-3.0-or-later
 */

namespace OCA\Ticketcheck\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\IDBConnection;

/** @template-extends QBMapper<MailOutbox> */
class MailOutboxMapper extends QBMapper
{
    public function __construct(IDBConnection $db)
    {
        parent::__construct($db, 'helpdesk_mail_outbox', MailOutbox::class);
    }

    public function find(int $id): ?MailOutbox
    {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from($this->getTableName())
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($id)));
        try {
            return $this->findEntity($qb);
        } catch (DoesNotExistException) {
            return null;
        }
    }

    public function findByIdempotencyKey(string $key): ?MailOutbox
    {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from($this->getTableName())
            ->where($qb->expr()->eq('idempotency_key', $qb->createNamedParameter($key)));
        try {
            return $this->findEntity($qb);
        } catch (DoesNotExistException) {
            return null;
        }
    }

    /** Prefix of durable customer-mail rows (W4 PM-07). */
    public const CUSTOMER_MAIL_KEY_PREFIX = 'custmail:';

    /**
     * Due 'pending' rows + 'sending' rows with expired lease (dead worker).
     *
     * @param ?list<string> $onlyTemplates  restrict to these template keys
     * @param list<string> $excludeTemplates  skip these template keys
     */
    public function dueBatch(int $limit = 50, ?array $onlyTemplates = null, array $excludeTemplates = []): array
    {
        $qb = $this->db->getQueryBuilder();
        $now = new \DateTime();
        $due = $qb->expr()->orX(
            $qb->expr()->isNull('next_try_at'),
            $qb->expr()->lte('next_try_at', $qb->createNamedParameter($now, 'datetime'))
        );
        $qb->select('*')->from($this->getTableName())
            ->where($qb->expr()->orX(
                $qb->expr()->andX(
                    $qb->expr()->eq('status', $qb->createNamedParameter('pending')),
                    $qb->expr()->lt('attempts', $qb->createNamedParameter(5)),
                    $due
                ),
                $qb->expr()->andX(
                    $qb->expr()->eq('status', $qb->createNamedParameter('sending')),
                    $qb->expr()->lte('next_try_at', $qb->createNamedParameter($now, 'datetime'))
                )
            ))
            ->orderBy('id', 'ASC')
            ->setMaxResults($limit);
        if ($onlyTemplates !== null && $onlyTemplates !== []) {
            $qb->andWhere($qb->expr()->in(
                'template',
                $qb->createNamedParameter($onlyTemplates, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_STR_ARRAY)
            ));
        }
        if ($excludeTemplates !== []) {
            $qb->andWhere($qb->expr()->notIn(
                'template',
                $qb->createNamedParameter($excludeTemplates, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_STR_ARRAY)
            ));
        }
        return $this->findEntities($qb);
    }

    /** Atomic lease claim — true iff this worker won the row. */
    public function claim(int $id, \DateTime $lease): bool
    {
        $qb = $this->db->getQueryBuilder();
        $now = new \DateTime();
        $due = $qb->expr()->orX(
            $qb->expr()->isNull('next_try_at'),
            $qb->expr()->lte('next_try_at', $qb->createNamedParameter($now, 'datetime'))
        );
        $qb->update('helpdesk_mail_outbox')
            ->set('status', $qb->createNamedParameter('sending'))
            ->set('next_try_at', $qb->createNamedParameter($lease, 'datetime'))
            ->set('attempts', $qb->createFunction('attempts + 1'))
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($id)))
            ->andWhere($qb->expr()->orX(
                $qb->expr()->andX(
                    $qb->expr()->eq('status', $qb->createNamedParameter('pending')),
                    $qb->expr()->lt('attempts', $qb->createNamedParameter(5)),
                    $due
                ),
                $qb->expr()->andX(
                    $qb->expr()->eq('status', $qb->createNamedParameter('sending')),
                    $qb->expr()->lte('next_try_at', $qb->createNamedParameter($now, 'datetime'))
                )
            ));
        return $qb->executeStatement() === 1;
    }

    public function markSent(int $id, int $epoch): void
    {
        $qb = $this->db->getQueryBuilder();
        $qb->update('helpdesk_mail_outbox')
            ->set('status', $qb->createNamedParameter('sent'))
            ->set('sent_at', $qb->createNamedParameter(new \DateTime(), 'datetime'))
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($id)))
            ->andWhere($qb->expr()->eq('status', $qb->createNamedParameter('sending')))
            ->andWhere($qb->expr()->eq('attempts', $qb->createNamedParameter($epoch)));
        $qb->executeStatement();
    }

    public function markFailed(int $id, int $epoch, bool $dead, string $errorCode = ''): void
    {
        $qb = $this->db->getQueryBuilder();
        $qb->update('helpdesk_mail_outbox')
            ->set('status', $qb->createNamedParameter($dead ? 'failed' : 'pending'))
            ->set('error_code', $qb->createNamedParameter($errorCode !== '' ? $errorCode : null))
            ->set('next_try_at', $qb->createNamedParameter(
                $dead ? null : new \DateTime('+' . (2 ** $epoch) . ' minutes'), 'datetime'))
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($id)))
            ->andWhere($qb->expr()->eq('status', $qb->createNamedParameter('sending')))
            ->andWhere($qb->expr()->eq('attempts', $qb->createNamedParameter($epoch)));
        $qb->executeStatement();
    }

    /** Sends (queued or sent) to one address within the window — mail cap. */
    public function recentSendCount(string $email, \DateTime $since): int
    {
        $qb = $this->db->getQueryBuilder();
        $qb->select($qb->func()->count('id'))->from($this->getTableName())
            ->where($qb->expr()->eq('to_email', $qb->createNamedParameter($email)))
            ->andWhere($qb->expr()->gte('created_at', $qb->createNamedParameter($since, 'datetime')))
            // Synchronous external-leg ledger rows share this table but are
            // capped per (ticket,address) — they must not eat the per-address
            // portal outbox budget (OTP invites would starve on busy tickets).
            ->andWhere($qb->expr()->notLike(
                'idempotency_key',
                $qb->createNamedParameter(self::EXTERNAL_LEG_KEY_PREFIX . '%')
            ))
            // Durable customer-mail rows also share the table: the guest OTP
            // cap must not starve on them either.
            ->andWhere($qb->expr()->notLike(
                'idempotency_key',
                $qb->createNamedParameter(self::CUSTOMER_MAIL_KEY_PREFIX . '%')
            ));
        return (int)$qb->executeQuery()->fetchOne();
    }

    /**
     * Key prefix for synchronous external-customer-leg ledger rows
     * ('extmail:{ticketId}:{rand}'). Rows are terminal on insert — they
     * never enter the outbox worker's pending/sending lifecycle.
     */
    public const EXTERNAL_LEG_KEY_PREFIX = 'extmail:';

    /**
     * External-leg send attempts to one address on one ticket within the
     * window — the (ticket,address)/hour cap ledger.
     */
    public function recentExternalLegCount(int $ticketId, string $email, \DateTime $since): int
    {
        $qb = $this->db->getQueryBuilder();
        $qb->select($qb->func()->count('id'))->from($this->getTableName())
            ->where($qb->expr()->eq('to_email', $qb->createNamedParameter($email)))
            ->andWhere($qb->expr()->like(
                'idempotency_key',
                $qb->createNamedParameter(self::EXTERNAL_LEG_KEY_PREFIX . $ticketId . ':%')
            ))
            ->andWhere($qb->expr()->gte('created_at', $qb->createNamedParameter($since, 'datetime')));
        return (int)$qb->executeQuery()->fetchOne();
    }

    /**
     * Record one external-leg send attempt for the (ticket,address) cap.
     * The row is a terminal ledger entry (never queued for the worker);
     * retention cleanup treats it like any other completed outbox row.
     */
    public function recordExternalLegSend(int $ticketId, string $email): ?int
    {
        $row = new MailOutbox();
        $row->setIdempotencyKey(
            self::EXTERNAL_LEG_KEY_PREFIX . $ticketId . ':' . bin2hex(random_bytes(8))
        );
        $row->setToEmail($email);
        $row->setTemplate('ticket_external');
        $row->setPayload('{}');
        $row->setStatus('sent');
        $row->setAttempts(1);
        $now = new \DateTime();
        $row->setSentAt($now);
        $row->setCreatedAt($now);
        try {
            $saved = $this->insert($row);
        } catch (\OCP\DB\Exception $e) {
            // Random per-attempt key cannot collide by construction; the
            // catch encodes the conflict contract so a future deterministic
            // key degrades to an unledgered attempt, not a raw 500.
            if ($e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                return null;
            }
            throw $e;
        }
        $id = $saved->getId();
        return is_int($id) ? $id : null;
    }

    /** Flip a ledger row to 'failed' when the synchronous send errored. */
    public function markExternalLegFailed(int $rowId): void
    {
        $qb = $this->db->getQueryBuilder();
        $qb->update('helpdesk_mail_outbox')
            ->set('status', $qb->createNamedParameter('failed'))
            ->set('error_code', $qb->createNamedParameter('send_failed'))
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($rowId)));
        $qb->executeStatement();
    }

    /**
     * Prefix for cap-suppressed external-leg events. Deliberately distinct
     * from EXTERNAL_LEG_KEY_PREFIX: drop rows must never count toward the
     * (ticket,address) send cap or the window could never roll.
     */
    public const EXTERNAL_DROP_KEY_PREFIX = 'extdrop:';

    /** Prefix for digest sends — likewise excluded from the send cap. */
    public const EXTERNAL_DIGEST_KEY_PREFIX = 'extdigest:';

    /**
     * Ledger one cap-suppressed external-leg event (NH-03). Status 'capped'
     * keeps it out of every worker queue; retention treats it like 'sent'.
     */
    public function recordExternalLegDrop(int $ticketId, string $email): void
    {
        $row = new MailOutbox();
        $row->setIdempotencyKey(
            self::EXTERNAL_DROP_KEY_PREFIX . $ticketId . ':' . bin2hex(random_bytes(8))
        );
        $row->setToEmail($email);
        $row->setTemplate('ticket_external');
        $row->setPayload('{}');
        $row->setStatus('capped');
        $row->setAttempts(0);
        $row->setCreatedAt(new \DateTime());
        try {
            $this->insert($row);
        } catch (\OCP\DB\Exception $e) {
            // See recordExternalLegSend — random key; a unique hit loses one
            // bookkeeping row, which must never break the send path.
            if ($e->getReason() !== \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                throw $e;
            }
        }
    }

    /**
     * Distinct (ticket,address) pairs with cap-dropped events since $since.
     * The ticket id rides inside the idempotency key ('extdrop:{id}:{rand}').
     *
     * @return list<array{ticket_id: int, email: string}>
     */
    public function cappedExternalLegPairs(\DateTime $since): array
    {
        $qb = $this->db->getQueryBuilder();
        $qb->select('idempotency_key', 'to_email')->from($this->getTableName())
            ->where($qb->expr()->like(
                'idempotency_key',
                $qb->createNamedParameter(self::EXTERNAL_DROP_KEY_PREFIX . '%')
            ))
            ->andWhere($qb->expr()->gte('created_at', $qb->createNamedParameter($since, 'datetime')))
            ->setMaxResults(1000);
        $pairs = [];
        $stmt = $qb->executeQuery();
        while (($r = $stmt->fetch()) !== false) {
            $key = (string)$r['idempotency_key'];
            if (preg_match('/^' . self::EXTERNAL_DROP_KEY_PREFIX . '(\d+):/', $key, $m) !== 1) {
                continue;
            }
            $pairs[(int)$m[1] . ':' . strtolower((string)$r['to_email'])] = [
                'ticket_id' => (int)$m[1],
                'email' => strtolower((string)$r['to_email']),
            ];
        }
        $stmt->closeCursor();
        return array_values($pairs);
    }

    /** Cap-dropped events for one (ticket,address) since $since. */
    public function cappedExternalLegCount(int $ticketId, string $email, \DateTime $since): int
    {
        $qb = $this->db->getQueryBuilder();
        $qb->select($qb->func()->count('id'))->from($this->getTableName())
            ->where($qb->expr()->eq('to_email', $qb->createNamedParameter($email)))
            ->andWhere($qb->expr()->like(
                'idempotency_key',
                $qb->createNamedParameter(self::EXTERNAL_DROP_KEY_PREFIX . $ticketId . ':%')
            ))
            ->andWhere($qb->expr()->gte('created_at', $qb->createNamedParameter($since, 'datetime')));
        return (int)$qb->executeQuery()->fetchOne();
    }

    /** Last digest send time for one (ticket,address), or null. */
    public function lastExternalDigestTime(int $ticketId, string $email): ?\DateTime
    {
        $qb = $this->db->getQueryBuilder();
        $qb->select($qb->func()->max('created_at'))->from($this->getTableName())
            ->where($qb->expr()->eq('to_email', $qb->createNamedParameter($email)))
            ->andWhere($qb->expr()->like(
                'idempotency_key',
                $qb->createNamedParameter(self::EXTERNAL_DIGEST_KEY_PREFIX . $ticketId . ':%')
            ));
        $v = $qb->executeQuery()->fetchOne();
        return is_string($v) && $v !== '' ? new \DateTime($v) : null;
    }

    /**
     * Ledger one digest send (dedupe anchor; excluded from the send cap).
     * The key is deterministic per (ticket,address,hour bucket) so the
     * hd_mbox_idem_uq unique index serialises racing senders at the write
     * boundary — the service-level lastExternalDigestTime check is only a
     * fast-path and cannot close the check-then-act race on its own.
     *
     * @return int|false|null row id, false when the unique index deduped
     * (a concurrent sender already ledgered this hour), null when the
     * insert yielded no int id
     */
    public function recordExternalLegDigest(int $ticketId, string $email): int|false|null
    {
        $row = new MailOutbox();
        $row->setIdempotencyKey(
            self::EXTERNAL_DIGEST_KEY_PREFIX . $ticketId . ':'
            . substr(hash('sha256', strtolower(trim($email))), 0, 32) . ':'
            . (new \DateTime())->format('YmdH')
        );
        $row->setToEmail($email);
        $row->setTemplate('ticket_external_digest');
        $row->setPayload('{}');
        $row->setStatus('sent');
        $row->setAttempts(1);
        $now = new \DateTime();
        $row->setSentAt($now);
        $row->setCreatedAt($now);
        try {
            $saved = $this->insert($row);
        } catch (\OCP\DB\Exception $e) {
            if ($e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                return false;
            }
            throw $e;
        }
        $id = $saved->getId();
        return is_int($id) ? $id : null;
    }

    /** Rows of one template sent to one address since $since (OTP/device caps). */
    public function countByTemplateForAddress(string $template, string $email, \DateTime $since): int
    {
        $qb = $this->db->getQueryBuilder();
        $qb->select($qb->func()->count('id'))->from($this->getTableName())
            ->where($qb->expr()->eq('template', $qb->createNamedParameter($template)))
            ->andWhere($qb->expr()->eq('to_email', $qb->createNamedParameter(strtolower(trim($email)))))
            ->andWhere($qb->expr()->gte('created_at', $qb->createNamedParameter($since, 'datetime')));
        return (int)$qb->executeQuery()->fetchOne();
    }

    /** @param list<string> $excludeTemplates */
    public function countPending(array $excludeTemplates = []): int
    {
        $qb = $this->db->getQueryBuilder();
        $qb->select($qb->func()->count('id'))->from($this->getTableName())
            ->where($qb->expr()->eq('status', $qb->createNamedParameter('pending')));
        if ($excludeTemplates !== []) {
            $qb->andWhere($qb->expr()->notIn(
                'template',
                $qb->createNamedParameter($excludeTemplates, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_STR_ARRAY)
            ));
        }
        return (int)$qb->executeQuery()->fetchOne();
    }

    /**
     * Cancel every still-pending row whose idempotency key starts with the
     * prefix (ticket deletion). Leased 'sending' rows are left to the worker,
     * which re-checks the ticket before sending (follow-up F-04).
     */
    public function cancelPendingByKeyPrefix(string $prefix): int
    {
        $qb = $this->db->getQueryBuilder();
        $qb->update('helpdesk_mail_outbox')
            ->set('status', $qb->createNamedParameter('cancelled'))
            ->where($qb->expr()->eq('status', $qb->createNamedParameter('pending')))
            ->andWhere($qb->expr()->like(
                'idempotency_key',
                $qb->createNamedParameter($prefix . '%')
            ));
        return $qb->executeStatement();
    }

    /** Latest outbox row for one address (diagnostics; never exposes payload). */
    public function lastForEmail(string $email): ?MailOutbox
    {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from($this->getTableName())
            ->where($qb->expr()->eq('to_email', $qb->createNamedParameter($email)))
            ->orderBy('id', 'DESC')->setMaxResults(1);
        try {
            return $this->findEntity($qb);
        } catch (DoesNotExistException) {
            return null;
        }
    }

    public function deleteSentOlderThan(\DateTime $cutoff, string $status): int
    {
        $qb = $this->db->getQueryBuilder();
        $qb->delete($this->getTableName())
            ->where($qb->expr()->eq('status', $qb->createNamedParameter($status)))
            ->andWhere($qb->expr()->lt('created_at', $qb->createNamedParameter($cutoff, 'datetime')));
        return $qb->executeStatement();
    }

    /** @param list<string> $keys */
    public function deleteByIdentityKeys(array $keys): void
    {
        if ($keys === []) {
            return;
        }
        $qb = $this->db->getQueryBuilder();
        $qb->delete($this->getTableName())
            ->where($qb->expr()->in('idempotency_key', $qb->createNamedParameter($keys, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_STR_ARRAY)));
        $qb->executeStatement();
    }

    /**
     * External-leg send attempts to one address across ALL tickets within
     * the window (PM-06). The per-ticket cap is multiplied by ticket count;
     * this is the attacker-uncontrollable dimension. Ledger rows share the
     * table, so only 'extmail:' keys count (drops/digests must not).
     */
    public function recentAddressSendCount(string $email, \DateTime $since): int
    {
        $qb = $this->db->getQueryBuilder();
        $qb->select($qb->func()->count('id'))->from($this->getTableName())
            ->where($qb->expr()->eq('to_email', $qb->createNamedParameter($email)))
            ->andWhere($qb->expr()->like(
                'idempotency_key',
                $qb->createNamedParameter(self::EXTERNAL_LEG_KEY_PREFIX . '%')
            ))
            ->andWhere($qb->expr()->gte('created_at', $qb->createNamedParameter($since, 'datetime')));
        return (int)$qb->executeQuery()->fetchOne();
    }

    /**
     * Ledger one address-level cap drop (never counts toward any cap).
     * The stored address is only ever rendered hashed in the admin list.
     */
    public function recordAddressCapDrop(string $email): void
    {
        $row = new MailOutbox();
        $row->setIdempotencyKey(
            'extdropaddr:' . substr(hash('sha256', strtolower(trim($email))), 0, 32) . ':'
            . bin2hex(random_bytes(6))
        );
        $row->setToEmail(strtolower(trim($email)));
        $row->setTemplate('ticket_external');
        $row->setPayload('{}');
        $row->setStatus('capped');
        $row->setAttempts(0);
        $row->setCreatedAt(new \DateTime());
        try {
            $this->insert($row);
        } catch (\OCP\DB\Exception $e) {
            // Bookkeeping must never break the send path.
            if ($e->getReason() !== \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                throw $e;
            }
        }
    }

    /**
     * Customer-mail row whose serialized envelope carries the Message-ID
     * (DSN correlation). Wildcards in the id are escaped; only `custmail:`
     * rows are searched.
     */
    public function findByPayloadMessageId(string $messageId): ?MailOutbox
    {
        $messageId = trim($messageId, "<> \t");
        if ($messageId === '' || preg_match('/^[A-Za-z0-9.+@_-]{1,512}$/', $messageId) !== 1) {
            return null;
        }
        $needle = '%"messageId":"' . addcslashes($messageId, '\\%_') . '"%';
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from($this->getTableName())
            ->where($qb->expr()->like('idempotency_key', $qb->createNamedParameter(self::CUSTOMER_MAIL_KEY_PREFIX . '%')))
            ->andWhere($qb->expr()->like('payload', $qb->createNamedParameter($needle)))
            ->orderBy('id', 'DESC')
            ->setMaxResults(1);
        try {
            return $this->findEntity($qb);
        } catch (DoesNotExistException) {
            return null;
        }
    }

    /** Most recent sent customer-mail row for an address (bounce fallback). */
    public function findLatestSentForAddress(string $email): ?MailOutbox
    {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from($this->getTableName())
            ->where($qb->expr()->eq('to_email', $qb->createNamedParameter(strtolower(trim($email)))))
            ->andWhere($qb->expr()->eq('status', $qb->createNamedParameter('sent')))
            ->orderBy('id', 'DESC')
            ->setMaxResults(1);
        try {
            return $this->findEntity($qb);
        } catch (DoesNotExistException) {
            return null;
        }
    }

    public function markBounced(int $id, string $errorCode): void
    {
        $qb = $this->db->getQueryBuilder();
        $qb->update('helpdesk_mail_outbox')
            ->set('status', $qb->createNamedParameter('bounced'))
            ->set('error_code', $qb->createNamedParameter($errorCode))
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($id)))
            ->andWhere($qb->expr()->notIn('status', $qb->createNamedParameter(['bounced', 'cancelled'], \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_STR_ARRAY)));
        $qb->executeStatement();
    }

    /** Ledger a hard bounce that has no matching queued row. */
    public function recordBounce(string $email, string $detail): void
    {
        $row = new MailOutbox();
        $row->setIdempotencyKey('bounce:' . substr(hash('sha256', strtolower($email)), 0, 32) . ':' . bin2hex(random_bytes(6)));
        $row->setToEmail(strtolower(trim($email)));
        $row->setTemplate('bounce');
        $row->setPayload('{}');
        $row->setStatus('bounced');
        $row->setAttempts(0);
        $row->setErrorCode($detail !== '' ? substr($detail, 0, 64) : 'bounced');
        $row->setCreatedAt(new \DateTime());
        try {
            $this->insert($row);
        } catch (\OCP\DB\Exception $e) {
            // Bounce bookkeeping is random-keyed and must never break the DSN
            // path; a collision loses one ledger row rather than surfacing a
            // raw database failure.
            if ($e->getReason() !== \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                throw $e;
            }
        }
    }

    public function countBouncedForAddress(string $email): int
    {
        $qb = $this->db->getQueryBuilder();
        $qb->select($qb->func()->count('id'))->from($this->getTableName())
            ->where($qb->expr()->eq('to_email', $qb->createNamedParameter(strtolower(trim($email)))))
            ->andWhere($qb->expr()->eq('status', $qb->createNamedParameter('bounced')));
        return (int)$qb->executeQuery()->fetchOne();
    }

    /** Newest rows for the mail diagnostics page (never exposes payload). @return list<MailOutbox> */
    public function findRecentForDiagnostics(int $limit): array
    {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from($this->getTableName())
            ->orderBy('id', 'DESC')
            ->setMaxResults($limit);
        return $this->findEntities($qb);
    }

    public function countByStatus(string $status): int
    {
        $qb = $this->db->getQueryBuilder();
        $qb->select($qb->func()->count('id'))->from($this->getTableName())
            ->where($qb->expr()->eq('status', $qb->createNamedParameter($status)));
        return (int)$qb->executeQuery()->fetchOne();
    }

    /** @return list<MailOutbox> */
    public function findAll(): array
    {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from($this->getTableName())->orderBy('id', 'ASC');
        return $this->findEntities($qb);
    }

    /** Whether the underlying connection is inside a transaction. */
    public function inTransaction(): bool
    {
        return $this->db->inTransaction();
    }

    public function beginTransaction(): void
    {
        $this->db->beginTransaction();
    }

    public function commit(): void
    {
        $this->db->commit();
    }

    public function rollBack(): void
    {
        $this->db->rollBack();
    }

    /**
     * Insert one exact outbound-mail edge reservation unless its deterministic
     * key already exists. Returns true only for the racer that created the row.
     */
    public function insertOutboundBudgetEvent(string $key, string $payload, string $now): bool
    {
        return $this->db->insertIgnoreConflict($this->getTableName(), [
            'idempotency_key' => $key,
            'to_email' => '-',
            'template' => 'outbound_mail_event',
            'payload' => $payload,
            'status' => 'sent',
            'attempts' => 1,
            'sent_at' => null,
            'created_at' => $now,
        ]) === 1;
    }

    /**
     * Atomically consume one exact-edge reservation immediately before SMTP.
     * The row remains as the durable dedupe fence, but only the first worker
     * can move it out of the unconsumed state. A definite pre-dispatch SMTP
     * failure deletes the row through release(), so a later honest retry can
     * reserve and consume it again; a crash or bookkeeping failure after the
     * SMTP side effect can never reuse it for a duplicate send.
     */
    public function consumeOutboundBudgetEvent(string $key): bool
    {
        $qb = $this->db->getQueryBuilder();
        $qb->update('helpdesk_mail_outbox')
            ->set('sent_at', $qb->createNamedParameter(new \DateTime(), 'datetime'))
            ->where($qb->expr()->eq('idempotency_key', $qb->createNamedParameter($key)))
            ->andWhere($qb->expr()->eq('template', $qb->createNamedParameter('outbound_mail_event')))
            ->andWhere($qb->expr()->isNull('sent_at'));
        return $qb->executeStatement() === 1;
    }

    /**
     * Increment one outbound budget counter only while below its limit.
     * `attempts` is the durable count for these `outbound_mail_budget` rows;
     * the conditional predicate is the atomic cap fence on every supported DB.
     */
    public function incrementOutboundBudgetCounterWithinLimit(string $key, string $payload, int $limit, string $now): bool
    {
        $incrementExisting = function () use ($key, $limit, $now): bool {
            $qb = $this->db->getQueryBuilder();
            $qb->update('helpdesk_mail_outbox')
                ->set('attempts', $qb->createFunction('attempts + 1'))
                ->set('sent_at', $qb->createNamedParameter($now))
                ->where($qb->expr()->eq('idempotency_key', $qb->createNamedParameter($key)))
                ->andWhere($qb->expr()->eq('template', $qb->createNamedParameter('outbound_mail_budget')))
                ->andWhere($qb->expr()->lt('attempts', $qb->createNamedParameter($limit, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
            return $qb->executeStatement() === 1;
        };

        if ($incrementExisting()) {
            return true;
        }
        $inserted = $this->db->insertIgnoreConflict($this->getTableName(), [
            'idempotency_key' => $key,
            'to_email' => '-',
            'template' => 'outbound_mail_budget',
            'payload' => $payload,
            'status' => 'sent',
            'attempts' => 1,
            'sent_at' => $now,
            'created_at' => $now,
        ]);
        if ($inserted === 1) {
            return true;
        }
        // A concurrent creator won the insert race; retry the conditional
        // increment once against the now-visible row.
        return $incrementExisting();
    }

    /** Return one counter slot after a definite SMTP failure (never below zero). */
    public function decrementOutboundBudgetCounter(string $key): void
    {
        $qb = $this->db->getQueryBuilder();
        $qb->update('helpdesk_mail_outbox')
            ->set('attempts', $qb->createFunction('attempts - 1'))
            ->where($qb->expr()->eq('idempotency_key', $qb->createNamedParameter($key)))
            ->andWhere($qb->expr()->eq('template', $qb->createNamedParameter('outbound_mail_budget')))
            ->andWhere($qb->expr()->gt('attempts', $qb->createNamedParameter(0, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
        $qb->executeStatement();
    }

    /**
     * Delete one exact-edge reservation row; deliberately refuses non-guard keys.
     * Returns true only for the racer that actually removed the row — release
     * uses this as the atomic exactly-once fence for counter refunds.
     */
    public function deleteOutboundBudgetEvent(string $key): bool
    {
        $qb = $this->db->getQueryBuilder();
        $qb->delete($this->getTableName())
            ->where($qb->expr()->eq('idempotency_key', $qb->createNamedParameter($key)))
            ->andWhere($qb->expr()->eq('template', $qb->createNamedParameter('outbound_mail_event')));
        return $qb->executeStatement() === 1;
    }

    /** @return list<MailOutbox> */
    public function findPendingByKeyPrefix(string $prefix): array
    {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from($this->getTableName())
            ->where($qb->expr()->eq('status', $qb->createNamedParameter('pending')))
            ->andWhere($qb->expr()->like('idempotency_key', $qb->createNamedParameter($prefix . '%')));
        return $this->findEntities($qb);
    }

    /**
     * Re-key a terminally failed customer-mail row so its deterministic edge
     * key no longer blocks an explicit later retry, while preserving the row
     * itself as audit/retention evidence.
     */
    public function rekeyTerminalCustomerRow(int $id, string $replacementKey): bool
    {
        $qb = $this->db->getQueryBuilder();
        $qb->update('helpdesk_mail_outbox')
            ->set('idempotency_key', $qb->createNamedParameter($replacementKey))
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($id)))
            ->andWhere($qb->expr()->eq('template', $qb->createNamedParameter('customer_mail')))
            ->andWhere($qb->expr()->eq('status', $qb->createNamedParameter('failed')));
        try {
            return $qb->executeStatement() === 1;
        } catch (\OCP\DB\Exception $e) {
            // Re-keying is terminal-row bookkeeping after the unique key has
            // already done its delivery-dedupe job. A random replacement-key
            // collision leaves the failed row under its old key instead of
            // turning janitorial mail metadata into a workflow error.
            if ($e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                return false;
            }
            throw $e;
        }
    }

}
