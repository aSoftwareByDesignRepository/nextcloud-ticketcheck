<?php

declare(strict_types=1);

/**
 * Guest mail outbox (spec D-T08, MH-T12, NN-T10).
 * All OTP/invite/migration mail is queued here with an idempotency key and
 * drained by PortalMailOutboxJob (or the post-response OTP drain hook).
 * No IMailer::send happens inside a request lifecycle.
 *
 * @copyright Copyright (c) 2026, Nextcloud GmbH
 * @license AGPL-3.0-or-later
 */

namespace OCA\Ticketcheck\Service;

use OCA\Ticketcheck\Db\MailOutbox;
use OCA\Ticketcheck\Db\MailOutboxMapper;
use OCA\Ticketcheck\Db\PortalOtpMapper;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Mail\IMailer;
use OCP\L10N\IFactory;
use Psr\Log\LoggerInterface;

class GuestMailOutboxService
{
    public const TPL_OTP = 'otp_login';
    public const TPL_INVITE = 'guest_invite';
    public const TPL_ANNOUNCE = 'migration_announce';
    public const TPL_NEW_DEVICE = 'new_device_notice';
    public const TPL_EMAIL_CHANGED = 'email_changed_notice';

    private const PER_EMAIL_HOURLY_CAP = 5;
    private const PENDING_CAP = 10000;

    /** PM-10: sign-in-link resends per address per rolling hour. */
    public const OTP_RESEND_HOURLY_CAP_DEFAULT = 3;
    /** PM-10: new-device notices per identity per day. */
    public const NEW_DEVICE_DAILY_CAP_DEFAULT = 2;

    private readonly OutboundMailBudgetService $outboundMailBudget;
    private readonly ?PortalActorResolver $actorResolver;

    public function __construct(
        private readonly MailOutboxMapper $outbox,
        private readonly PortalOtpMapper $otps,
        private readonly IMailer $mailer,
        private readonly IFactory $l10nFactory,
        private readonly IDBConnection $db,
        private readonly LoggerInterface $logger,
        // Required (no default — ticketcheck DI lesson 2026-12-11): the
        // whitelabel brand footer (MH-01) reads the configured sender brand
        // from here; an optional param could be silently omitted by a
        // factory and the footer would vanish without error.
        private readonly IConfig $config,
        ?OutboundMailBudgetService $outboundMailBudget = null,
        ?PortalActorResolver $actorResolver = null,
    ) {
        $this->outboundMailBudget = $outboundMailBudget ?? new OutboundMailBudgetService($outbox, $logger);
        $this->actorResolver = $actorResolver;
    }

    /**
     * Queue a guest mail. Idempotent on $key — a second call with the same
     * key is a no-op (S3 announce, OTP re-send dedup). Returns the row id
     * or null when dropped (cap/dupe/invalid address/budget — mail failure
     * never escapes into the surrounding login or administration workflow).
     *
     * Every row also carries a durable outbound-mail reservation. The actor
     * is captured at queue time, while the drain re-proves the reservation
     * immediately before SMTP instead of trusting process memory.
     */
    public function enqueue(string $key, string $to, string $template, array $payload, bool $capped = true): ?int
    {
        $to = strtolower(trim($to));
        if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return null;
        }
        if ($capped && $this->outbox->recentSendCount($to, new \DateTime('-1 hour')) >= self::PER_EMAIL_HOURLY_CAP) {
            return null;
        }
        // Non-OTP templates drop silently beyond the queue cap (§7 scalability).
        if ($template !== self::TPL_OTP && $this->outbox->countPending([CustomerMailOutboxService::TEMPLATE]) >= self::PENDING_CAP) {
            $this->logger->warning('guest outbox cap reached, dropping ' . $template, ['app' => 'ticketcheck']);
            return null;
        }
        if ($this->outbox->findByIdempotencyKey($key) !== null) {
            return null;
        }

        $budget = $this->budgetContextForEdge($key, $template, $payload);
        $reservationToken = $this->outboundMailBudget->reserve(
            $budget['kind'],
            $budget['actor'],
            $to,
            $budget['dedupeKey'],
            $budget['entityType'],
            $budget['entityId'],
        );
        if ($reservationToken === null) {
            return null;
        }
        $budget['reservationToken'] = $reservationToken;
        $payload['budget'] = $budget;

