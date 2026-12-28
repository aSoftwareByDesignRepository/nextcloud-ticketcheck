<?php

declare(strict_types=1);

/**
 * Mail outbox invariants (spec D-T08, MH-T12): idempotent enqueue,
 * hourly per-address cap, invalid address dropped, no in-request sends.
 */

namespace OCA\Ticketcheck\Tests\Unit\Service;

use OCA\Ticketcheck\Db\MailOutbox;
use OCA\Ticketcheck\Db\MailOutboxMapper;
use OCA\Ticketcheck\Db\PortalOtp;
use OCA\Ticketcheck\Db\PortalOtpMapper;
use OCA\Ticketcheck\Service\CustomerMailOutboxService;
use OCA\Ticketcheck\Service\GuestMailOutboxService;
use OCA\Ticketcheck\Service\OutboundMailBudgetService;
use OCA\Ticketcheck\Service\PortalActorResolver;
use OCP\IDBConnection;
use OCP\L10N\IFactory;
use OCP\Mail\IMailer;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class GuestMailOutboxServiceTest extends TestCase
{
    private function svc(
        MailOutboxMapper $mapper,
        ?\OCP\IConfig $config = null,
        ?OutboundMailBudgetService $budget = null,
        ?LoggerInterface $logger = null,
    ): GuestMailOutboxService {
        return new GuestMailOutboxService(
            $mapper,
            $this->createMock(PortalOtpMapper::class),
            $this->createMock(IMailer::class),
            $this->createMock(IFactory::class),
            $this->createMock(IDBConnection::class),
            $logger ?? $this->createMock(LoggerInterface::class),
            $config ?? $this->createMock(\OCP\IConfig::class),
            $budget ?? $this->allowMailBudget(),
        );
    }

    private function allowMailBudget(): OutboundMailBudgetService
    {
        $budget = $this->createMock(OutboundMailBudgetService::class);
        $budget->method('reserve')->willReturnCallback(static function (
            string $kind,
            string $actorKey,
            string $recipientKey,
            string $dedupeKey,
            string $entityType = '',
            ?int $entityId = null,
        ): string {
            return self::tokenFor($kind, $actorKey, $recipientKey, $dedupeKey, $entityType, $entityId);
        });
        $budget->method('verifyQueued')->willReturn(true);
        return $budget;
    }

    private static function tokenFor(
        string $kind,
        string $actorKey,
        string $recipientKey,
        string $dedupeKey,
        string $entityType = '',
        ?int $entityId = null,
    ): string {
        return OutboundMailBudgetService::eventKeyForHash(OutboundMailBudgetService::eventHash(
            $kind,
            $actorKey,
            $recipientKey,
            $dedupeKey,
            $entityType,
            $entityId,
        ));
    }

    /** @return array{kind:string,actor:string,dedupeKey:string,entityType:string,entityId:int,reservationToken:string} */
    private static function budgetPayload(string $recipient = 'a@b.co', string $dedupeKey = 'test-edge'): array
    {
        $budget = [
            'kind' => 'guest_otp_login',
            'actor' => 'system:unauthenticated',
            'dedupeKey' => $dedupeKey,
            'entityType' => 'portal_otp',
            'entityId' => 1,
        ];
        $budget['reservationToken'] = self::tokenFor(
            $budget['kind'],
            $budget['actor'],
            $recipient,
            $budget['dedupeKey'],
            $budget['entityType'],
            $budget['entityId'],
        );
        return $budget;
    }

    /** @param array<string,string> $store */
    private function configStore(array &$store): \OCP\IConfig
    {
        $config = $this->createMock(\OCP\IConfig::class);
        $config->method('getAppValue')->willReturnCallback(
            static function (string $app, string $key, string $default = '') use (&$store): string {
                return $store[$key] ?? $default;
            }
        );
        $config->method('setAppValue')->willReturnCallback(
            static function (string $app, string $key, string $value) use (&$store): void {
                $store[$key] = $value;
            }
        );
        return $config;
    }

    public function testOtpResendAllowedAtTheHourlyCap(): void
    {
        $mapper = $this->createMock(MailOutboxMapper::class);
        $mapper->method('countByTemplateForAddress')->willReturnCallback(
            static fn (string $t, string $e, \DateTime $since): int => $e === 'capped@b.co' ? 3 : 2
        );
        $store = [];
        $svc = $this->svc($mapper, $this->configStore($store));
        self::assertFalse($svc->otpResendAllowed('capped@b.co'), 'third resend: no more this hour');
        self::assertTrue($svc->otpResendAllowed('ok@b.co'), 'under the cap');
    }

    public function testOtpResendCapZeroDisablesTheLimit(): void
    {
        $mapper = $this->createMock(MailOutboxMapper::class);
        $mapper->expects($this->never())->method('countByTemplateForAddress');
        $store = ['portal_otp_resend_hourly_cap' => '0'];
        self::assertTrue($this->svc($mapper, $this->configStore($store))->otpResendAllowed('a@b.co'));
    }

    public function testNewDeviceNoticeCapIncrementsTheRollupAndResetsOnDelivery(): void
    {
        // PM-10-AC3: 20 rotated fingerprints in a day deliver 2, the rest roll up.
        $store = [];
        $inserts = 0;
        $sentToday = 0;
        $payloads = [];
        $mapper = $this->createMock(MailOutboxMapper::class);
        $mapper->method('countByTemplateForAddress')->willReturnCallback(
            static function (string $template, string $email, \DateTime $since) use (&$sentToday): int {
                return $sentToday;
            }
        );
        $mapper->method('findByIdempotencyKey')->willReturn(null);
        $mapper->method('insert')->willReturnCallback(function (MailOutbox $row) use (&$inserts, &$sentToday, &$payloads): MailOutbox {
            $inserts++;
            $sentToday++;
            $payloads[] = json_decode((string)$row->getPayload(), true);
            $row->setId(100 + $inserts);
            return $row;
        });
        $svc = $this->svc($mapper, $this->configStore($store));
        $rollupKey = 'newdev_suppressed:7:' . (new \DateTime())->format('Ymd');

        for ($i = 0; $i < 20; $i++) {
            $svc->enqueueNewDeviceNotice(7, 'g@b.co', 'Guest', 'en', 'fp-' . $i);
        }

        self::assertSame(2, $inserts, 'only two notices delivered');
        self::assertSame('18', $store[$rollupKey] ?? null, 'the rolled-up count');
        self::assertSame(0, $payloads[0]['suppressed_count'] ?? null);
        self::assertSame(0, $payloads[1]['suppressed_count'] ?? null);

        // Next day's budget: the rollup rides the next delivered notice, then resets.
        $sentToday = 0;
        $svc->enqueueNewDeviceNotice(7, 'g@b.co', 'Guest', 'en', 'fp-next-day');
        self::assertSame(18, $payloads[2]['suppressed_count'] ?? null);
        self::assertSame('0', $store[$rollupKey] ?? null);
    }

    public function testNewDeviceRollupIsRenderedInTheDeliveredNotice(): void
    {
        $dedupeKey = hash('sha256', GuestMailOutboxService::TPL_NEW_DEVICE . "\x1f" . 'newdev:7:test-device');
        $budget = [
            'kind' => 'guest_new_device',
            'actor' => 'system:unauthenticated',
            'dedupeKey' => $dedupeKey,
            'entityType' => 'guest_identity',
            'entityId' => 7,
        ];
        $budget['reservationToken'] = self::tokenFor(
            $budget['kind'],
            $budget['actor'],
            'a@b.co',
            $budget['dedupeKey'],
            $budget['entityType'],
            $budget['entityId'],
        );
        $row = new MailOutbox();
        $row->setId(93);
        $row->setToEmail('a@b.co');
        $row->setTemplate(GuestMailOutboxService::TPL_NEW_DEVICE);
        $row->setPayload(json_encode([
            'display_name' => 'Guest',
            'locale' => 'en',
            'suppressed_count' => 3,
            'budget' => $budget,
        ]) ?: '{}');
        $row->setAttempts(0);
        $row->setStatus('pending');

        $l = $this->createMock(\OCP\IL10N::class);
        $l->method('t')->willReturnCallback(
            static function (string $text, array $parameters = []): string {
                if ($text === 'portal_new_device_body_suppressed') {
                    $text = 'Additional new-device notifications were not sent today: %s.';
                }
                if ($text === 'portal_new_device_body_outro') {
                    $text = 'If this was not you, contact your helpdesk administrator immediately.';
                }
                return $parameters === [] ? $text : vsprintf($text, $parameters);
            }
        );
        $l10n = $this->createMock(IFactory::class);
        $l10n->method('get')->willReturn($l);
        $body = null;
        $message = $this->createMock(\OCP\Mail\IMessage::class);
        $message->method('setPlainBody')->willReturnCallback(
            static function (string $text) use (&$body, $message): \OCP\Mail\IMessage {
                $body = $text;
                return $message;
            }
        );
        $mapper = $this->createMock(MailOutboxMapper::class);
        $mapper->method('dueBatch')->willReturn([$row]);
        $mapper->method('claim')->willReturn(true);
        $mapper->expects($this->once())->method('markSent')->with(93, 1);
        $mailer = $this->createMock(IMailer::class);
        $mailer->method('createMessage')->willReturn($message);
        $mailer->expects($this->once())->method('send');
        $svc = new GuestMailOutboxService(
            $mapper,
            $this->createMock(PortalOtpMapper::class),
            $mailer,
            $l10n,
            $this->createMock(IDBConnection::class),
            $this->createMock(LoggerInterface::class),
            $this->createMock(\OCP\IConfig::class),
            $this->allowMailBudget(),
        );

        self::assertSame(1, $svc->drainDue()['sent']);
        self::assertIsString($body);
        self::assertStringContainsString('Additional new-device notifications were not sent today: 3.', $body);
        self::assertStringContainsString('If this was not you, contact your helpdesk administrator immediately.', $body);
        self::assertStringNotContainsString('sign-in attempts', $body);
        self::assertLessThan(
            strpos($body, 'If this was not you, contact your helpdesk administrator immediately.'),
            strpos($body, 'Additional new-device notifications were not sent today: 3.'),
        );
    }

    public function testEnqueueIsIdempotentOnKey(): void
    {
        $existing = new MailOutbox();
        $existing->setId(5);
        $mapper = $this->createMock(MailOutboxMapper::class);
        $mapper->method('findByIdempotencyKey')->with('otp:1')->willReturn($existing);
        $mapper->expects($this->never())->method('insert');
        self::assertNull($this->svc($mapper)->enqueue('otp:1', 'a@b.co', 'otp_login', ['code' => '123456']));
    }

    public function testEnqueueRejectsInvalidEmail(): void
    {
        $mapper = $this->createMock(MailOutboxMapper::class);
        $mapper->expects($this->never())->method('insert');
        $svc = $this->svc($mapper);
        self::assertNull($svc->enqueue('k1', 'not-an-email', 'otp_login', []));
        self::assertNull($svc->enqueue('k2', '', 'otp_login', []));
    }

    public function testHourlyCapDropsMail(): void
    {
        $mapper = $this->createMock(MailOutboxMapper::class);
        $mapper->method('recentSendCount')->willReturn(5); // at cap
        $mapper->expects($this->never())->method('insert');
        self::assertNull($this->svc($mapper)->enqueue('k', 'a@b.co', 'otp_login', []));
    }

    public function testEnqueueLowersAddressAndInserts(): void
    {
        $mapper = $this->createMock(MailOutboxMapper::class);
        $mapper->method('recentSendCount')->willReturn(0);
        $mapper->method('findByIdempotencyKey')->willReturn(null);
        $mapper->expects($this->once())->method('insert')
            ->willReturnCallback(function (MailOutbox $m): MailOutbox {
                self::assertSame('a@b.co', $m->getToEmail()); // lowered
                self::assertSame('pending', $m->getStatus());
                $m->setId(9);
                return $m;
            });
        self::assertSame(9, $this->svc($mapper)
            ->enqueue('otp:9', 'A@B.CO', 'otp_login', ['code' => '123456']));
    }

    public function testUniqueConstraintRaceReturnsNull(): void
    {
        $mapper = $this->createMock(MailOutboxMapper::class);
        $mapper->method('recentSendCount')->willReturn(0);
        $mapper->method('findByIdempotencyKey')->willReturn(null);
        $ex = $this->createMock(\OCP\DB\Exception::class);
        $ex->method('getReason')->willReturn(\OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION);
        $mapper->method('insert')->willThrowException($ex);
        self::assertNull($this->svc($mapper)->enqueue('k', 'a@b.co', 'otp_login', []));
    }

    public function testPendingCapExemptsOtp(): void
    {
        $mapper = $this->createMock(MailOutboxMapper::class);
        $mapper->method('recentSendCount')->willReturn(0);
        $mapper->method('findByIdempotencyKey')->willReturn(null);
        $mapper->method('countPending')->willReturn(10000); // at cap
        $mapper->expects($this->once())->method('insert')
            ->willReturnCallback(function (MailOutbox $m): MailOutbox {
                $m->setId(1);
                return $m;
            });
        // OTP mails always queue (login latency); non-OTP would drop.
        self::assertSame(1, $this->svc($mapper)->enqueue('k', 'a@b.co', 'otp_login', []));
    }

    public function testDrainNeverTouchesCustomerMailRows(): void
    {
        // PM-07: the guest drainer and the customer-mail drainer share the
        // table; each must only claim its own template.
        $mapper = $this->createMock(MailOutboxMapper::class);
        $mapper->expects($this->once())->method('dueBatch')
            ->with(100, null, [CustomerMailOutboxService::TEMPLATE])->willReturn([]);
        $this->svc($mapper)->drainDue(100);
    }

    public function testPendingCapExcludesCustomerMailRows(): void
    {
        // Customer-mail backlog must not silently drop guest invites.
        $mapper = $this->createMock(MailOutboxMapper::class);
        $mapper->method('recentSendCount')->willReturn(0);
        $mapper->method('findByIdempotencyKey')->willReturn(null);
        $mapper->expects($this->once())->method('countPending')
            ->with([CustomerMailOutboxService::TEMPLATE])->willReturn(10000);
        $mapper->expects($this->never())->method('insert');
        self::assertNull($this->svc($mapper)->enqueue('k', 'a@b.co', 'guest_invite', []));
    }

    private function outboxRow(int $id, int $attempts): MailOutbox
    {
        $m = new MailOutbox();
        $m->setId($id);
        $m->setToEmail('a@b.co');
        $m->setTemplate(GuestMailOutboxService::TPL_OTP);
        $m->setPayload(json_encode(['code' => '123456', 'locale' => 'en', 'budget' => self::budgetPayload()]));
        $m->setAttempts($attempts);
        $m->setStatus('pending');
        return $m;
    }

    public function testUnclaimableRowIsSkipped(): void
    {
        // claim() fences concurrent workers: a row another worker already
        // leased must not be sent again by this worker.
        $mapper = $this->createMock(MailOutboxMapper::class);
        $mapper->method('dueBatch')->willReturn([$this->outboxRow(1, 0)]);
        $mapper->method('claim')->willReturn(false);
        $mapper->expects($this->never())->method('markSent');
        $mapper->expects($this->never())->method('markFailed');
        $mailer = $this->createMock(IMailer::class);
        $mailer->expects($this->never())->method('send');
        $svc = new GuestMailOutboxService(
            $mapper, $this->createMock(PortalOtpMapper::class), $mailer,
            $this->createMock(IFactory::class),
            $this->createMock(IDBConnection::class),
            $this->createMock(LoggerInterface::class),
            $this->createMock(\OCP\IConfig::class),
            $this->allowMailBudget(),
        );
        $result = $svc->drainDue();
        self::assertSame(['sent' => 0, 'failed' => 0, 'deferred' => 0], $result);
    }

    public function testEpochFiveStillSends(): void
    {
        // epoch = attempts+1 = 5 is the last allowed attempt — it must
        // still be sent, not pre-failed (cap is > 5, not >= 5).
        $l = $this->createMock(\OCP\IL10N::class);
        $l->method('t')->willReturnArgument(0);
        $l10n = $this->createMock(IFactory::class);
        $l10n->method('get')->willReturn($l);
        $message = $this->createMock(\OCP\Mail\IMessage::class);
        $mapper = $this->createMock(MailOutboxMapper::class);
        $mapper->method('dueBatch')->willReturn([$this->outboxRow(7, 4)]);
        $mapper->method('claim')->willReturn(true);
        $mapper->expects($this->once())->method('markSent')->with(7, 5);
        $mailer = $this->createMock(IMailer::class);
        $mailer->method('createMessage')->willReturn($message);
        $mailer->expects($this->once())->method('send');
        $svc = new GuestMailOutboxService(
            $mapper, $this->createMock(PortalOtpMapper::class), $mailer,
            $l10n, $this->createMock(IDBConnection::class),
            $this->createMock(LoggerInterface::class),
            $this->createMock(\OCP\IConfig::class),
            $this->allowMailBudget(),
        );
        $result = $svc->drainDue();
        self::assertSame(1, $result['sent']);
    }

    public function testEpochFiveFailureDeadLetters(): void
    {
        // A send failure at epoch 5 must dead-letter (dead=true) —
        // otherwise the row retries forever.
        $l = $this->createMock(\OCP\IL10N::class);
        $l->method('t')->willReturnArgument(0);
        $l10n = $this->createMock(IFactory::class);
        $l10n->method('get')->willReturn($l);
        $message = $this->createMock(\OCP\Mail\IMessage::class);
        $mapper = $this->createMock(MailOutboxMapper::class);
        $mapper->method('dueBatch')->willReturn([$this->outboxRow(8, 4)]);
        $mapper->method('claim')->willReturn(true);
        $mapper->expects($this->once())->method('markFailed')->with(8, 5, true, 'send_error');
        $mailer = $this->createMock(IMailer::class);
        $mailer->method('createMessage')->willReturn($message);
        $mailer->method('send')->willThrowException(new \RuntimeException('smtp down'));
        $svc = new GuestMailOutboxService(
            $mapper, $this->createMock(PortalOtpMapper::class), $mailer,
            $l10n, $this->createMock(IDBConnection::class),
            $this->createMock(LoggerInterface::class),
            $this->createMock(\OCP\IConfig::class),
            $this->allowMailBudget(),
        );
        $result = $svc->drainDue();
        self::assertSame(1, $result['deferred']);
    }

    /** Whitelabel Tier-1 (suite/whitelabel-2026-11-05 MH-01): a configured
     *  sender brand signs guest mail; CR/LF in the stored brand is stripped. */
    public function testDrainAppendsConfiguredBrandFooter(): void
    {
        $l = $this->createMock(\OCP\IL10N::class);
        $l->method('t')->willReturnArgument(0);
        $l10n = $this->createMock(IFactory::class);
        $l10n->method('get')->willReturn($l);
        $message = $this->createMock(\OCP\Mail\IMessage::class);
        $message->expects($this->once())->method('setPlainBody')->with(
            self::callback(static fn (string $b): bool => str_ends_with(rtrim($b), 'Acme Kanzlei'))
        );
        $mapper = $this->createMock(MailOutboxMapper::class);
        $mapper->method('dueBatch')->willReturn([$this->outboxRow(9, 0)]);
        $mapper->method('claim')->willReturn(true);
        $mailer = $this->createMock(IMailer::class);
        $mailer->method('createMessage')->willReturn($message);
        $mailer->expects($this->once())->method('send');
        $config = $this->createMock(\OCP\IConfig::class);
        $config->method('getAppValue')->willReturn("Acme Kanzlei\r\n");
        $svc = new GuestMailOutboxService(
            $mapper, $this->createMock(PortalOtpMapper::class), $mailer,
            $l10n, $this->createMock(IDBConnection::class),
            $this->createMock(LoggerInterface::class),
            $config,
            $this->allowMailBudget(),
        );
        $result = $svc->drainDue();
        self::assertSame(1, $result['sent']);
    }

    public function testEnqueueStoresActorEntityAndExactEdgeReservationMetadata(): void
    {
        $stored = null;
        $mapper = $this->createMock(MailOutboxMapper::class);
        $mapper->method('recentSendCount')->willReturn(0);
        $mapper->method('findByIdempotencyKey')->willReturn(null);
        $mapper->method('insert')->willReturnCallback(static function (MailOutbox $row) use (&$stored): MailOutbox {
            $stored = $row;
            $row->setId(44);
            return $row;
        });

        $dedupeKey = hash('sha256', GuestMailOutboxService::TPL_OTP . "\x1f" . 'otp:44');
        $expectedToken = self::tokenFor('guest_otp_login', 'actor:portal:7', 'a@b.co', $dedupeKey, 'portal_otp', 44);
        $budget = $this->createMock(OutboundMailBudgetService::class);
        $budget->expects($this->once())->method('reserve')
            ->with('guest_otp_login', 'actor:portal:7', 'a@b.co', $dedupeKey, 'portal_otp', 44)
            ->willReturn($expectedToken);
        $actors = $this->createMock(PortalActorResolver::class);
        $actors->method('currentActor')->willReturn('portal:7');

        $svc = new GuestMailOutboxService(
            $mapper,
            $this->createMock(PortalOtpMapper::class),
            $this->createMock(IMailer::class),
            $this->createMock(IFactory::class),
            $this->createMock(IDBConnection::class),
            $this->createMock(LoggerInterface::class),
            $this->createMock(\OCP\IConfig::class),
            $budget,
            $actors,
        );

        self::assertSame(44, $svc->enqueue('otp:44', 'A@B.CO', GuestMailOutboxService::TPL_OTP, ['code' => '123456']));
        $payload = json_decode((string)$stored->getPayload(), true);
        self::assertSame('guest_otp_login', $payload['budget']['kind']);
        self::assertSame('actor:portal:7', $payload['budget']['actor']);
        self::assertSame($dedupeKey, $payload['budget']['dedupeKey']);
        self::assertSame('portal_otp', $payload['budget']['entityType']);
        self::assertSame(44, $payload['budget']['entityId']);
        self::assertSame($expectedToken, $payload['budget']['reservationToken']);
    }

    public function testUniqueConstraintRaceReleasesThePreInsertReservation(): void
    {
        $mapper = $this->createMock(MailOutboxMapper::class);
        $mapper->method('recentSendCount')->willReturn(0);
        $mapper->method('findByIdempotencyKey')->willReturn(null);
        $ex = $this->createMock(\OCP\DB\Exception::class);
        $ex->method('getReason')->willReturn(\OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION);
        $mapper->method('insert')->willThrowException($ex);

        $token = null;
        $released = [];
        $budget = $this->createMock(OutboundMailBudgetService::class);
        $budget->method('reserve')->willReturnCallback(static function (
            string $kind,
            string $actor,
            string $recipient,
            string $dedupeKey,
            string $entityType = '',
            ?int $entityId = null,
        ) use (&$token): string {
            $token = self::tokenFor($kind, $actor, $recipient, $dedupeKey, $entityType, $entityId);
            return $token;
        });
        $budget->method('release')->willReturnCallback(static function (string $releaseToken) use (&$released): void {
            $released[] = $releaseToken;
        });

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('warning');
        self::assertNull($this->svc($mapper, budget: $budget, logger: $logger)->enqueue('otp:9', 'a@b.co', GuestMailOutboxService::TPL_OTP, []));
        self::assertNotNull($token);
        self::assertSame([$token], $released);
    }

    public function testExactRepeatEnqueueCollapsesBeforeASecondRow(): void
    {
        $inserts = 0;
        $mapper = $this->createMock(MailOutboxMapper::class);
        $mapper->method('recentSendCount')->willReturn(0);
        $mapper->method('findByIdempotencyKey')->willReturn(null);
        $mapper->method('insert')->willReturnCallback(static function (MailOutbox $row) use (&$inserts): MailOutbox {
            $inserts++;
            $row->setId($inserts);
            return $row;
        });
        $budget = $this->createMock(OutboundMailBudgetService::class);
        $budget->expects($this->exactly(2))->method('reserve')->willReturnOnConsecutiveCalls(
            self::tokenFor('guest_otp_login', 'system:unauthenticated', 'a@b.co', hash('sha256', GuestMailOutboxService::TPL_OTP . "\x1f" . 'otp:77'), 'portal_otp', 77),
            null,
        );

        $svc = $this->svc($mapper, budget: $budget);
        self::assertSame(1, $svc->enqueue('otp:77', 'a@b.co', GuestMailOutboxService::TPL_OTP, []));
        self::assertNull($svc->enqueue('otp:77', 'a@b.co', GuestMailOutboxService::TPL_OTP, []));
        self::assertSame(1, $inserts);
    }

    public function testDrainWithoutQueueTimeBudgetMetadataFailsClosedBeforeSmtp(): void
    {
        $row = new MailOutbox();
        $row->setId(91);
        $row->setToEmail('a@b.co');
        $row->setTemplate(GuestMailOutboxService::TPL_OTP);
        $row->setPayload(json_encode(['code' => '123456']) ?: '{}');
        $row->setAttempts(0);

        $mapper = $this->createMock(MailOutboxMapper::class);
        $mapper->method('dueBatch')->willReturn([$row]);
        $mapper->method('claim')->willReturn(true);
        $mapper->expects($this->once())->method('markFailed')->with(91, 1, true, 'budget_suppressed');
        $mailer = $this->createMock(IMailer::class);
        $mailer->expects($this->never())->method('createMessage');
        $mailer->expects($this->never())->method('send');

        $svc = new GuestMailOutboxService(
            $mapper,
            $this->createMock(PortalOtpMapper::class),
            $mailer,
            $this->createMock(IFactory::class),
            $this->createMock(IDBConnection::class),
            $this->createMock(LoggerInterface::class),
            $this->createMock(\OCP\IConfig::class),
            $this->allowMailBudget(),
        );
        self::assertSame(1, $svc->drainDue()['failed']);
    }

    public function testDrainRejectsAReservationTokenForAnotherEdge(): void
    {
        $budgetPayload = self::budgetPayload();
        $budgetPayload['reservationToken'] = self::tokenFor(
            $budgetPayload['kind'],
            $budgetPayload['actor'],
            'other@example.org',
            $budgetPayload['dedupeKey'],
            $budgetPayload['entityType'],
            $budgetPayload['entityId'],
        );
        $row = new MailOutbox();
        $row->setId(92);
        $row->setToEmail('a@b.co');
        $row->setTemplate(GuestMailOutboxService::TPL_OTP);
        $row->setPayload(json_encode(['code' => '123456', 'budget' => $budgetPayload]) ?: '{}');
        $row->setAttempts(0);

        $mapper = $this->createMock(MailOutboxMapper::class);
        $mapper->method('dueBatch')->willReturn([$row]);
        $mapper->method('claim')->willReturn(true);
        $mapper->expects($this->once())->method('markFailed')->with(92, 1, true, 'budget_suppressed');
        $mailer = $this->createMock(IMailer::class);
        $mailer->expects($this->never())->method('send');

        $svc = new GuestMailOutboxService(
            $mapper,
            $this->createMock(PortalOtpMapper::class),
            $mailer,
            $this->createMock(IFactory::class),
            $this->createMock(IDBConnection::class),
            $this->createMock(LoggerInterface::class),
            $this->createMock(\OCP\IConfig::class),
            $this->allowMailBudget(),
        );
        self::assertSame(1, $svc->drainDue()['failed']);
    }

    public function testDrainSendFailureReleasesTheReservationBeforeRetry(): void
    {
        $l = $this->createMock(\OCP\IL10N::class);
        $l->method('t')->willReturnArgument(0);
        $l10n = $this->createMock(IFactory::class);
        $l10n->method('get')->willReturn($l);
        $message = $this->createMock(\OCP\Mail\IMessage::class);
        $row = $this->outboxRow(93, 0);
        $expectedToken = self::budgetPayload()['reservationToken'];

        $mapper = $this->createMock(MailOutboxMapper::class);
        $mapper->method('dueBatch')->willReturn([$row]);
        $mapper->method('claim')->willReturn(true);
        $mapper->expects($this->once())->method('markFailed')->with(93, 1, false, 'send_error');
        $mailer = $this->createMock(IMailer::class);
        $mailer->method('createMessage')->willReturn($message);
        $mailer->method('send')->willThrowException(new \RuntimeException('smtp down'));
        $budget = $this->allowMailBudget();
        $budget->expects($this->once())->method('release')->with($expectedToken);

        $svc = new GuestMailOutboxService(
            $mapper,
            $this->createMock(PortalOtpMapper::class),
            $mailer,
            $l10n,
            $this->createMock(IDBConnection::class),
            $this->createMock(LoggerInterface::class),
            $this->createMock(\OCP\IConfig::class),
            $budget,
        );
        self::assertSame(1, $svc->drainDue()['deferred']);
    }

    public function testDrainDoesNotReleaseAfterSmtpSuccessWhenBookkeepingFails(): void
    {
        $l = $this->createMock(\OCP\IL10N::class);
        $l->method('t')->willReturnArgument(0);
        $l10n = $this->createMock(IFactory::class);
        $l10n->method('get')->willReturn($l);
        $message = $this->createMock(\OCP\Mail\IMessage::class);
        $row = $this->outboxRow(94, 0);

        $mapper = $this->createMock(MailOutboxMapper::class);
        $mapper->method('dueBatch')->willReturn([$row]);
        $mapper->method('claim')->willReturn(true);
        $mapper->method('markSent')->willThrowException(new \RuntimeException('db bookkeeping down'));
        $mapper->expects($this->once())->method('markFailed')->with(94, 1, false, 'send_error');
        $mailer = $this->createMock(IMailer::class);
        $mailer->method('createMessage')->willReturn($message);
        $mailer->expects($this->once())->method('send');
        $budget = $this->allowMailBudget();
        $budget->expects($this->never())->method('release');

        $svc = new GuestMailOutboxService(
            $mapper,
            $this->createMock(PortalOtpMapper::class),
            $mailer,
            $l10n,
            $this->createMock(IDBConnection::class),
            $this->createMock(LoggerInterface::class),
            $this->createMock(\OCP\IConfig::class),
            $budget,
        );
        self::assertSame(1, $svc->drainDue()['deferred']);
    }


    public function testOtpEntityBudgetFollowsTheStableIdentityNotTheRotatingCredential(): void
    {
        $otp = new PortalOtp();
        $otp->setIdentityId(321);
        $otpMapper = $this->createMock(PortalOtpMapper::class);
        $otpMapper->method('find')->with(88)->willReturn($otp);

        $mapper = $this->createMock(MailOutboxMapper::class);
        $mapper->method('recentSendCount')->willReturn(0);
        $mapper->method('findByIdempotencyKey')->willReturn(null);
        $mapper->method('insert')->willReturnCallback(static function (MailOutbox $row): MailOutbox {
            $row->setId(88);
            return $row;
        });

        $captured = [];
        $budget = $this->createMock(OutboundMailBudgetService::class);
        $budget->method('reserve')->willReturnCallback(static function (
            string $kind,
            string $actor,
            string $recipient,
            string $dedupeKey,
            string $entityType = '',
            ?int $entityId = null,
        ) use (&$captured): string {
            $captured = compact('kind', 'actor', 'recipient', 'dedupeKey', 'entityType', 'entityId');
            return self::tokenFor($kind, $actor, $recipient, $dedupeKey, $entityType, $entityId);
        });

        $svc = new GuestMailOutboxService(
            $mapper,
            $otpMapper,
            $this->createMock(IMailer::class),
            $this->createMock(IFactory::class),
            $this->createMock(IDBConnection::class),
            $this->createMock(LoggerInterface::class),
            $this->createMock(\OCP\IConfig::class),
            $budget,
        );
        self::assertSame(88, $svc->enqueue('invite:88', 'a@b.co', GuestMailOutboxService::TPL_INVITE, []));
        self::assertSame('guest_identity', $captured['entityType']);
        self::assertSame(321, $captured['entityId']);
    }

}
