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
    ) {
    }

    /**
     * Queue a guest mail. Idempotent on $key — a second call with the same
     * key is a no-op (S3 announce, OTP re-send dedup). Returns the row id
     * or null when dropped (cap/dupe/invalid address — never throws).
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
        } catch (\OCP\DB\Exception $ex) {
            if ($ex->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                return null; // raced enqueue — unique key kept one row
            }
            throw $ex;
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
            try {
                $payload = json_decode((string)($mail->getPayload() ?? '{}'), true);
                $payload = is_array($payload) ? $payload : [];
                [$subject, $text] = $this->render((string)$mail->getTemplate(), $payload, (string)($payload['locale'] ?? ''));
                $message = $this->mailer->createMessage();
                $message->setTo([(string)$mail->getToEmail() => '']);
                $message->setSubject($subject);
                $message->setPlainBody($text);
                $this->mailer->send($message);
                $this->outbox->markSent($id, $epoch);
                $result['sent']++;
            } catch (\Throwable $e) {
                $this->logger->warning('guest outbox send failed: ' . $e->getMessage(), ['app' => 'ticketcheck']);
                $this->outbox->markFailed($id, $epoch, $epoch >= 5, 'send_error');
                $result['deferred']++;
            }
        }
        return $result;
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
            ? "\n\n" . $l->t('portal_new_device_body_suppressed', [(string)$suppressed])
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
                sprintf("%s\n\n%s",
                    $l->t('portal_new_device_body_intro', [(string)($payload['display_name'] ?? '')]),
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