        $e = new MailOutbox();
        $e->setIdempotencyKey($key);
        $e->setToEmail($to);
        $e->setTemplate($template);
        $e->setPayload(json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}');
        $e->setStatus('pending');
        $e->setAttempts(0);
        $e->setCreatedAt(new \DateTime());
        try {
            $e = $this->outbox->insert($e);
            return (int)$e->getId();
        } catch (\Throwable $ex) {
            // A lost idempotency race or a storage failure suppresses only the
            // mail leg. Never leave a reservation behind for a row that does
            // not exist, and never escalate mail storage into the caller workflow.
            $this->outboundMailBudget->release($reservationToken);
            if (!($ex instanceof \OCP\DB\Exception)
                || $ex->getReason() !== \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                $this->logger->warning('guest outbox enqueue failed; mail suppressed fail-closed', [
                    'app' => 'ticketcheck',
                    'exception' => $ex,
                ]);
            }
            return null;
        }
    }

    /**
     * PM-10: may this address receive another sign-in link this hour? The
     * count is the durable outbox, so a rotated request or session cannot
     * reset it. `0` disables the cap.
     */
    public function otpResendAllowed(string $email): bool
    {
        $cap = (int)$this->config->getAppValue(
            'ticketcheck',
            'portal_otp_resend_hourly_cap',
            (string)self::OTP_RESEND_HOURLY_CAP_DEFAULT,
        );
        if ($cap <= 0) {
            return true;
        }

        return $this->outbox->countByTemplateForAddress(self::TPL_OTP, $email, new \DateTime('-1 hour')) < $cap;
    }

    /**
     * PM-10: new-device notice with a per-identity daily cap and a suppressed
     * rollup - a rotated fingerprint (IP/user-agent) must not mail unbounded.
     * The rollup count rides the next delivered notice, then resets.
     */
    public function enqueueNewDeviceNotice(
        int $identityId,
        string $email,
        string $displayName,
        string $locale,
        string $fingerprint,
    ): ?int {
        $cap = (int)$this->config->getAppValue(
            'ticketcheck',
            'portal_new_device_daily_cap',
            (string)self::NEW_DEVICE_DAILY_CAP_DEFAULT,
        );
        $rollupKey = 'newdev_suppressed:' . $identityId . ':' . (new \DateTime())->format('Ymd');
        $suppressed = (int)$this->config->getAppValue('ticketcheck', $rollupKey, '0');
        if ($cap > 0
            && $this->outbox->countByTemplateForAddress(self::TPL_NEW_DEVICE, $email, new \DateTime('-1 day')) >= $cap
        ) {
            $this->config->setAppValue('ticketcheck', $rollupKey, (string)($suppressed + 1));
            return null;
        }
        $id = $this->enqueue(
            'newdev:' . $identityId . ':' . substr(hash('sha256', $fingerprint), 0, 40),
            $email,
            self::TPL_NEW_DEVICE,
            [
                'display_name' => $displayName,
                'locale' => $locale,
                'suppressed_count' => $suppressed,
            ],
            capped: false,
        );
        if ($id !== null && $suppressed > 0) {
            $this->config->setAppValue('ticketcheck', $rollupKey, '0');
        }

        return $id;
    }

    /**
     * Drain due rows. Safe to call from the background job AND from the
     * post-response OTP hook — claim() fences concurrent workers.
     * Rows without a verifiable durable reservation fail closed before SMTP.
     * @return array{sent:int,failed:int,deferred:int}
     */
    public function drainDue(int $limit = 50): array
    {
        $result = ['sent' => 0, 'failed' => 0, 'deferred' => 0];
        $lease = new \DateTime('+15 minutes');
        foreach ($this->outbox->dueBatch($limit, null, [CustomerMailOutboxService::TEMPLATE]) as $mail) {
            $id = (int)$mail->getId();
            $epoch = (int)$mail->getAttempts() + 1;
            if (!$this->outbox->claim($id, $lease)) {
                continue;
            }
            if ($epoch > 5) {
                $this->outbox->markFailed($id, $epoch, true, 'attempt_cap');
                $result['failed']++;
                continue;
            }

            $payload = json_decode((string)($mail->getPayload() ?? '{}'), true);
            $payload = is_array($payload) ? $payload : [];
            $reservationToken = $this->ensureBudgetReservation($mail, $payload);
            if ($reservationToken === null) {
                // Security wins over delivery for an unproven edge. The original
                // idempotency key remains terminal evidence; a legitimate operator
                // can issue a fresh OTP/invite after the budget window moves.
                $this->outbox->markFailed($id, $epoch, true, 'budget_suppressed');
                $result['failed']++;
                continue;
            }

            $sendCompleted = false;
            try {
                [$subject, $text] = $this->render((string)$mail->getTemplate(), $payload, (string)($payload['locale'] ?? ''));
                $message = $this->mailer->createMessage();
                $message->setTo([(string)$mail->getToEmail() => '']);
                $message->setSubject($subject);
                $message->setPlainBody($text);
                $this->mailer->send($message);
                $sendCompleted = true;
                $this->outbox->markSent($id, $epoch);
                $result['sent']++;
            } catch (\Throwable $e) {
                if (!$sendCompleted) {
                    // A definite pre-dispatch failure consumes no budget. Once the
                    // SMTP call returned success, a bookkeeping error must never
                    // refund the edge and make a duplicate send possible.
                    $this->outboundMailBudget->release($reservationToken);
                }
                $this->logger->warning('guest outbox send failed: ' . $e->getMessage(), ['app' => 'ticketcheck']);
                $this->outbox->markFailed($id, $epoch, $epoch >= 5, 'send_error');
                $result['deferred']++;
            }
        }
        return $result;
    }

    /**
     * Prove the queued edge immediately before dispatch. A missing reservation
     * after a definite failure is re-reserved deterministically; a foreign or
     * mismatched token is never accepted as authorization for this edge.
     *
     * @param array<string,mixed> $payload
     */
    private function ensureBudgetReservation(MailOutbox $mail, array $payload): ?string
    {
        $budget = $payload['budget'] ?? null;
        if (!is_array($budget)) {
            return null;
        }
        $kind = trim((string)($budget['kind'] ?? ''));
        $actor = trim((string)($budget['actor'] ?? ''));
        $dedupeKey = trim((string)($budget['dedupeKey'] ?? ''));
        $entityType = trim((string)($budget['entityType'] ?? '-'));
        $entityId = null;
        if (isset($budget['entityId']) && is_numeric($budget['entityId'])) {
            $candidate = (int)$budget['entityId'];
            $entityId = $candidate > 0 ? $candidate : null;
        }
        if ($kind === '' || $actor === '' || $dedupeKey === '') {
            return null;
        }

        $recipient = strtolower(trim((string)$mail->getToEmail()));
        $expectedToken = OutboundMailBudgetService::eventKeyForHash(OutboundMailBudgetService::eventHash(
            $kind,
            $actor,
            $recipient,
            $dedupeKey,
            $entityType,
            $entityId,
        ));
        $token = trim((string)($budget['reservationToken'] ?? ''));
        if ($token !== '' && !hash_equals($expectedToken, $token)) {
            return null;
        }
        if ($token !== '' && $this->outboundMailBudget->verifyQueued($token)) {
            return $token;
        }

        $reReservedToken = $this->outboundMailBudget->reserve(
            $kind,
            $actor,
            $recipient,
            $dedupeKey,
            $entityType,
            $entityId,
        );
        if ($reReservedToken === null) {
            return null;
        }
        if (!$this->outboundMailBudget->verifyQueued($reReservedToken)) {
            $this->outboundMailBudget->release($reReservedToken);
            return null;
        }
        return $reReservedToken;
    }

    /**
     * Queue-time budget dimensions. Staff/session actors come from the single
     * actor authority; anonymous OTP issuance is explicitly classified instead
     * of becoming an unguarded exemption.
     *
     * @param array<string,mixed> $payload
     * @return array{kind:string,actor:string,dedupeKey:string,entityType:string,entityId:?int}
     */
    private function budgetContextForEdge(string $key, string $template, array $payload): array
    {
        [$entityType, $entityId] = $this->entityForKey($key, $template);
        return [
            'kind' => 'guest_' . $template,
            'actor' => $this->currentActorKey(),
            'dedupeKey' => $this->edgeDedupeKey($key, $template, $payload),
            'entityType' => $entityType,
            'entityId' => $entityId,
        ];
    }

    private function currentActorKey(): string
    {
        try {
            $actor = $this->actorResolver?->currentActor();
            if (is_string($actor) && trim($actor) !== '') {
                return 'actor:' . trim($actor);
            }
        } catch (\Throwable) {
            // Actor-resolution failure must not become an unguarded exemption.
        }
        return 'system:unauthenticated';
    }

    /** @return array{0:string,1:?int} */
    private function entityForKey(string $key, string $template): array
    {
        if (preg_match('/^(?:otp|invite):(\d+)$/', $key, $m) === 1) {
            $otpId = (int)$m[1];
            try {
                $otp = $this->otps->find($otpId);
                $identityId = $otp !== null ? (int)$otp->getIdentityId() : 0;
                if ($identityId > 0) {
                    // Rotating credentials must not rotate out of the entity
                    // budget: every OTP/invite for one portal identity shares
                    // the identity counter even though each credential edge is unique.
                    return ['guest_identity', $identityId];
                }
            } catch (\Throwable) {
                // Fall through to the credential entity; recipient and actor
                // budgets still apply fail-closed.
            }
            return ['portal_otp', $otpId];
        }
        if (preg_match('/^newdev:(\d+):/', $key, $m) === 1
            || preg_match('/^emchg:(\d+):/', $key, $m) === 1
            || preg_match('/^s3-announce:(\d+)$/', $key, $m) === 1) {
            return ['guest_identity', (int)$m[1]];
        }
        return [$template, null];
    }

    /**
     * Stable logical-edge input. OTP/invite/new-device keys already encode the
     * credential or device edge; email-change keys contain a microtime salt, so
     * their recipient-visible content is the stable edge instead.
     *
     * @param array<string,mixed> $payload
     */
    private function edgeDedupeKey(string $key, string $template, array $payload): string
    {
        if (!str_starts_with($key, 'emchg:')) {
            return hash('sha256', $template . "\x1f" . $key);
        }
        unset($payload['budget']);
        $canonical = self::canonicalizeForHash($payload);
        $encoded = json_encode($canonical, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return hash('sha256', $template . "\x1f" . (is_string($encoded) ? $encoded : serialize($canonical)));
    }

    /** @return mixed */
    private static function canonicalizeForHash(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (!array_is_list($value)) {
            ksort($value);
        }
        $out = [];
        foreach ($value as $k => $v) {
            $out[$k] = self::canonicalizeForHash($v);
        }
        return $out;
    }

    /**
     * [subject, plain body] per template — plaintext only (OTP mails must
     * render even when the instance has no HTML template configured).
     * No codes/tokens are ever logged — they only exist inside the payload.
     */
    private function render(string $template, array $payload, string $locale): array
    {
        $l = $this->l10nFactory->get('ticketcheck', $locale !== '' ? $locale : null);
        [$subject, $body] = $this->renderTemplate($template, $payload, $l);
        // Whitelabel Tier-1 brand line (suite/whitelabel-2026-11-05 MH-01):
        // guest mail is the most customer-facing mail there is — when the
        // instance configured a sender brand, it signs the mail. Unset →
        // body unchanged (stock installs see no difference).
        $brand = trim(str_replace(["\r", "\n"], '', (string)($this->config->getAppValue('ticketcheck', 'email_from_name', '') ?? '')));
        if ($brand !== '' && !str_ends_with(rtrim($body), $brand)) {
            $body = rtrim($body) . "\n\n" . $brand . "\n";
        }
        return [$subject, $body];
    }

    /** @return array{0:string,1:string} */
    private function renderTemplate(string $template, array $payload, \OCP\IL10N $l): array
    {
        $suppressed = (int)($payload['suppressed_count'] ?? 0);
        $suppressedLine = $suppressed > 0
            ? $l->t('portal_new_device_body_suppressed', [(string)$suppressed])
            : '';

        return match ($template) {
            self::TPL_OTP => [
                $l->t('portal_otp_subject'),
                sprintf(
                    "%s\n\n%s\n\n%s\n\n%s\n\n%s",
                    $l->t('portal_otp_body_intro'),
                    (string)($payload['code'] ?? ''),
                    $l->t('portal_otp_body_code_hint'),
                    (string)($payload['magic_url'] ?? ''),
                    $l->t('portal_otp_body_outro')
                ),
            ],
            self::TPL_INVITE => [
                $l->t('portal_invite_subject'),
                sprintf(
                    "%s\n\n%s\n\n%s",
                    $l->t('portal_invite_body_intro', [(string)($payload['display_name'] ?? '')]),
                    (string)($payload['magic_url'] ?? ''),
                    $l->t('portal_invite_body_outro')
                ),
            ],
            self::TPL_ANNOUNCE => [
                $l->t('portal_announce_subject'),
                sprintf(
                    "%s\n\n%s\n\n%s",
                    $l->t('portal_announce_body_intro', [(string)($payload['display_name'] ?? '')]),
                    (string)($payload['login_url'] ?? ''),
                    $l->t('portal_announce_body_outro')
                ),
            ],
            self::TPL_NEW_DEVICE => [
                $l->t('portal_new_device_subject'),
                sprintf("%s%s\n\n%s",
                    $l->t('portal_new_device_body_intro', [(string)($payload['display_name'] ?? '')]),
                    $suppressedLine !== '' ? "\n\n" . $suppressedLine : '',
                    $l->t('portal_new_device_body_outro')),
            ],
            self::TPL_EMAIL_CHANGED => [
                $l->t('portal_email_changed_subject'),
                sprintf("%s\n\n%s",
                    $l->t('portal_email_changed_body_intro', [(string)($payload['display_name'] ?? '')]),
                    $l->t('portal_email_changed_body_outro')),
            ],
            default => throw new \InvalidArgumentException('unknown mail template: ' . $template),
        };
    }
}
