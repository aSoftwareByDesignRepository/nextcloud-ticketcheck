<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit;

use OCA\Ticketcheck\Db\Attachment;
use OCA\Ticketcheck\Db\AttachmentMapper;
use OCA\Ticketcheck\Db\GuestProjectAccessMapper;
use OCA\Ticketcheck\Db\MailOutbox;
use OCA\Ticketcheck\Db\MailOutboxMapper;
use OCA\Ticketcheck\Db\Ticket;
use OCA\Ticketcheck\Db\TicketWatcherMapper;
use OCA\Ticketcheck\Service\AttachmentDeliveryService;
use OCA\Ticketcheck\Service\EmailHeaderSanitizer;
use OCA\Ticketcheck\Service\EmailPreferencesService;
use OCA\Ticketcheck\Service\CustomerMailOutboxService;
use OCA\Ticketcheck\Service\EmailService;
use OCA\Ticketcheck\Service\MailAttachmentService;
use OCA\Ticketcheck\Service\OutboundMailBudgetService;
use OCA\Ticketcheck\Service\ProjectService;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Mail\IAttachment;
use OCP\Mail\IMessage;
use OCP\Mail\IMailer;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class EmailServiceWorkflowTest extends TestCase
{
    private function allowMailBudget(): OutboundMailBudgetService
    {
        $budget = $this->createMock(OutboundMailBudgetService::class);
        $budget->method('reserve')->willReturn('ombe:allow');
        $budget->method('verifyQueued')->willReturn(true);
        return $budget;
    }

    public function testSendDigestEmailRespectsGlobalEmailToggle(): void
    {
        $mailer = $this->createMock(IMailer::class);
        $message = $this->createMock(IMessage::class);
        $mailer->method('createMessage')->willReturn($message);
        $mailer->expects(self::never())->method('send');

        $config = $this->createMock(IConfig::class);
        $config->method('getAppValue')->willReturnCallback(
            static function (string $app, string $key, string $default = ''): string {
                return match ($key) {
                    'email_notifications_enabled' => 'no',
                    default => $default,
                };
            }
        );

        $service = $this->buildService($mailer, $config);
        $result = $service->sendDigestEmail('agent@example.com', 'Agent', 'Subject', '<p>x</p>', 'x');

        self::assertFalse($result);
    }

    public function testTicketEmailSetsReplyToWhenInboundRoutingEnabled(): void
    {
        $mailer = $this->createMock(IMailer::class);
        $message = $this->createMock(IMessage::class);
        $mailer->method('createMessage')->willReturn($message);
        $mailer->expects(self::once())->method('send')->with($message);

        // Reply-To is the tokenized routing address: local+{ticketId}-{hmac}@domain
        $message->expects(self::once())->method('setReplyTo')->with(
            self::callback(static function (array $addrs): bool {
                return count($addrs) === 1
                    && preg_match('/^support\+55-[0-9a-f]{10}@example\.com$/', $addrs[0]) === 1;
            })
        );

        $config = $this->createMock(IConfig::class);
        $config->method('getAppValue')->willReturnCallback(
            static function (string $app, string $key, string $default = ''): string {
                return match ($key) {
                    'email_notifications_enabled' => 'yes',
                    'inbound_email_enabled' => 'yes',
                    'inbound_email_address' => 'support@example.com',
                    'email_from_name' => 'Helpdesk',
                    default => $default,
                };
            }
        );
        $config->method('getSystemValue')->willReturnCallback(
            static function (string $key, mixed $default = null): mixed {
                return match ($key) {
                    'mail_from_address' => 'noreply',
                    'mail_domain' => 'example.com',
                    default => $default,
                };
            }
        );

        $guestProjectAccessMapper = $this->createMock(GuestProjectAccessMapper::class);
        $guestProjectAccessMapper->method('getUsersForProject')->with(10)->willReturn(['guest1']);

        $user = $this->createMock(IUser::class);
        $user->method('getEMailAddress')->willReturn('guest@example.com');
        $user->method('getDisplayName')->willReturn('Guest');

        $userManager = $this->createMock(IUserManager::class);
        $userManager->method('get')->with('guest1')->willReturn($user);

        $service = $this->buildService($mailer, $config, $guestProjectAccessMapper, $userManager);

        $ticket = new Ticket();
        $ticket->setId(55);
        $ticket->setTicketNumber('55');
        $ticket->setTitle('Issue');
        $ticket->setCustomerName('Customer');
        $ticket->setCustomerEmail('guest@example.com');
        $ticket->setProjectId(10);
        $ticket->setCreatedByGuest(false);

        $result = $service->sendTicketUpdatedNotification($ticket, 'updated');
        self::assertTrue($result);
    }

    public function testStaticReplyToUsesPlainMailboxAddress(): void
    {
        // Providers that bounce +addresses (STRATO's "550 no such mailbox")
        // need the bare inbound address as Reply-To — the token-bound thread
        // anchor keeps reply routing working without the +tag.
        $mailer = $this->createMock(IMailer::class);
        $message = $this->createMock(IMessage::class);
        $mailer->method('createMessage')->willReturn($message);
        $mailer->expects(self::once())->method('send')->with($message);
        $message->expects(self::once())->method('setReplyTo')->with(['support@example.com']);

        $config = $this->createMock(IConfig::class);
        $config->method('getAppValue')->willReturnCallback(
            static function (string $app, string $key, string $default = ''): string {
                return match ($key) {
                    'email_notifications_enabled' => 'yes',
                    'inbound_email_enabled' => 'yes',
                    'inbound_email_address' => 'support@example.com',
                    'inbound_imap_static_reply_to' => 'yes',
                    'email_from_name' => 'Helpdesk',
                    default => $default,
                };
            }
        );
        $config->method('getSystemValue')->willReturnCallback(
            static function (string $key, mixed $default = null): mixed {
                return match ($key) {
                    'mail_from_address' => 'noreply',
                    'mail_domain' => 'example.com',
                    'secret' => 'test-secret',
                    default => $default,
                };
            }
        );

        $guestProjectAccessMapper = $this->createMock(GuestProjectAccessMapper::class);
        $guestProjectAccessMapper->method('getUsersForProject')->with(10)->willReturn(['guest1']);

        $user = $this->createMock(IUser::class);
        $user->method('getEMailAddress')->willReturn('guest@example.com');
        $user->method('getDisplayName')->willReturn('Guest');

        $userManager = $this->createMock(IUserManager::class);
        $userManager->method('get')->with('guest1')->willReturn($user);

        $service = $this->buildService($mailer, $config, $guestProjectAccessMapper, $userManager);

        $ticket = new Ticket();
        $ticket->setId(55);
        $ticket->setTicketNumber('55');
        $ticket->setTitle('Issue');
        $ticket->setCustomerName('Customer');
        $ticket->setCustomerEmail('guest@example.com');
        $ticket->setProjectId(10);
        $ticket->setCreatedByGuest(false);

        $result = $service->sendTicketUpdatedNotification($ticket, 'updated');
        self::assertTrue($result);
    }

    public function testInvalidMailFromConfigUsesSafeFallbackSender(): void
    {
        $mailer = $this->createMock(IMailer::class);
        $message = $this->createMock(IMessage::class);
        $mailer->method('createMessage')->willReturn($message);
        $mailer->expects(self::once())->method('send')->with($message);
        $message->method('setSubject')->willReturnSelf();
        $message->method('setTo')->willReturnSelf();
        $message->method('setHtmlBody')->willReturnSelf();
        $message->method('setPlainBody')->willReturnSelf();
        $message->expects(self::once())
            ->method('setFrom')
            ->with(['ticketcheck@localhost' => 'Helpdesk'])
            ->willReturnSelf();

        $config = $this->createMock(IConfig::class);
        $config->method('getAppValue')->willReturnCallback(
            static function (string $app, string $key, string $default = ''): string {
                return match ($key) {
                    'email_notifications_enabled' => 'yes',
                    'email_from_name' => 'Helpdesk',
                    default => $default,
                };
            }
        );
        $config->method('getSystemValue')->willReturnCallback(
            static function (string $key, mixed $default = null): mixed {
                return match ($key) {
                    'mail_from_address' => "\n",
                    'mail_domain' => 'example.com',
                    default => $default,
                };
            }
        );

        $service = $this->buildService($mailer, $config);
        $result = $service->sendDigestEmail('agent@example.com', 'Agent', 'Subject', '<p>x</p>', 'x');

        self::assertTrue($result);
    }

    public function testGuestTicketNotificationUsesRecipientLanguagePreference(): void
    {
        $mailer = $this->createMock(IMailer::class);
        $message = $this->createMock(IMessage::class);
        $mailer->method('createMessage')->willReturn($message);
        $mailer->expects(self::once())->method('send')->with($message);

        $config = $this->createMock(IConfig::class);
        $config->method('getAppValue')->willReturnCallback(
            static function (string $app, string $key, string $default = ''): string {
                return match ($key) {
                    'email_notifications_enabled' => 'yes',
                    'email_from_name' => 'Helpdesk',
                    default => $default,
                };
            }
        );
        $config->method('getSystemValue')->willReturnCallback(
            static function (string $key, mixed $default = null): mixed {
                return match ($key) {
                    'mail_from_address' => 'noreply',
                    'mail_domain' => 'example.com',
                    default => $default,
                };
            }
        );
        $config->method('getUserValue')->willReturnCallback(
            static function (string $userId, string $app, string $key, mixed $default = ''): mixed {
                if ($userId === 'guest1' && $app === 'core' && $key === 'lang') {
                    return 'de';
                }
                return $default;
            }
        );

        $guestProjectAccessMapper = $this->createMock(GuestProjectAccessMapper::class);
        $guestProjectAccessMapper->method('getUsersForProject')->with(10)->willReturn(['guest1']);

        $user = $this->createMock(IUser::class);
        $user->method('getEMailAddress')->willReturn('guest@example.com');
        $user->method('getDisplayName')->willReturn('Gast');

        $userManager = $this->createMock(IUserManager::class);
        $userManager->method('get')->with('guest1')->willReturn($user);

        $urlGenerator = $this->createMock(IURLGenerator::class);
        $urlGenerator->method('linkToRouteAbsolute')->willReturn('https://example.com/ticket');

        $logger = $this->createMock(LoggerInterface::class);
        $projectService = $this->createMock(ProjectService::class);
        $emailPreferences = $this->createMock(EmailPreferencesService::class);
        $emailPreferences->method('userWantsEmail')->willReturn(true);
        $sanitizer = $this->createMock(EmailHeaderSanitizer::class);
        $sanitizer->method('sanitizeWithDefault')->willReturnCallback(
            static fn (?string $value, string $default): string => $value !== null && trim($value) !== '' ? trim($value) : $default
        );
        $groupManager = $this->createMock(IGroupManager::class);

        $l10n = $this->createMock(IL10N::class);
        $l10n->method('t')->willReturnCallback(
            static function (string $key, array $params = []): string {
                $translations = [
                    'email_internal_customer_reply_subject' => 'Customer reply on ticket #%s: %s',
                    'email_internal_customer_reply_intro' => '%s replied to ticket #%s.',
                    'email_internal_view_ticket' => 'View ticket',
                ];
                $value = $translations[$key] ?? $key;
                return $params !== [] ? vsprintf($value, $params) : $value;
            }
        );
        $l10nFactory = $this->createMock(IFactory::class);
        $l10nFactory->expects(self::atLeastOnce())
            ->method('get')
            ->with('ticketcheck', 'de')
            ->willReturn($l10n);

        $service = new EmailService(
            $mailer,
            $config,
            $urlGenerator,
            $logger,
            'ticketcheck',
            $guestProjectAccessMapper,
            $projectService,
            $l10nFactory,
            $emailPreferences,
            $sanitizer,
            $userManager,
            $groupManager,
            null,
            outboundMailBudget: $this->allowMailBudget()
        );

        $ticket = new Ticket();
        $ticket->setId(77);
        $ticket->setTicketNumber('77');
        $ticket->setTitle('Issue');
        $ticket->setCustomerName('Customer');
        $ticket->setCustomerEmail('guest@example.com');
        $ticket->setProjectId(10);
        $ticket->setCreatedByGuest(false);

        $result = $service->sendTicketUpdatedNotification($ticket, 'updated');
        self::assertTrue($result);
    }

    public function testGuestTicketNotificationSkipsNonPartyProjectGuests(): void
    {
        $mailer = $this->createMock(IMailer::class);
        $mailer->expects(self::never())->method('send');

        $config = $this->createMock(IConfig::class);
        $config->method('getAppValue')->willReturnCallback(
            static function (string $app, string $key, string $default = ''): string {
                return match ($key) {
                    'email_notifications_enabled' => 'yes',
                    'email_from_name' => 'Helpdesk',
                    default => $default,
                };
            }
        );
        $config->method('getSystemValue')->willReturnCallback(
            static function (string $key, mixed $default = null): mixed {
                return match ($key) {
                    'mail_from_address' => 'noreply',
                    'mail_domain' => 'example.com',
                    default => $default,
                };
            }
        );

        $guestProjectAccessMapper = $this->createMock(GuestProjectAccessMapper::class);
        $guestProjectAccessMapper->method('getUsersForProject')->with(10)->willReturn(['other_guest']);

        $user = $this->createMock(IUser::class);
        $user->method('getEMailAddress')->willReturn('other@example.com');
        $user->method('getDisplayName')->willReturn('Other');

        $userManager = $this->createMock(IUserManager::class);
        $userManager->method('get')->with('other_guest')->willReturn($user);

        $service = $this->buildService($mailer, $config, $guestProjectAccessMapper, $userManager);

        $ticket = new Ticket();
        $ticket->setId(88);
        $ticket->setTicketNumber('88');
        $ticket->setTitle('Secret');
        $ticket->setCustomerName('Acme');
        $ticket->setCustomerEmail('party@example.com');
        $ticket->setCreatedBy('party_guest');
        $ticket->setProjectId(10);
        $ticket->setCreatedByGuest(true);

        self::assertFalse($service->sendTicketUpdatedNotification($ticket, 'updated'));
    }

    public function testGuestNotificationUsesPortalUrlForStaffCreatedTicket(): void
    {
        $mailer = $this->createMock(IMailer::class);
        $message = $this->createMock(IMessage::class);
        $mailer->method('createMessage')->willReturn($message);
        $mailer->expects(self::once())->method('send')->with($message);

        $config = $this->createMock(IConfig::class);
        $config->method('getAppValue')->willReturnCallback(
            static function (string $app, string $key, string $default = ''): string {
                return match ($key) {
                    'email_notifications_enabled' => 'yes',
                    'email_from_name' => 'Helpdesk',
                    default => $default,
                };
            }
        );
        $config->method('getSystemValue')->willReturnCallback(
            static function (string $key, mixed $default = null): mixed {
                return match ($key) {
                    'mail_from_address' => 'noreply',
                    'mail_domain' => 'example.com',
                    default => $default,
                };
            }
        );

        $guestProjectAccessMapper = $this->createMock(GuestProjectAccessMapper::class);
        $guestProjectAccessMapper->method('getUsersForProject')->with(10)->willReturn(['guest1']);

        $user = $this->createMock(IUser::class);
        $user->method('getEMailAddress')->willReturn('guest@example.com');
        $user->method('getDisplayName')->willReturn('Guest');

        $userManager = $this->createMock(IUserManager::class);
        $userManager->method('get')->with('guest1')->willReturn($user);

        $urlGenerator = $this->createMock(IURLGenerator::class);
        $urlGenerator->expects(self::atLeastOnce())
            ->method('linkToRouteAbsolute')
            ->with('ticketcheck.customerPortal.viewTicket', ['id' => 91])
            ->willReturn('https://example.com/portal/91');

        $logger = $this->createMock(LoggerInterface::class);
        $projectService = $this->createMock(ProjectService::class);
        $emailPreferences = $this->createMock(EmailPreferencesService::class);
        $emailPreferences->method('userWantsEmail')->willReturn(true);
        $sanitizer = $this->createMock(EmailHeaderSanitizer::class);
        $sanitizer->method('sanitizeWithDefault')->willReturnCallback(
            static fn (?string $value, string $default): string => $value !== null && trim($value) !== '' ? trim($value) : $default
        );
        $l10n = $this->createMock(IL10N::class);
        $l10n->method('t')->willReturnCallback(static fn (string $key, array $params = []): string => $key);
        $l10nFactory = $this->createMock(IFactory::class);
        $l10nFactory->method('get')->willReturn($l10n);

        $service = new EmailService(
            $mailer,
            $config,
            $urlGenerator,
            $logger,
            'ticketcheck',
            $guestProjectAccessMapper,
            $projectService,
            $l10nFactory,
            $emailPreferences,
            $sanitizer,
            $userManager,
            $this->createMock(IGroupManager::class),
            null,
            outboundMailBudget: $this->allowMailBudget()
        );

        $ticket = new Ticket();
        $ticket->setId(91);
        $ticket->setTicketNumber('91');
        $ticket->setTitle('Staff created');
        $ticket->setCustomerName('Customer');
        $ticket->setCustomerEmail('guest@example.com');
        $ticket->setProjectId(10);
        $ticket->setCreatedByGuest(false);

        self::assertTrue($service->sendTicketUpdatedNotification($ticket, 'updated'));
    }

    public function testInternalCustomerReplyNotificationIsSkippedForAgentComment(): void
    {
        $mailer = $this->createMock(IMailer::class);
        $message = $this->createMock(IMessage::class);
        $mailer->method('createMessage')->willReturn($message);
        $mailer->expects(self::never())->method('send');

        $config = $this->createMock(IConfig::class);
        $config->method('getAppValue')->willReturnCallback(
            static function (string $app, string $key, string $default = ''): string {
                return match ($key) {
                    'email_notifications_enabled' => 'yes',
                    'email_from_name' => 'Helpdesk',
                    default => $default,
                };
            }
        );
        $config->method('getSystemValue')->willReturnCallback(
            static function (string $key, mixed $default = null): mixed {
                return match ($key) {
                    'mail_from_address' => 'noreply',
                    'mail_domain' => 'example.com',
                    default => $default,
                };
            }
        );

        $guestProjectAccessMapper = $this->createMock(GuestProjectAccessMapper::class);
        $guestProjectAccessMapper->method('getUsersForProject')->willReturn([]);

        $projectService = $this->createMock(ProjectService::class);
        $projectService->expects(self::never())->method('getProjectMembers');

        $userManager = $this->createMock(IUserManager::class);
        $groupManager = $this->createMock(IGroupManager::class);
        $groupManager->expects(self::once())
            ->method('isInGroup')
            ->with('agent1', 'helpdesk_customers')
            ->willReturn(false);

        $urlGenerator = $this->createMock(IURLGenerator::class);
        $urlGenerator->method('linkToRouteAbsolute')->willReturn('https://example.com/ticket');
        $logger = $this->createMock(LoggerInterface::class);
        $emailPreferences = $this->createMock(EmailPreferencesService::class);
        $emailPreferences->method('userWantsEmail')->willReturn(true);
        $sanitizer = $this->createMock(EmailHeaderSanitizer::class);
        $sanitizer->method('sanitizeWithDefault')->willReturnCallback(
            static fn (?string $value, string $default): string => $value !== null && trim($value) !== '' ? trim($value) : $default
        );

        $l10n = $this->createMock(IL10N::class);
        $l10n->method('t')->willReturnCallback(
            static function (string $key, array $params = []): string {
                $translations = [
                    'email_internal_customer_reply_subject' => 'Customer reply on ticket #%s: %s',
                    'email_internal_customer_reply_intro' => '%s replied to ticket #%s.',
                    'email_internal_view_ticket' => 'View ticket',
                ];
                $value = $translations[$key] ?? $key;
                return $params !== [] ? vsprintf($value, $params) : $value;
            }
        );
        $l10nFactory = $this->createMock(IFactory::class);
        $l10nFactory->method('get')->willReturn($l10n);

        $service = new EmailService(
            $mailer,
            $config,
            $urlGenerator,
            $logger,
            'ticketcheck',
            $guestProjectAccessMapper,
            $projectService,
            $l10nFactory,
            $emailPreferences,
            $sanitizer,
            $userManager,
            $groupManager,
            null,
            outboundMailBudget: $this->allowMailBudget()
        );

        $ticket = new Ticket();
        $ticket->setId(11);
        $ticket->setTicketNumber('11');
        $ticket->setTitle('Issue');
        $ticket->setCustomerName('Customer');
        $ticket->setProjectId(10);
        $ticket->setCreatedByGuest(false);

        $result = $service->sendNewCommentNotification($ticket, 'Agent', 'Internal update', 'agent1');
        self::assertFalse($result);
    }

    public function testInternalCustomerReplyNotificationIsSentForGuestComment(): void
    {
        $mailer = $this->createMock(IMailer::class);
        $message = $this->createMock(IMessage::class);
        $mailer->method('createMessage')->willReturn($message);
        $mailer->expects(self::once())->method('send')->with($message);
        $message->expects(self::once())
            ->method('setSubject')
            ->with('[Helpdesk] Customer reply on ticket #12: Issue');

        $config = $this->createMock(IConfig::class);
        $config->method('getAppValue')->willReturnCallback(
            static function (string $app, string $key, string $default = ''): string {
                return match ($key) {
                    'email_notifications_enabled' => 'yes',
                    'email_from_name' => 'Helpdesk',
                    default => $default,
                };
            }
        );
        $config->method('getSystemValue')->willReturnCallback(
            static function (string $key, mixed $default = null): mixed {
                return match ($key) {
                    'mail_from_address' => 'noreply',
                    'mail_domain' => 'example.com',
                    default => $default,
                };
            }
        );

        $guestProjectAccessMapper = $this->createMock(GuestProjectAccessMapper::class);
        $guestProjectAccessMapper->method('getUsersForProject')->willReturn([]);

        $projectService = $this->createMock(ProjectService::class);
        $projectService->expects(self::once())->method('getEffectiveProjectMembers')->with(10)->willReturn([
            [
                'user_id' => 'agent2',
                'user_email' => 'agent@example.com',
                'user_name' => 'Agent',
            ],
        ]);

        $userManager = $this->createMock(IUserManager::class);
        $groupManager = $this->createMock(IGroupManager::class);
        $groupManager->method('isInGroup')->willReturnCallback(
            static function (string $userId, string $group): bool {
                if ($group !== 'helpdesk_customers') {
                    return false;
                }
                return $userId === 'guest1';
            }
        );

        $urlGenerator = $this->createMock(IURLGenerator::class);
        $urlGenerator->method('linkToRouteAbsolute')->willReturn('https://example.com/ticket');
        $logger = $this->createMock(LoggerInterface::class);
        $emailPreferences = $this->createMock(EmailPreferencesService::class);
        $emailPreferences->method('userWantsEmail')->willReturn(true);
        $sanitizer = $this->createMock(EmailHeaderSanitizer::class);
        $sanitizer->method('sanitizeWithDefault')->willReturnCallback(
            static fn (?string $value, string $default): string => $value !== null && trim($value) !== '' ? trim($value) : $default
        );

        $l10n = $this->createMock(IL10N::class);
        $l10n->method('t')->willReturnCallback(
            static function (string $key, array $params = []): string {
                $translations = [
                    'email_internal_customer_reply_subject' => 'Customer reply on ticket #%s: %s',
                    'email_internal_customer_reply_intro' => '%s replied to ticket #%s.',
                    'email_internal_view_ticket' => 'View ticket',
                ];
                $value = $translations[$key] ?? $key;
                return $params !== [] ? vsprintf($value, $params) : $value;
            }
        );
        $l10nFactory = $this->createMock(IFactory::class);
        $l10nFactory->method('get')->willReturn($l10n);

        $service = new EmailService(
            $mailer,
            $config,
            $urlGenerator,
            $logger,
            'ticketcheck',
            $guestProjectAccessMapper,
            $projectService,
            $l10nFactory,
            $emailPreferences,
            $sanitizer,
            $userManager,
            $groupManager,
            null,
            outboundMailBudget: $this->allowMailBudget()
        );

        $ticket = new Ticket();
        $ticket->setId(12);
        $ticket->setTicketNumber('12');
        $ticket->setTitle('Issue');
        $ticket->setCustomerName('Customer');
        $ticket->setProjectId(10);
        $ticket->setCreatedByGuest(false);

        $result = $service->sendNewCommentNotification($ticket, 'Guest', "Hello\r\n\n\x07world", 'guest1');
        self::assertFalse($result);
    }

    /**
     * NH-04 thread anchor contract: customer-bound ticket mail gets a
     * unique token-bound Message-ID plus a stable References root —
     * and the stamped shapes must round-trip through the inbound
     * classifier's extractThreadTarget pattern.
     */
    public function testThreadAnchorStampsUniqueIdStableRootAndRoundTrips(): void
    {
        $config = $this->inboundEnabledConfig();
        $service = $this->buildService($this->createMock(IMailer::class), $config);
        $expectedToken = (new \OCA\Ticketcheck\Service\ReplyTokenService($config))
            ->token(55, 'guest@example.com');

        [$msgId, $anchor] = $this->invokeThreadAnchor($service, 55, 'guest@example.com');

        // Stable virtual root, bound to id+customer via HMAC.
        self::assertSame("tc.ticket.55-{$expectedToken}@example.com", $anchor);
        // Per-mail unique Message-ID carrying the same token.
        self::assertMatchesRegularExpression(
            '/^tc\.ticket\.55-[0-9a-f]{10}\.[0-9a-f]{8}@example\.com$/',
            $msgId
        );
        self::assertStringContainsString('-' . $expectedToken . '.', $msgId);

        // The outbound↔inbound contract: both stamped shapes resolve to
        // the same ticket+token in the classifier.
        $t1 = \OCA\Ticketcheck\Service\InboundMailClassifier::extractThreadTarget(
            "In-Reply-To: <{$msgId}>\r\n"
        );
        $t2 = \OCA\Ticketcheck\Service\InboundMailClassifier::extractThreadTarget(
            "References: <{$anchor}>\r\n"
        );
        self::assertSame(55, $t1['id']);
        self::assertSame($expectedToken, $t1['token']);
        self::assertSame(55, $t2['id']);
        self::assertSame($expectedToken, $t2['token']);
    }

    public function testThreadAnchorMessageIdsDifferAcrossMails(): void
    {
        // Identical Message-IDs across notifications would let MTAs
        // dedupe real mail away — the unique suffix prevents that while
        // the References anchor stays stable for threading.
        $service = $this->buildService($this->createMock(IMailer::class), $this->inboundEnabledConfig());
        [$msgId1, $anchor1] = $this->invokeThreadAnchor($service, 55, 'guest@example.com');
        [$msgId2, $anchor2] = $this->invokeThreadAnchor($service, 55, 'guest@example.com');
        self::assertNotSame($msgId1, $msgId2);
        self::assertSame($anchor1, $anchor2);
    }

    public function testThreadAnchorEmptyForStaffBoundMail(): void
    {
        // Staff mail carries no customer token — advertising a thread
        // anchor there would be noise staff replies can't satisfy anyway.
        $service = $this->buildService($this->createMock(IMailer::class), $this->inboundEnabledConfig());
        self::assertSame(['', ''], $this->invokeThreadAnchor($service, 55, null));
        self::assertSame(['', ''], $this->invokeThreadAnchor($service, 55, '  '));
        self::assertSame(['', ''], $this->invokeThreadAnchor($service, null, 'guest@example.com'));
        self::assertSame(['', ''], $this->invokeThreadAnchor($service, 0, 'guest@example.com'));
    }

    public function testThreadAnchorEmptyWhenInboundDisabled(): void
    {
        $config = $this->createMock(IConfig::class);
        $config->method('getAppValue')->willReturnCallback(
            static fn (string $app, string $key, string $default = ''): string => $default
        );
        $service = $this->buildService($this->createMock(IMailer::class), $config);
        self::assertSame(['', ''], $this->invokeThreadAnchor($service, 55, 'guest@example.com'));
    }

    private function inboundEnabledConfig(): IConfig
    {
        $config = $this->createMock(IConfig::class);
        $config->method('getAppValue')->willReturnCallback(
            static function (string $app, string $key, string $default = ''): string {
                return match ($key) {
                    'inbound_imap_enabled' => 'yes',
                    'inbound_imap_address' => 'support@example.com',
                    default => $default,
                };
            }
        );
        $config->method('getSystemValue')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => $key === 'secret' ? 'test-secret' : $default
        );
        return $config;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function invokeThreadAnchor(EmailService $service, ?int $ticketId, ?string $customerEmail): array
    {
        $m = new \ReflectionMethod(EmailService::class, 'buildThreadAnchor');
        return $m->invoke($service, $ticketId, $customerEmail);
    }

    /** Whitelabel Tier-1 (suite/whitelabel-2026-11-05 MH-01): every mail out
     *  of the sendEmail choke point carries the configured sender brand as
     *  footer in both bodies — never the vendor product name. */
    public function testSendEmailAppendsConfiguredBrandFooterToBothBodies(): void
    {
        $mailer = $this->createMock(IMailer::class);
        $message = $this->createMock(IMessage::class);
        $mailer->method('createMessage')->willReturn($message);
        $mailer->expects(self::once())->method('send')->with($message);
        $message->expects(self::once())->method('setPlainBody')->with(
            self::callback(static fn (string $b): bool => str_ends_with(rtrim($b), 'Acme Kanzlei'))
        );
        $message->expects(self::once())->method('setHtmlBody')->with(
            self::callback(static fn (string $b): bool => str_contains($b, 'Acme Kanzlei')
                && !str_contains($b, 'TicketCheck system'))
        );

        $config = $this->createMock(IConfig::class);
        $config->method('getAppValue')->willReturnCallback(
            static function (string $app, string $key, string $default = ''): string {
                return match ($key) {
                    'email_notifications_enabled' => 'yes',
                    'email_from_name' => 'Acme Kanzlei',
                    default => $default,
                };
            }
        );
        $config->method('getSystemValue')->willReturnCallback(
            static function (string $key, mixed $default = null): mixed {
                return match ($key) {
                    'mail_from_address' => 'noreply',
                    'mail_domain' => 'example.com',
                    default => $default,
                };
            }
        );

        $service = $this->buildService($mailer, $config);
        $result = $service->sendDigestEmail(
            'agent@example.com', 'Agent', 'Subject',
            '<html><body><p>x</p></body></html>', 'x'
        );

        self::assertTrue($result);
    }

    // ---- FM-20 mailbox fan-out (shared project inbox) ----

    public function testUnverifiedSenderNoticeInNewTicketNotification(): void
    {
        [$service, $recorder] = $this->buildMailboxService(
            $this->mailboxProjectRow('only', 'teambox@example.com'),
            [],
        );
        $ticket = $this->mailboxTicket();
        $ticket->setSenderUnverified(true);

        $service->sendInternalNewTicketNotification($ticket);

        self::assertStringContainsString('sender_unverified_notice', implode("\n", $recorder->htmlBodies));
        self::assertStringContainsString('sender_unverified_notice', implode("\n", $recorder->plainBodies));
    }

    public function testVerifiedSenderHasNoUnverifiedNotice(): void
    {
        [$service, $recorder] = $this->buildMailboxService(
            $this->mailboxProjectRow('only', 'teambox@example.com'),
            [],
        );

        $service->sendInternalNewTicketNotification($this->mailboxTicket());

        self::assertStringNotContainsString('sender_unverified_notice', implode("\n", $recorder->htmlBodies));
        self::assertStringNotContainsString('sender_unverified_notice', implode("\n", $recorder->plainBodies));
    }

    public function testMailboxOnlyModeSkipsMemberLoopAndSendsMailboxOnce(): void
    {
        $memberPrefChecks = 0;
        $userWants = static function (?string $userId, string $key) use (&$memberPrefChecks): bool {
            $memberPrefChecks++;
            return true;
        };
        [$service, $recorder] = $this->buildMailboxService(
            $this->mailboxProjectRow('only', 'teambox@example.com'),
            [$this->mailboxMember('agent1', 'agent1@example.com', 'Agent One')],
            userWantsEmail: $userWants,
        );

        $service->sendInternalNewTicketNotification($this->mailboxTicket());

        self::assertSame(['teambox@example.com'], $this->recipientAddresses($recorder->sent));
        self::assertSame(['teambox@example.com'], $this->recipientAddresses($recorder->attempted));
        self::assertSame(0, $memberPrefChecks, 'only mode must skip the member loop entirely');
    }

    public function testMailboxPlusMembersModeSendsMembersAndMailboxOnceEach(): void
    {
        [$service, $recorder] = $this->buildMailboxService(
            $this->mailboxProjectRow('plus_members', 'teambox@example.com'),
            [
                $this->mailboxMember('agent1', 'agent1@example.com', 'Agent One'),
                $this->mailboxMember('agent2', 'agent2@example.com', 'Agent Two'),
            ],
        );

        $service->sendInternalNewTicketNotification($this->mailboxTicket());

        self::assertSame(
            ['agent1@example.com', 'agent2@example.com', 'teambox@example.com'],
            $this->recipientAddresses($recorder->sent)
        );
        self::assertSame($this->recipientAddresses($recorder->sent), $this->recipientAddresses($recorder->attempted));
    }

    public function testMailboxNoneModeLeavesMemberFanoutUnchanged(): void
    {
        [$service, $recorder] = $this->buildMailboxService(
            $this->mailboxProjectRow('none', 'teambox@example.com'),
            [$this->mailboxMember('agent1', 'agent1@example.com', 'Agent One')],
        );

        $service->sendInternalNewTicketNotification($this->mailboxTicket());

        self::assertSame(['agent1@example.com'], $this->recipientAddresses($recorder->sent));
    }

    public function testMailboxMissingProjectRowLeavesMembersUnchanged(): void
    {
        [$service, $recorder] = $this->buildMailboxService(
            null,
            [$this->mailboxMember('agent1', 'agent1@example.com', 'Agent One')],
        );

        $service->sendInternalNewTicketNotification($this->mailboxTicket());

        self::assertSame(['agent1@example.com'], $this->recipientAddresses($recorder->sent));
    }

    public function testMailboxInvalidDeliveryModeLeavesMembersUnchanged(): void
    {
        [$service, $recorder] = $this->buildMailboxService(
            $this->mailboxProjectRow('bogus_mode', 'teambox@example.com'),
            [$this->mailboxMember('agent1', 'agent1@example.com', 'Agent One')],
        );

        $service->sendInternalNewTicketNotification($this->mailboxTicket());

        self::assertSame(['agent1@example.com'], $this->recipientAddresses($recorder->sent));
        $warnings = $this->findLogEntries($recorder->warnings, 'Stored project notification delivery mode is invalid');
        self::assertCount(1, $warnings);
        self::assertSame('bogus_mode', $warnings[0]['context']['delivery'] ?? null);
        self::assertSame(10, $warnings[0]['context']['project_id'] ?? null);
    }

    public function testMailboxInvalidStoredAddressStillServesMembers(): void
    {
        [$service, $recorder] = $this->buildMailboxService(
            $this->mailboxProjectRow('only', 'not-an-email'),
            [
                $this->mailboxMember('agent1', 'agent1@example.com', 'Agent One'),
                $this->mailboxMember('agent2', 'agent2@example.com', 'Agent Two'),
            ],
        );

        $service->sendInternalNewTicketNotification($this->mailboxTicket());

        // Invalid stored address makes the leg ineligible: members are served
        // unchanged (even in "only" mode) and no mailbox mail is attempted.
        self::assertSame(
            ['agent1@example.com', 'agent2@example.com'],
            $this->recipientAddresses($recorder->sent)
        );
        self::assertSame($this->recipientAddresses($recorder->sent), $this->recipientAddresses($recorder->attempted));

        $warnings = $this->findLogEntries($recorder->warnings, 'Stored project notification address is invalid');
        self::assertCount(1, $warnings);
        // Masked via logAddress(): hash of local part, never the raw stored value.
        $expectedMasked = substr(hash('sha256', 'not-an-email'), 0, 12);
        self::assertSame($expectedMasked, $warnings[0]['context']['address'] ?? null);
        self::assertStringNotContainsString('not-an-email', (string)($warnings[0]['context']['address'] ?? ''));
        self::assertSame(10, $warnings[0]['context']['project_id'] ?? null);
    }

    public function testMailboxMissingStoredAddressLeavesMembersUnchanged(): void
    {
        [$service, $recorder] = $this->buildMailboxService(
            $this->mailboxProjectRow('only', ''),
            [$this->mailboxMember('agent1', 'agent1@example.com', 'Agent One')],
        );

        $service->sendInternalNewTicketNotification($this->mailboxTicket());

        self::assertSame(['agent1@example.com'], $this->recipientAddresses($recorder->sent));
    }

    public function testMailboxZeroMemberProjectStillReceives(): void
    {
        foreach (['only', 'plus_members'] as $mode) {
            [$service, $recorder] = $this->buildMailboxService(
                $this->mailboxProjectRow($mode, 'teambox@example.com'),
                [],
            );

            $service->sendInternalNewTicketNotification($this->mailboxTicket());

            self::assertSame(
                ['teambox@example.com'],
                $this->recipientAddresses($recorder->sent),
                'zero-member project in mode ' . $mode . ' must still reach the mailbox (no early return)'
            );
        }
    }

    public function testMailboxDedupeSkipsDuplicateWhenMemberAlreadyReceived(): void
    {
        [$service, $recorder] = $this->buildMailboxService(
            $this->mailboxProjectRow('plus_members', 'teambox@example.com'),
            [
                // Case differs from the stored mailbox: dedupe is case-insensitive.
                $this->mailboxMember('agent1', 'TeamBox@Example.com', 'Agent One'),
                $this->mailboxMember('agent2', 'agent2@example.com', 'Agent Two'),
            ],
        );

        $service->sendInternalNewTicketNotification($this->mailboxTicket());

        // The member copy (claimed on successful send) suppresses the mailbox leg.
        self::assertSame(
            ['TeamBox@Example.com', 'agent2@example.com'],
            $this->recipientAddresses($recorder->sent)
        );
        self::assertSame(
            ['TeamBox@Example.com', 'agent2@example.com'],
            $this->recipientAddresses($recorder->attempted)
        );
    }

    public function testMailboxDedupePrefOffMemberDoesNotClaimMailbox(): void
    {
        $userWants = static fn (?string $userId, string $key): bool => $userId !== 'pref_off_agent';
        [$service, $recorder] = $this->buildMailboxService(
            $this->mailboxProjectRow('plus_members', 'teambox@example.com'),
            [
                $this->mailboxMember('pref_off_agent', 'teambox@example.com', 'Pref Off'),
                $this->mailboxMember('agent2', 'agent2@example.com', 'Agent Two'),
            ],
            userWantsEmail: $userWants,
        );

        $service->sendInternalNewTicketNotification($this->mailboxTicket());

        // A pref-off member never receives copy, so it cannot claim the
        // mailbox address — the shared inbox still gets its copy.
        self::assertSame(
            ['agent2@example.com', 'teambox@example.com'],
            $this->recipientAddresses($recorder->sent)
        );
    }

    public function testMailboxDedupeExcludedAuthorDoesNotClaimMailbox(): void
    {
        [$service, $recorder] = $this->buildMailboxService(
            $this->mailboxProjectRow('plus_members', 'teambox@example.com'),
            [
                $this->mailboxMember('author1', 'teambox@example.com', 'Author'),
                $this->mailboxMember('agent2', 'agent2@example.com', 'Agent Two'),
            ],
        );

        $service->sendInternalCustomerCommentNotification($this->mailboxTicket(), 'Author', 'Hello', 'author1');

        // The excluded comment author is skipped in the member loop and does
        // not claim the address — mailbox still receives, author is not mailed
        // as a member.
        self::assertSame(
            ['agent2@example.com', 'teambox@example.com'],
            $this->recipientAddresses($recorder->sent)
        );
        self::assertSame(
            ['agent2@example.com', 'teambox@example.com'],
            $this->recipientAddresses($recorder->attempted)
        );
    }

    public function testMailboxDedupeFailedMemberSendDoesNotClaimMailbox(): void
    {
        $mailboxAttempts = 0;
        // Fail only the first send to the shared address (the member copy);
        // the later mailbox-leg send to the same address succeeds.
        $shouldFail = static function (array $to) use (&$mailboxAttempts): bool {
            $addrs = array_map(static fn ($a): string => strtolower((string)$a), array_keys($to));
            if (in_array('teambox@example.com', $addrs, true)) {
                $mailboxAttempts++;
                return $mailboxAttempts === 1;
            }
            return false;
        };
        [$service, $recorder] = $this->buildMailboxService(
            $this->mailboxProjectRow('plus_members', 'teambox@example.com'),
            [$this->mailboxMember('agent1', 'teambox@example.com', 'Agent One')],
            shouldFailSend: $shouldFail,
        );

        $service->sendInternalNewTicketNotification($this->mailboxTicket());

        // Claimed-on-successful-send: the failed member send does not claim
        // the address, so the mailbox leg retries and delivers exactly once.
        self::assertSame(
            ['teambox@example.com', 'teambox@example.com'],
            $this->recipientAddresses($recorder->attempted)
        );
        self::assertSame(['teambox@example.com'], $this->recipientAddresses($recorder->sent));
        self::assertSame(2, $mailboxAttempts);
    }

    public function testMailboxSmtpFailureDoesNotBlockMembers(): void
    {
        $shouldFail = static function (array $to): bool {
            $addrs = array_map(static fn ($a): string => strtolower((string)$a), array_keys($to));
            return in_array('teambox@example.com', $addrs, true);
        };
        [$service, $recorder] = $this->buildMailboxService(
            $this->mailboxProjectRow('plus_members', 'teambox@example.com'),
            [
                $this->mailboxMember('agent1', 'agent1@example.com', 'Agent One'),
                $this->mailboxMember('agent2', 'agent2@example.com', 'Agent Two'),
            ],
            shouldFailSend: $shouldFail,
        );

        // Must not throw out of the fan-out.
        $service->sendInternalNewTicketNotification($this->mailboxTicket());

        // Members are served before the mailbox leg; its SMTP failure is
        // caught inside sendEmail and logged, members are unaffected.
        self::assertSame(
            ['agent1@example.com', 'agent2@example.com', 'teambox@example.com'],
            $this->recipientAddresses($recorder->attempted)
        );
        self::assertSame(
            ['agent1@example.com', 'agent2@example.com'],
            $this->recipientAddresses($recorder->sent)
        );
        self::assertNotSame([], $this->findLogEntries($recorder->errors, 'Failed to send email to'));
        self::assertNotSame([], $this->findLogEntries($recorder->warnings, 'Project notification mailbox send did not succeed'));
    }

    public function testMailboxDisplayNameHeaderInjectionNeutralized(): void
    {
        [$service, $recorder] = $this->buildMailboxService(
            $this->mailboxProjectRow('only', 'teambox@example.com', "x\r\nBcc: victim@evil.example"),
            [$this->mailboxMember('agent1', 'agent1@example.com', 'Agent One')],
            useRealSanitizer: true,
        );

        $service->sendInternalNewTicketNotification($this->mailboxTicket());

        self::assertCount(1, $recorder->attempted);
        $to = $recorder->attempted[0];
        // Single address, keyed by the mailbox only — no injected Bcc recipient/key.
        self::assertSame(['teambox@example.com'], array_keys($to));
        $displayName = (string)$to['teambox@example.com'];
        // Real EmailHeaderSanitizer space-substitutes CR/LF: the payload
        // collapses into inert display-name text, it can never become a
        // header line.
        self::assertSame('x Bcc: victim@evil.example', $displayName);
        self::assertStringNotContainsString("\r", $displayName);
        self::assertStringNotContainsString("\n", $displayName);
        self::assertStringNotContainsString("\r\nBcc:", $displayName);
        self::assertSame(['teambox@example.com'], $this->recipientAddresses($recorder->sent));
    }

    public function testMailboxGlobalTypeDisabledGatesMailboxLeg(): void
    {
        [$service, $recorder] = $this->buildMailboxService(
            $this->mailboxProjectRow('only', 'teambox@example.com'),
            [$this->mailboxMember('agent1', 'agent1@example.com', 'Agent One')],
            globalTypeEnabled: static fn (string $key): bool => false,
        );

        $service->sendInternalNewTicketNotification($this->mailboxTicket());

        self::assertSame([], $recorder->attempted);
        self::assertSame([], $recorder->sent);
        self::assertNotSame([], $this->findLogEntries($recorder->infos, 'Project notification mailbox leg gated off'));
    }

    public function testMailboxMasterToggleDisabledSendsNothing(): void
    {
        [$service, $recorder] = $this->buildMailboxService(
            $this->mailboxProjectRow('plus_members', 'teambox@example.com'),
            [$this->mailboxMember('agent1', 'agent1@example.com', 'Agent One')],
            emailEnabled: false,
        );

        $service->sendInternalNewTicketNotification($this->mailboxTicket());

        self::assertSame([], $recorder->attempted);
        self::assertSame([], $recorder->sent);
        self::assertSame(0, $recorder->createMessageCount);
        self::assertNotSame([], $this->findLogEntries($recorder->infos, 'Project notification mailbox leg gated off'));
    }

    public function testToggleFlipMidFanoutMailboxObeysGlobalRead(): void
    {
        // Members are evaluated first (userWantsEmail). The mailbox leg reads
        // globalTypeEnabled once, after the member loop — if the per-type
        // global was flipped off mid-fanout, the leg must obey the new value.
        $memberPrefChecks = 0;
        $globalChecks = 0;
        $userWants = static function (?string $userId, string $key) use (&$memberPrefChecks): bool {
            $memberPrefChecks++;
            return true;
        };
        $globalEnabled = static function (string $key) use (&$memberPrefChecks, &$globalChecks): bool {
            $globalChecks++;
            return $memberPrefChecks === 0;
        };
        [$service, $recorder] = $this->buildMailboxService(
            $this->mailboxProjectRow('plus_members', 'teambox@example.com'),
            [$this->mailboxMember('agent1', 'agent1@example.com', 'Agent One')],
            userWantsEmail: $userWants,
            globalTypeEnabled: $globalEnabled,
        );

        $service->sendInternalNewTicketNotification($this->mailboxTicket());

        self::assertSame(['agent1@example.com'], $this->recipientAddresses($recorder->sent));
        self::assertSame(['agent1@example.com'], $this->recipientAddresses($recorder->attempted));
        self::assertSame(1, $memberPrefChecks);
        self::assertSame(1, $globalChecks, 'mailbox leg must read the global exactly once, after the member loop');
        self::assertNotSame([], $this->findLogEntries($recorder->infos, 'Project notification mailbox leg gated off'));
    }

    public function testMailboxAddressAbsentFromPortalPayloads(): void
    {
        // AC-20.8 pin (source-level, honest scope): portal-facing surfaces and
        // the CSV export must never serialize the shared-inbox fields. This
        // does not prove runtime DOM absence beyond these sources, but fails
        // loudly if any of them starts carrying the mailbox configuration.
        $root = dirname(__DIR__, 2);
        $files = [
            'templates/portal/create-ticket.php',
            'templates/portal/ticket-detail.php',
            'lib/Controller/CustomerPortalController.php',
            'lib/Service/Export/CsvExportService.php',
        ];
        foreach ($files as $relative) {
            $path = $root . '/' . $relative;
            self::assertFileExists($path, $relative . ' must exist for the FM-20 portal-absence pin');
            $source = (string)file_get_contents($path);
            self::assertStringNotContainsString('notification_email', $source, $relative . ' must not expose notification_email');
            self::assertStringNotContainsString('notification_delivery', $source, $relative . ' must not expose notification_delivery');
        }
    }

    /**
     * #34 — internal new-ticket mail names the project in subject AND body
     * for every recipient (member + mailbox legs share the same compose).
     */
    public function testInternalNewTicketMailCarriesProjectScope(): void
    {
        [$service, $recorder] = $this->buildMailboxService(
            $this->mailboxProjectRow('none', '', 'Support Project'),
            [$this->mailboxMember('agent1', 'agent1@example.com', 'Agent One')],
        );

        $service->sendInternalNewTicketNotification($this->mailboxTicket());

        self::assertCount(1, $recorder->subjects);
        $subject = (string)array_values($recorder->subjects)[0];
        self::assertStringContainsString('[Support Project]', $subject);

        $html = (string)array_values($recorder->htmlBodies)[0];
        self::assertStringContainsString('Support Project', $html);
        $plain = (string)array_values($recorder->plainBodies)[0];
        self::assertStringContainsString('Support Project', $plain);

        // #40: the requester row sits directly after the project row in
        // both bodies and carries the stored customer name + email.
        self::assertStringContainsString('scope_role_requester', $html);
        self::assertStringContainsString('Customer', $html);
        self::assertStringContainsString('customer@example.com', $html);
        self::assertStringContainsString('scope_role_requester', $plain);
        self::assertStringContainsString('Customer', $plain);
        self::assertStringContainsString('customer@example.com', $plain);
        self::assertGreaterThan(
            strpos($html, 'Support Project'),
            strpos($html, 'scope_role_requester'),
            'HTML requester row must follow the project row'
        );
        self::assertGreaterThan(
            strpos($plain, 'Support Project'),
            strpos($plain, 'scope_role_requester'),
            'text requester row must follow the project row'
        );
    }

    /**
     * #40 — when customer name/email are empty, a created_by that resolves
     * to a real NC user renders the display name and account email, never
     * the raw uid, in both bodies.
     */
    public function testInternalNewTicketMailResolvesCreatorUidWhenCustomerEmpty(): void
    {
        $user = $this->createMock(IUser::class);
        $user->method('getDisplayName')->willReturn('Internal Agent');
        $user->method('getEMailAddress')->willReturn('agent@nc.example');

        $userManager = $this->createMock(IUserManager::class);
        $userManager->method('userExists')->willReturnCallback(
            static fn (string $uid): bool => $uid === 'agent-uid'
        );
        $userManager->method('get')->willReturnCallback(
            static function (string $uid) use ($user): ?IUser {
                return $uid === 'agent-uid' ? $user : null;
            }
        );

        [$service, $recorder] = $this->buildMailboxService(
            $this->mailboxProjectRow('none', '', 'Support Project'),
            [$this->mailboxMember('agent1', 'agent1@example.com', 'Agent One')],
            null,
            null,
            true,
            false,
            null,
            $userManager
        );

        $ticket = $this->mailboxTicket();
        // No stored customer identity — the creator uid is the fallback.
        $ticket->setCustomerName('');
        $ticket->setCustomerEmail('');
        $ticket->setCreatedBy('agent-uid');
        $service->sendInternalNewTicketNotification($ticket);

        $html = (string)array_values($recorder->htmlBodies)[0];
        $plain = (string)array_values($recorder->plainBodies)[0];

        self::assertStringContainsString('Internal Agent', $html);
        self::assertStringContainsString('agent@nc.example', $html);
        self::assertStringContainsString('Internal Agent', $plain);
        self::assertStringContainsString('agent@nc.example', $plain);
        self::assertStringNotContainsString('agent-uid', $html, 'raw uid must not leak into HTML body');
        self::assertStringNotContainsString('agent-uid', $plain, 'raw uid must not leak into text body');
    }

    /**
     * #40 REGRESSION — created_by is the write ACTOR, not always the
     * requester. An agent filing on behalf of a customer stores the agent
     * uid in created_by while customer_name/customer_email carry the real
     * requester; the stored customer identity must win in both bodies.
     */
    public function testInternalNewTicketMailPrefersStoredCustomerOverCreatorActor(): void
    {
        $agent = $this->createMock(IUser::class);
        $agent->method('getDisplayName')->willReturn('Agent Smith');
        $agent->method('getEMailAddress')->willReturn('agent-smith@nc.example');

        $userManager = $this->createMock(IUserManager::class);
        $userManager->method('userExists')->willReturnCallback(
            // The customer display name is NOT a uid; only the agent is.
            static fn (string $uid): bool => $uid === 'agent-uid'
        );
        $userManager->method('get')->willReturnCallback(
            static function (string $uid) use ($agent): ?IUser {
                return $uid === 'agent-uid' ? $agent : null;
            }
        );

        [$service, $recorder] = $this->buildMailboxService(
            $this->mailboxProjectRow('none', '', 'Support Project'),
            [$this->mailboxMember('agent1', 'agent1@example.com', 'Agent One')],
            null,
            null,
            true,
            false,
            null,
            $userManager
        );

        $ticket = $this->mailboxTicket();
        $ticket->setCreatedBy('agent-uid');
        $ticket->setCustomerName('Jane Customer');
        $ticket->setCustomerEmail('jane@example.com');
        $service->sendInternalNewTicketNotification($ticket);

        $html = (string)array_values($recorder->htmlBodies)[0];
        $plain = (string)array_values($recorder->plainBodies)[0];

        self::assertStringContainsString('Jane Customer', $html);
        self::assertStringContainsString('jane@example.com', $html);
        self::assertStringContainsString('Jane Customer', $plain);
        self::assertStringContainsString('jane@example.com', $plain);
        // The actor's directory identity must not be shown as requester.
        self::assertStringNotContainsString('Agent Smith', $html);
        self::assertStringNotContainsString('Agent Smith', $plain);
        self::assertStringNotContainsString('agent-smith@nc.example', $html);
        self::assertStringNotContainsString('agent-smith@nc.example', $plain);
        self::assertStringNotContainsString('agent-uid', $html);
        self::assertStringNotContainsString('agent-uid', $plain);
    }

    /**
     * #40 — a raw NC uid stored in customer_name (legacy row / picker) is
     * resolved to its display name in both bodies.
     */
    public function testInternalNewTicketMailResolvesRawUidInCustomerName(): void
    {
        $user = $this->createMock(IUser::class);
        $user->method('getDisplayName')->willReturn('Picked Customer');
        $user->method('getEMailAddress')->willReturn('picked@nc.example');

        $userManager = $this->createMock(IUserManager::class);
        $userManager->method('userExists')->willReturnCallback(
            static fn (string $uid): bool => $uid === 'picked-uid'
        );
        $userManager->method('get')->willReturnCallback(
            static function (string $uid) use ($user): ?IUser {
                return $uid === 'picked-uid' ? $user : null;
            }
        );

        [$service, $recorder] = $this->buildMailboxService(
            $this->mailboxProjectRow('none', '', 'Support Project'),
            [$this->mailboxMember('agent1', 'agent1@example.com', 'Agent One')],
            null,
            null,
            true,
            false,
            null,
            $userManager
        );

        $ticket = $this->mailboxTicket();
        $ticket->setCustomerName('picked-uid');
        $ticket->setCustomerEmail('');
        $ticket->setCreatedBy('agent-uid');
        $service->sendInternalNewTicketNotification($ticket);

        $html = (string)array_values($recorder->htmlBodies)[0];
        $plain = (string)array_values($recorder->plainBodies)[0];

        self::assertStringContainsString('Picked Customer', $html);
        self::assertStringContainsString('picked@nc.example', $html);
        self::assertStringContainsString('Picked Customer', $plain);
        self::assertStringContainsString('picked@nc.example', $plain);
        self::assertStringNotContainsString('picked-uid', $html);
        self::assertStringNotContainsString('picked-uid', $plain);
    }

    /**
     * #40 — external requester values are HTML-escaped in the HTML body
     * while the plain-text body keeps them raw.
     */
    public function testInternalNewTicketRequesterRowEscapesHtmlValues(): void
    {
        [$service, $recorder] = $this->buildMailboxService(
            $this->mailboxProjectRow('none', '', 'Support Project'),
            [$this->mailboxMember('agent1', 'agent1@example.com', 'Agent One')],
        );

        $ticket = $this->mailboxTicket();
        $ticket->setCustomerName('<script>alert(1)</script>');
        $ticket->setCustomerEmail('evil@example.com');
        $service->sendInternalNewTicketNotification($ticket);

        $html = (string)array_values($recorder->htmlBodies)[0];
        $plain = (string)array_values($recorder->plainBodies)[0];

        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        self::assertStringNotContainsString('<script>alert(1)</script>', $html);
        self::assertStringContainsString('evil@example.com', $html);
        self::assertStringContainsString('<script>alert(1)</script>', $plain, 'text body stays plain text');
        self::assertStringContainsString('evil@example.com', $plain);
    }

    /**
     * #40 — direct resolver contract (SPEC §9.3, customer-first):
     * raw uid in customer_name resolution, stored customer precedence over
     * the created_by actor, created_by fallback only with empty customer
     * fields, email-only fallback, unknown fallback and system markers.
     */
    public function testRequesterIdentityResolutionBranches(): void
    {
        $agent = $this->createMock(IUser::class);
        $agent->method('getDisplayName')->willReturn('Agent Smith');
        $agent->method('getEMailAddress')->willReturn('agent-smith@nc.example');

        $picked = $this->createMock(IUser::class);
        $picked->method('getDisplayName')->willReturn('Picked Customer');
        $picked->method('getEMailAddress')->willReturn('picked@nc.example');

        $directory = [
            'agent-uid' => $agent,
            'picked-uid' => $picked,
        ];

        $userManager = $this->createMock(IUserManager::class);
        $userManager->method('userExists')->willReturnCallback(
            static function (string $uid) use ($directory): bool {
                // Known markers must be short-circuited before any backend call.
                if (in_array($uid, ['inbound-email', 'defect-report', 'system'], true)
                    || str_starts_with($uid, 'portal:')) {
                    throw new \RuntimeException('non-user marker must not reach userExists()');
                }
                return isset($directory[$uid]);
            }
        );
        $userManager->method('get')->willReturnCallback(
            static function (string $uid) use ($directory): ?IUser {
                return $directory[$uid] ?? null;
            }
        );

        $service = $this->buildService(
            $this->createMock(IMailer::class),
            $this->createMock(IConfig::class),
            null,
            $userManager
        );
        $resolve = static function (Ticket $ticket) use ($service): array {
            $method = new \ReflectionMethod(EmailService::class, 'requesterIdentity');
            return $method->invoke($service, $ticket);
        };

        // 1. Ordinary stored customer (fixture defaults) wins outright; the
        //    created_by actor uid is ignored for identity.
        $onBehalf = $this->mailboxTicket();
        $onBehalf->setCreatedBy('agent-uid');
        self::assertSame(
            ['name' => 'Customer', 'email' => 'customer@example.com', 'internal' => false],
            $resolve($onBehalf)
        );

        // 1b. The key agent-on-behalf case with explicit customer fields.
        $jane = $this->mailboxTicket();
        $jane->setCreatedBy('agent-uid');
        $jane->setCustomerName('Jane Customer');
        $jane->setCustomerEmail('jane@example.com');
        self::assertSame(
            ['name' => 'Jane Customer', 'email' => 'jane@example.com', 'internal' => false],
            $resolve($jane)
        );

        // 2. Raw uid stored in customer_name → directory display name;
        //    account email fills the missing stored email.
        $rawUid = $this->mailboxTicket();
        $rawUid->setCustomerName('picked-uid');
        $rawUid->setCustomerEmail('');
        self::assertSame(
            ['name' => 'Picked Customer', 'email' => 'picked@nc.example', 'internal' => true],
            $resolve($rawUid)
        );

        // 2b. Raw uid in customer_name WITH a stored email: stored email wins.
        $rawUidStoredEmail = $this->mailboxTicket();
        $rawUidStoredEmail->setCustomerName('picked-uid');
        $rawUidStoredEmail->setCustomerEmail('stored@example.com');
        self::assertSame(
            ['name' => 'Picked Customer', 'email' => 'stored@example.com', 'internal' => true],
            $resolve($rawUidStoredEmail)
        );

        // 3a. Empty customer fields → created_by uid resolves to the actor.
        $creatorFallback = new Ticket();
        $creatorFallback->setCustomerName('');
        $creatorFallback->setCustomerEmail('');
        $creatorFallback->setCreatedBy('agent-uid');
        self::assertSame(
            ['name' => 'Agent Smith', 'email' => 'agent-smith@nc.example', 'internal' => true],
            $resolve($creatorFallback)
        );

        // 3b. Empty name + present email + non-resolvable creator → email name.
        $emailOnly = new Ticket();
        $emailOnly->setCustomerName('   ');
        $emailOnly->setCustomerEmail('only@example.com');
        $emailOnly->setCreatedBy('inbound-email');
        self::assertSame(
            ['name' => 'only@example.com', 'email' => 'only@example.com', 'internal' => false],
            $resolve($emailOnly)
        );

        // 3c. Both empty + system marker → translated unknown fallback.
        foreach (['inbound-email', 'defect-report', 'system', 'portal:7'] as $marker) {
            $empty = new Ticket();
            $empty->setCustomerName('');
            $empty->setCustomerEmail('');
            $empty->setCreatedBy($marker);
            self::assertSame(
                ['name' => 'unknown_requester', 'email' => null, 'internal' => false],
                $resolve($empty),
                "marker $marker must resolve to the unknown fallback"
            );
        }
    }

    /**
     * #40 — a user-backend failure while resolving a raw customer_name uid
     * must not throw and must keep the raw stored name (display-only data).
     */
    public function testRequesterIdentityKeepsRawNameWhenUserBackendThrows(): void
    {
        $userManager = $this->createMock(IUserManager::class);
        $userManager->method('userExists')->willThrowException(new \RuntimeException('backend down'));

        $service = $this->buildService(
            $this->createMock(IMailer::class),
            $this->createMock(IConfig::class),
            null,
            $userManager
        );
        $method = new \ReflectionMethod(EmailService::class, 'requesterIdentity');

        $ticket = $this->mailboxTicket();
        $ticket->setCustomerName('some-uid');
        $ticket->setCustomerEmail('some@example.com');

        self::assertSame(
            ['name' => 'some-uid', 'email' => 'some@example.com', 'internal' => false],
            $method->invoke($service, $ticket)
        );
    }

    /**
     * #40 — row helpers: email identical to the name is not duplicated;
     * text uses the RFC-style angle address, HTML uses parentheses.
     */
    public function testRequesterRowHelpersFormatting(): void
    {
        $service = $this->buildService(
            $this->createMock(IMailer::class),
            $this->createMock(IConfig::class)
        );
        $html = static function (array $identity) use ($service): string {
            $m = new \ReflectionMethod(EmailService::class, 'requesterRowHtml');
            return $m->invoke($service, $identity);
        };
        $text = static function (array $identity) use ($service): string {
            $m = new \ReflectionMethod(EmailService::class, 'requesterRowText');
            return $m->invoke($service, $identity);
        };

        $both = ['name' => 'Customer', 'email' => 'customer@example.com', 'internal' => false];
        self::assertSame(
            '<p><strong>scope_role_requester:</strong> Customer (customer@example.com)</p>',
            $html($both)
        );
        self::assertSame("scope_role_requester: Customer <customer@example.com>\n", $text($both));

        $same = ['name' => 'dup@example.com', 'email' => 'dup@example.com', 'internal' => false];
        self::assertSame(
            '<p><strong>scope_role_requester:</strong> dup@example.com</p>',
            $html($same)
        );
        self::assertSame("scope_role_requester: dup@example.com\n", $text($same));

        $none = ['name' => 'unknown_requester', 'email' => null, 'internal' => false];
        self::assertSame(
            '<p><strong>scope_role_requester:</strong> unknown_requester</p>',
            $html($none)
        );
        self::assertSame("scope_role_requester: unknown_requester\n", $text($none));
    }

    /**
     * #34 — a deleted/missing project row degrades to the unscoped subject
     * shape "[<App>] <subject>"; no dangling second bracket segment.
     */
    public function testInternalNewTicketMailWithoutProjectHasNoScopeSegment(): void
    {
        [$service, $recorder] = $this->buildMailboxService(
            null,
            [$this->mailboxMember('agent1', 'agent1@example.com', 'Agent One')],
        );

        $service->sendInternalNewTicketNotification($this->mailboxTicket());

        self::assertCount(1, $recorder->subjects);
        $subject = (string)array_values($recorder->subjects)[0];
        self::assertSame(1, substr_count($subject, '['), 'unscoped ticket mail must not emit an empty project bracket');
    }

    /**
     * #34 — the same compose feeds the project mailbox leg, so its subject
     * carries the scope too.
     */
    public function testInternalCustomerReplyMailCarriesProjectScope(): void
    {
        [$service, $recorder] = $this->buildMailboxService(
            $this->mailboxProjectRow('only', 'teambox@example.com', 'Support Project'),
            [],
        );

        $service->sendInternalCustomerCommentNotification($this->mailboxTicket(), 'Customer', 'reply body');

        self::assertCount(1, $recorder->subjects);
        $subject = (string)array_values($recorder->subjects)[0];
        self::assertStringContainsString('[Support Project]', $subject);
    }

    /**
     * #34 — assignment mail (sendTicketAssignedNotification path) puts the
     * project segment in the subject and the row in both bodies.
     */
    public function testAssignmentMailCarriesProjectScope(): void
    {
        $recorder = new \stdClass();
        $recorder->subjects = [];
        $recorder->htmlBodies = [];
        $recorder->plainBodies = [];

        $message = $this->createMock(IMessage::class);
        $message->method('setSubject')->willReturnCallback(
            static function (string $s) use ($message, $recorder): IMessage {
                $recorder->subjects[] = $s;
                return $message;
            }
        );
        $message->method('setHtmlBody')->willReturnCallback(
            static function (string $b) use ($message, $recorder): IMessage {
                $recorder->htmlBodies[] = $b;
                return $message;
            }
        );
        $message->method('setPlainBody')->willReturnCallback(
            static function (string $b) use ($message, $recorder): IMessage {
                $recorder->plainBodies[] = $b;
                return $message;
            }
        );
        $message->method('setTo')->willReturnSelf();
        $message->method('setFrom')->willReturnSelf();
        $message->method('setReplyTo')->willReturnSelf();
        $message->method('setAutoSubmitted')->willReturnSelf();

        $mailer = $this->createMock(IMailer::class);
        $mailer->method('createMessage')->willReturn($message);
        $mailer->expects(self::once())->method('send')->with($message);

        $config = $this->createMock(IConfig::class);
        $config->method('getAppValue')->willReturnCallback(
            static fn (string $app, string $key, string $default = ''): string =>
                $key === 'email_notifications_enabled' ? 'yes' : $default
        );

        $projectService = $this->createMock(ProjectService::class);
        $projectService->expects(self::once())->method('getProject')->with(10)
            ->willReturn($this->mailboxProjectRow('none', '', 'Support Project'));

        $service = $this->buildService($mailer, $config, null, null, $projectService);

        $result = $service->sendAssignmentNotification($this->mailboxTicket(), 'agent@example.com', 'Agent One', 'agent1', 'Lead Dev');
        self::assertTrue($result);

        self::assertCount(1, $recorder->subjects);
        self::assertStringContainsString('[Support Project]', $recorder->subjects[0]);
        self::assertStringContainsString('Support Project', $recorder->htmlBodies[0]);
        self::assertStringContainsString('Support Project', $recorder->plainBodies[0]);

        // #40 — assignment mail carries the same requester row as the
        // internal new-ticket mail, in both bodies.
        self::assertStringContainsString('scope_role_requester', $recorder->htmlBodies[0]);
        self::assertStringContainsString('Customer', $recorder->htmlBodies[0]);
        self::assertStringContainsString('customer@example.com', $recorder->htmlBodies[0]);
        self::assertStringContainsString('scope_role_requester', $recorder->plainBodies[0]);
        self::assertStringContainsString('Customer', $recorder->plainBodies[0]);
        self::assertStringContainsString('customer@example.com', $recorder->plainBodies[0]);
    }

    /**
     * #34 — project names are admin-entered strings landing in a mail
     * header; CR/LF must be stripped by the real sanitizer, never reach
     * the wire (header-injection class).
     */
    public function testAssignmentSubjectSanitizesProjectName(): void
    {
        $recorder = new \stdClass();
        $recorder->subjects = [];

        $message = $this->createMock(IMessage::class);
        $message->method('setSubject')->willReturnCallback(
            static function (string $s) use ($message, $recorder): IMessage {
                $recorder->subjects[] = $s;
                return $message;
            }
        );
        $message->method('setTo')->willReturnSelf();
        $message->method('setFrom')->willReturnSelf();
        $message->method('setReplyTo')->willReturnSelf();
        $message->method('setAutoSubmitted')->willReturnSelf();
        $message->method('setHtmlBody')->willReturnSelf();
        $message->method('setPlainBody')->willReturnSelf();

        $mailer = $this->createMock(IMailer::class);
        $mailer->method('createMessage')->willReturn($message);
        $mailer->expects(self::once())->method('send');

        $config = $this->createMock(IConfig::class);
        $config->method('getAppValue')->willReturnCallback(
            static fn (string $app, string $key, string $default = ''): string =>
                $key === 'email_notifications_enabled' ? 'yes' : $default
        );

        $projectService = $this->createMock(ProjectService::class);
        $projectService->method('getProject')->willReturn(
            $this->mailboxProjectRow('none', '', "Support\r\nBcc: victim@example.com")
        );

        $service = $this->buildService($mailer, $config, null, null, $projectService, new EmailHeaderSanitizer());

        $service->sendAssignmentNotification($this->mailboxTicket(), 'agent@example.com', 'Agent One', 'agent1');

        self::assertCount(1, $recorder->subjects);
        $subject = $recorder->subjects[0];
        self::assertStringNotContainsString("\r", $subject);
        self::assertStringNotContainsString("\n", $subject);
        self::assertStringContainsString('[Support Bcc: victim@example.com]', $subject);
    }

    private function mailboxTicket(): Ticket
    {
        $ticket = new Ticket();
        $ticket->setId(42);
        $ticket->setTicketNumber('42');
        $ticket->setTitle('Issue');
        $ticket->setCustomerName('Customer');
        $ticket->setCustomerEmail('customer@example.com');
        $ticket->setProjectId(10);
        $ticket->setCreatedByGuest(false);
        $ticket->setPriority(Ticket::PRIORITY_NORMAL);
        $ticket->setStatus(Ticket::STATUS_NEW);
        return $ticket;
    }

    /**
     * @return array<string, mixed>
     */
    private function mailboxProjectRow(string $mode, string $email, string $name = 'Support Project'): array
    {
        return [
            'id' => 10,
            'name' => $name,
            'notification_delivery' => $mode,
            'notification_email' => $email,
        ];
    }

    /**
     * @return array{user_id: string, user_email: string, user_name: string}
     */
    private function mailboxMember(string $userId, string $email, string $name): array
    {
        return [
            'user_id' => $userId,
            'user_email' => $email,
            'user_name' => $name,
        ];
    }

    /**
     * Flatten recorded setTo maps (one address per message in these tests)
     * into the ordered recipient-address list.
     *
     * @param list<array<string, string>> $setToList
     * @return list<string>
     */
    private function recipientAddresses(array $setToList): array
    {
        $addresses = [];
        foreach ($setToList as $to) {
            foreach (array_keys($to) as $address) {
                $addresses[] = (string)$address;
            }
        }
        return $addresses;
    }

    /**
     * @param list<array{message: string, context: array<string, mixed>}> $entries
     * @return list<array{message: string, context: array<string, mixed>}>
     */
    private function findLogEntries(array $entries, string $needle): array
    {
        return array_values(array_filter(
            $entries,
            static fn (array $entry): bool => str_contains($entry['message'], $needle)
        ));
    }

    /**
     * FM-20 variant of buildService(): project row + effective members are
     * stubbed, globalTypeEnabled is stubbed explicitly (an unstubbed bool
     * mock would return false and silently gate the mailbox leg off), and
     * every created message records its setTo so tests can assert ordered
     * recipients, per-recipient SMTP failures and sanitized display names.
     *
     * @param array<string, mixed>|null $projectRow
     * @param list<array{user_id: string, user_email: string, user_name: string}> $members
     * @return array{0: EmailService, 1: object} service + recorder (attempted/sent setTo lists, log captures)
     */
    private function buildMailboxService(
        ?array $projectRow,
        array $members,
        ?callable $userWantsEmail = null,
        ?callable $globalTypeEnabled = null,
        bool $emailEnabled = true,
        bool $useRealSanitizer = false,
        ?callable $shouldFailSend = null,
        ?IUserManager $userManager = null
    ): array {
        $recorder = new \stdClass();
        $recorder->attempted = [];
        $recorder->sent = [];
        $recorder->messages = [];
        $recorder->toByMessage = [];
        $recorder->subjects = [];
        $recorder->htmlBodies = [];
        $recorder->plainBodies = [];
        $recorder->warnings = [];
        $recorder->infos = [];
        $recorder->errors = [];
        $recorder->debugs = [];
        $recorder->createMessageCount = 0;

        $mailer = $this->createMock(IMailer::class);
        $mailer->method('createMessage')->willReturnCallback(function () use ($recorder): IMessage {
            $recorder->createMessageCount++;
            $message = $this->createMock(IMessage::class);
            $recorder->messages[] = $message;
            $recorder->toByMessage[spl_object_id($message)] = [];
            $message->method('setTo')->willReturnCallback(
                static function (array $to) use ($message, $recorder): IMessage {
                    $recorder->toByMessage[spl_object_id($message)] = $to;
                    $recorder->attempted[] = $to;
                    return $message;
                }
            );
            $message->method('setSubject')->willReturnCallback(
                static function (string $subject) use ($message, $recorder): IMessage {
                    $recorder->subjects[spl_object_id($message)] = $subject;
                    return $message;
                }
            );
            $message->method('setHtmlBody')->willReturnCallback(
                static function (string $body) use ($message, $recorder): IMessage {
                    $recorder->htmlBodies[spl_object_id($message)] = $body;
                    return $message;
                }
            );
            $message->method('setPlainBody')->willReturnCallback(
                static function (string $body) use ($message, $recorder): IMessage {
                    $recorder->plainBodies[spl_object_id($message)] = $body;
                    return $message;
                }
            );
            $message->method('setFrom')->willReturnSelf();
            $message->method('setReplyTo')->willReturnSelf();
            $message->method('setAutoSubmitted')->willReturnSelf();
            return $message;
        });
        $mailer->method('send')->willReturnCallback(
            static function (IMessage $message) use ($recorder, $shouldFailSend): array {
                $to = $recorder->toByMessage[spl_object_id($message)] ?? [];
                if ($shouldFailSend !== null && $shouldFailSend($to)) {
                    throw new \RuntimeException('Simulated SMTP failure (FM-20 test)');
                }
                $recorder->sent[] = $to;
                return [];
            }
        );

        $config = $this->createMock(IConfig::class);
        $config->method('getAppValue')->willReturnCallback(
            static function (string $app, string $key, string $default = '') use ($emailEnabled): string {
                return match ($key) {
                    'email_notifications_enabled' => $emailEnabled ? 'yes' : 'no',
                    'email_from_name' => 'Helpdesk',
                    default => $default,
                };
            }
        );
        $config->method('getSystemValue')->willReturnCallback(
            static function (string $key, mixed $default = null): mixed {
                return match ($key) {
                    'mail_from_address' => 'noreply',
                    'mail_domain' => 'example.com',
                    default => $default,
                };
            }
        );
        $config->method('getUserValue')->willReturnCallback(
            static fn (string $userId, string $app, string $key, mixed $default = ''): mixed => $default
        );

        $urlGenerator = $this->createMock(IURLGenerator::class);
        $urlGenerator->method('linkToRouteAbsolute')->willReturn('https://example.com/ticket');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(
            static function ($message, array $context = []) use ($recorder): void {
                $recorder->warnings[] = ['message' => (string)$message, 'context' => $context];
            }
        );
        $logger->method('info')->willReturnCallback(
            static function ($message, array $context = []) use ($recorder): void {
                $recorder->infos[] = ['message' => (string)$message, 'context' => $context];
            }
        );
        $logger->method('error')->willReturnCallback(
            static function ($message, array $context = []) use ($recorder): void {
                $recorder->errors[] = ['message' => (string)$message, 'context' => $context];
            }
        );
        $logger->method('debug')->willReturnCallback(
            static function ($message, array $context = []) use ($recorder): void {
                $recorder->debugs[] = ['message' => (string)$message, 'context' => $context];
            }
        );

        $projectService = $this->createMock(ProjectService::class);
        // FM-20: the project row is resolved exactly once per fan-out.
        $projectService->expects(self::once())->method('getProject')->with(10)
            ->willReturnCallback(static fn (int $projectId): ?array => $projectRow);
        $projectService->expects(self::once())->method('getEffectiveProjectMembers')->with(10)->willReturn($members);

        $l10n = $this->createMock(IL10N::class);
        $l10n->method('t')->willReturnCallback(static fn (string $key, array $params = []): string => $key);
        $l10nFactory = $this->createMock(IFactory::class);
        $l10nFactory->method('get')->willReturn($l10n);

        $emailPreferences = $this->createMock(EmailPreferencesService::class);
        $emailPreferences->method('userWantsEmail')->willReturnCallback(
            $userWantsEmail ?? static fn (?string $userId, string $key): bool => true
        );
        $emailPreferences->method('globalTypeEnabled')->willReturnCallback(
            $globalTypeEnabled ?? static fn (string $key): bool => true
        );

        if ($useRealSanitizer) {
            $sanitizer = new EmailHeaderSanitizer();
        } else {
            $sanitizer = $this->createMock(EmailHeaderSanitizer::class);
            $sanitizer->method('sanitizeWithDefault')->willReturnCallback(
                static fn (?string $value, string $default): string => $value !== null && trim($value) !== '' ? trim($value) : $default
            );
            $sanitizer->method('sanitize')->willReturnCallback(
                static fn (string $value): string => trim(preg_replace('/[\r\n\x00]/', ' ', $value) ?? '')
            );
        }

        $groupManager = $this->createMock(IGroupManager::class);
        $groupManager->method('isInGroup')->willReturn(false);

        $service = new EmailService(
            $mailer,
            $config,
            $urlGenerator,
            $logger,
            'ticketcheck',
            $this->createMock(GuestProjectAccessMapper::class),
            $projectService,
            $l10nFactory,
            $emailPreferences,
            $sanitizer,
            $userManager ?? $this->createMock(IUserManager::class),
            $groupManager,
            null,
            outboundMailBudget: $this->allowMailBudget()
        );

        return [$service, $recorder];
    }

    // ---- W4/PM-07 (BQ-W4-1): automated mail queued, replies synchronous --

    private function queueTicket(): Ticket
    {
        $ticket = new Ticket();
        $ticket->setId(55);
        $ticket->setTicketNumber('55');
        $ticket->setTitle('Issue');
        $ticket->setCustomerName('Customer');
        $ticket->setCustomerEmail('guest@example.com');
        $ticket->setProjectId(10);
        $ticket->setCreatedByGuest(false);
        return $ticket;
    }

    private function queueRecipients(): array
    {
        $guestProjectAccessMapper = $this->createMock(GuestProjectAccessMapper::class);
        $guestProjectAccessMapper->method('getUsersForProject')->with(10)->willReturn(['guest1']);
        $user = $this->createMock(IUser::class);
        $user->method('getEMailAddress')->willReturn('guest@example.com');
        $user->method('getDisplayName')->willReturn('Guest');
        $userManager = $this->createMock(IUserManager::class);
        $userManager->method('get')->with('guest1')->willReturn($user);
        return [$guestProjectAccessMapper, $userManager];
    }

    private function queueConfig(): IConfig
    {
        $config = $this->createMock(IConfig::class);
        $config->method('getAppValue')->willReturnCallback(
            static function (string $app, string $key, string $default = ''): string {
                return match ($key) {
                    'email_notifications_enabled' => 'yes',
                    'inbound_email_enabled' => 'yes',
                    'inbound_email_address' => 'support@example.com',
                    'email_from_name' => 'Helpdesk',
                    default => $default,
                };
            }
        );
        $config->method('getSystemValue')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => match ($key) {
                'mail_from_address' => 'noreply',
                'mail_domain' => 'example.com',
                default => $default,
            }
        );
        return $config;
    }

    public function testAutomatedStatusMailIsQueuedNotSent(): void
    {
        $mailer = $this->createMock(IMailer::class);
        $mailer->expects(self::never())->method('send');
        $mailer->expects(self::never())->method('createMessage');

        $outbox = $this->createMock(MailOutboxMapper::class);
        $outbox->method('findByIdempotencyKey')->willReturn(null);
        $outbox->expects(self::once())->method('insert')->willReturnCallback(
            static function (MailOutbox $row): MailOutbox {
                $row->setId(3);
                return $row;
            }
        );
        $queue = new CustomerMailOutboxService($outbox, $this->createMock(IMailer::class), null, $this->createMock(LoggerInterface::class), null, null, null, null, $this->allowMailBudget());

        [$guestProjectAccessMapper, $userManager] = $this->queueRecipients();
        $service = $this->buildService(
            $mailer, $this->queueConfig(), $guestProjectAccessMapper, $userManager, null, null, null, null, null, $queue
        );

        self::assertTrue($service->sendStatusChangedNotification($this->queueTicket(), 'new', 'in_progress'));
    }

    public function testAgentCommentMailStaysSynchronous(): void
    {
        // BQ-W4-1: the attachment honesty report needs the real send result.
        $mailer = $this->createMock(IMailer::class);
        $message = $this->createMock(IMessage::class);
        $mailer->method('createMessage')->willReturn($message);
        $mailer->expects(self::once())->method('send')->with($message);

        $outbox = $this->createMock(MailOutboxMapper::class);
        $outbox->expects(self::never())->method('insert');
        $queue = new CustomerMailOutboxService($outbox, $this->createMock(IMailer::class), null, $this->createMock(LoggerInterface::class), null, null, null, null, $this->allowMailBudget());

        [$guestProjectAccessMapper, $userManager] = $this->queueRecipients();
        $service = $this->buildService(
            $mailer, $this->queueConfig(), $guestProjectAccessMapper, $userManager, null, null, null, null, null, $queue
        );

        $service->sendNewCommentNotification($this->queueTicket(), 'Agent', 'looks good', 'agent1', false, 'agent@example.com', null);
    }

    // ---- FM-04/FM-05/FM-08: comment-mail attachments ------------------
    // (spec email-attachment-fidelity-2026-12-21)

    /**
     * Comment-mail fixture: staff-authored ticket so 'agent1' is excluded as
     * sender; the lone project guest's address IS the customer e-mail, which
     * passes the party check (and claims the external leg) — exactly one
     * recipient, exactly one send.
     */
    private function commentMailTicket(): Ticket
    {
        $ticket = new Ticket();
        $ticket->setId(55);
        $ticket->setTicketNumber('55');
        $ticket->setTitle('Issue');
        $ticket->setCustomerName('Customer');
        $ticket->setCustomerEmail('guest@example.com');
        $ticket->setProjectId(10);
        $ticket->setCreatedBy('agent1');
        $ticket->setCreatedByGuest(false);
        return $ticket;
    }

    private function commentMailConfig(): IConfig
    {
        $config = $this->createMock(IConfig::class);
        $config->method('getAppValue')->willReturnCallback(
            static fn (string $app, string $key, string $default = ''): string => match ($key) {
                'email_notifications_enabled' => 'yes',
                'email_from_name' => 'Helpdesk',
                default => $default,
            }
        );
        $config->method('getSystemValue')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => match ($key) {
                'mail_from_address' => 'noreply',
                'mail_domain' => 'example.com',
                default => $default,
            }
        );
        return $config;
    }

    /** @return array{0: GuestProjectAccessMapper, 1: IUserManager} */
    private function commentRecipients(): array
    {
        $guestProjectAccessMapper = $this->createMock(GuestProjectAccessMapper::class);
        $guestProjectAccessMapper->method('getUsersForProject')->with(10)->willReturn(['guest1']);
        $user = $this->createMock(IUser::class);
        $user->method('getEMailAddress')->willReturn('guest@example.com');
        $user->method('getDisplayName')->willReturn('Guest');
        $userManager = $this->createMock(IUserManager::class);
        $userManager->method('get')->willReturnMap([['guest1', $user]]);
        return [$guestProjectAccessMapper, $userManager];
    }

    private function attachmentRow(int $id, string $name, string $mime): Attachment
    {
        $a = new Attachment();
        $a->setId($id);
        $a->setTicketId(55);
        $a->setCommentId(77);
        $a->setFileName($name);
        $a->setMimeType($mime);
        $a->setFilePath('10/55/' . $name);
        return $a;
    }

    /**
     * Real MailAttachmentService (final — no doubles) over stubbed storage:
     * delivery resolves a fake path, size/read come from injected callables.
     */
    private function realMailAttachments(
        array $rows,
        bool $enabled = true,
        string $budget = '8388608',
        ?callable $filesize = null,
        ?callable $read = null
    ): MailAttachmentService {
        $mapper = $this->createMock(AttachmentMapper::class);
        $mapper->method('findByCommentId')->willReturn($rows);
        $delivery = $this->createMock(AttachmentDeliveryService::class);
        $delivery->method('resolveFilesystemPath')->willReturnCallback(
            static fn (int $ticketId, Attachment $a): ?string => '/fake/' . $a->getId()
        );
        $config = $this->createMock(IConfig::class);
        $config->method('getAppValue')->willReturnCallback(
            static fn (string $app, string $key, string $default = '') => match ($key) {
                'email_attachments_enabled' => $enabled ? 'yes' : 'no',
                'email_attachments_max_total_bytes' => $budget,
                default => $default,
            }
        );
        return new MailAttachmentService(
            $mapper,
            $delivery,
            $config,
            $this->createMock(LoggerInterface::class),
            'ticketcheck',
            $filesize,
            $read
        );
    }

    public function testCommentMailAttachesBundleItemsAndReports(): void
    {
        $mailer = $this->createMock(IMailer::class);
        $message = $this->createMock(IMessage::class);
        $mailer->method('createMessage')->willReturn($message);
        $attachment = $this->createMock(IAttachment::class);
        // finfo re-sniffs the bytes — real PDF magic keeps the stored mime.
        $mailer->expects(self::once())
            ->method('createAttachment')
            ->with('%PDF-1.4 fake', 'report.pdf', 'application/pdf')
            ->willReturn($attachment);
        $message->expects(self::once())->method('attach')->with($attachment);
        $mailer->expects(self::once())->method('send')->with($message);

        [$guestProjectAccessMapper, $userManager] = $this->commentRecipients();
        $mailAttachments = $this->realMailAttachments(
            [$this->attachmentRow(501, 'report.pdf', 'application/pdf')],
            true,
            '8388608',
            static fn (string $p): int => 8,
            static fn (string $p): string => '%PDF-1.4 fake'
        );

        $service = $this->buildService(
            $mailer, $this->commentMailConfig(), $guestProjectAccessMapper, $userManager, null, null, $mailAttachments
        );

        $report = null;
        $result = $service->sendNewCommentNotification(
            $this->commentMailTicket(), 'Agent', 'looks good', 'agent1', false, 'agent@example.com', 77, $report
        );

        self::assertTrue($result);
        self::assertSame(['included' => ['report.pdf'], 'omitted' => []], $report);
    }

    public function testCommentMailOmittedBundleStillSendsAndReports(): void
    {
        $mailer = $this->createMock(IMailer::class);
        $message = $this->createMock(IMessage::class);
        $mailer->method('createMessage')->willReturn($message);
        $mailer->expects(self::once())->method('createAttachment')->willReturn($this->createMock(IAttachment::class));
        $mailer->expects(self::once())->method('send')->with($message);

        $html = '';
        $text = '';
        $message->method('setHtmlBody')->willReturnCallback(static function (string $h) use (&$html, $message) {
            $html = $h;
            return $message;
        });
        $message->method('setPlainBody')->willReturnCallback(static function (string $t) use (&$text, $message) {
            $text = $t;
            return $message;
        });

        [$guestProjectAccessMapper, $userManager] = $this->commentRecipients();
        $mailAttachments = $this->realMailAttachments(
            [
                $this->attachmentRow(501, 'small.txt', 'text/plain'),
                $this->attachmentRow(502, 'huge.zip', 'application/zip'),
            ],
            true,
            '8388608',
            // small.txt fits (1 byte); huge.zip exceeds the remaining budget.
            static fn (string $p): int => $p === '/fake/501' ? 1 : 9000000,
            static fn (string $p): string => 'x'
        );

        $service = $this->buildService(
            $mailer, $this->commentMailConfig(), $guestProjectAccessMapper, $userManager, null, null, $mailAttachments
        );

        $report = null;
        $result = $service->sendNewCommentNotification(
            $this->commentMailTicket(), 'Agent', 'looks good', 'agent1', false, 'agent@example.com', 77, $report
        );

        self::assertTrue($result);
        // AC: partial delivery is never a bare success — the report and BOTH
        // bodies name the omission line (l10n key stubs stand in for strings).
        self::assertSame(['included' => ['small.txt'], 'omitted' => [['filename' => 'huge.zip', 'reason' => 'too_large']]], $report);
        self::assertStringContainsString('email_attachments_included', $html);
        self::assertStringContainsString('email_attachments_omitted', $html);
        self::assertStringContainsString('email_attachments_included', $text);
        self::assertStringContainsString('email_attachments_omitted', $text);
    }

    public function testCommentMailEmptyBundleIsByteIdenticalToLegacy(): void
    {
        // AC-5: an empty bundle (or no commentId) renders the byte-identical
        // legacy body — the notice block must collapse to nothing.
        $mailer = $this->createMock(IMailer::class);
        $m1 = $this->createMock(IMessage::class);
        $m2 = $this->createMock(IMessage::class);
        $mailer->method('createMessage')->willReturnOnConsecutiveCalls($m1, $m2);
        $mailer->expects(self::never())->method('createAttachment');
        $mailer->expects(self::exactly(2))->method('send');

        $html = [];
        $text = [];
        foreach ([$m1, $m2] as $i => $m) {
            $m->method('setHtmlBody')->willReturnCallback(static function (string $h) use (&$html, $i, $m) {
                $html[$i] = $h;
                return $m;
            });
            $m->method('setPlainBody')->willReturnCallback(static function (string $t) use (&$text, $i, $m) {
                $text[$i] = $t;
                return $m;
            });
        }

        [$guestProjectAccessMapper, $userManager] = $this->commentRecipients();
        $mailAttachments = $this->realMailAttachments([]);

        $service = $this->buildService(
            $mailer, $this->commentMailConfig(), $guestProjectAccessMapper, $userManager, null, null, $mailAttachments
        );

        $service->sendNewCommentNotification($this->commentMailTicket(), 'Agent', 'hi', 'agent1', false, 'a@x.com', 77, $r1);
        $service->sendNewCommentNotification($this->commentMailTicket(), 'Agent', 'hi', 'agent1', false, 'a@x.com', null, $r2);

        self::assertSame($html[0], $html[1]);
        self::assertSame($text[0], $text[1]);
        self::assertStringNotContainsString('email_attachments', $html[0]);
        self::assertStringNotContainsString('email_attachments', $text[0]);
    }

    public function testCommentMailRetriesOnceWithoutAttachments(): void
    {
        // AC: a size/format rejection costs the files, never the notification —
        // exactly one retry, and the retry attempt attaches nothing.
        $mailer = $this->createMock(IMailer::class);
        $m1 = $this->createMock(IMessage::class);
        $m2 = $this->createMock(IMessage::class);
        $mailer->method('createMessage')->willReturnOnConsecutiveCalls($m1, $m2);
        $mailer->expects(self::once())->method('createAttachment')->willReturn($this->createMock(IAttachment::class));
        $m1->expects(self::once())->method('attach');
        $m2->expects(self::never())->method('attach');

        $sends = 0;
        $mailer->expects(self::exactly(2))->method('send')->willReturnCallback(
            static function () use (&$sends): array {
                if (++$sends === 1) {
                    throw new \RuntimeException('552 message size exceeds maximum');
                }
                return [];
            }
        );

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with('attachment_retry_without_files');
        $errs = [];
        $logger->method('error')->willReturnCallback(static function (string $m, array $c = []) use (&$errs): void {
            $errs[] = $m;
        });

        [$guestProjectAccessMapper, $userManager] = $this->commentRecipients();
        $mailAttachments = $this->realMailAttachments(
            [$this->attachmentRow(501, 'report.pdf', 'application/pdf')],
            true,
            '8388608',
            static fn (string $p): int => 8,
            static fn (string $p): string => '%PDF-1.4 fake'
        );

        $service = $this->buildService(
            $mailer, $this->commentMailConfig(), $guestProjectAccessMapper, $userManager, null, null, $mailAttachments, null, $logger
        );

        $result = $service->sendNewCommentNotification(
            $this->commentMailTicket(), 'Agent', 'hi', 'agent1', false, 'a@x.com', 77, $report
        );
        self::assertTrue($result, 'send returned false; errors: ' . json_encode($errs));
        self::assertSame(2, $sends);
        // MH-13: the leg went out bare — the report must demote the file to
        // omitted, not claim a delivery that never happened.
        self::assertSame([], $report['included']);
        self::assertSame(
            [['filename' => 'report.pdf', 'reason' => 'unavailable']],
            $report['omitted']
        );
    }

    public function testAttachmentReportDemotesWhenNoCustomerMailSent(): void
    {
        // MH-13: every candidate suppressed (author excluded) → zero sends —
        // "included" must not claim files mailed when nothing left.
        $mailer = $this->createMock(IMailer::class);
        $mailer->expects(self::never())->method('send');
        $mailer->expects(self::never())->method('createAttachment');

        [$guestProjectAccessMapper, $userManager] = $this->commentRecipients();
        $mailAttachments = $this->realMailAttachments(
            [$this->attachmentRow(501, 'report.pdf', 'application/pdf')],
            true,
            '8388608',
            static fn (string $p): int => 8,
            static fn (string $p): string => '%PDF-1.4 fake'
        );

        $service = $this->buildService(
            $mailer, $this->commentMailConfig(), $guestProjectAccessMapper, $userManager, null, null, $mailAttachments
        );

        $result = $service->sendNewCommentNotification(
            $this->commentMailTicket(), 'Agent', 'hi', 'guest1', false, 'a@x.com', 77, $report
        );
        self::assertFalse($result);
        self::assertSame([], $report['included']);
        self::assertSame(
            [['filename' => 'report.pdf', 'reason' => 'unavailable']],
            $report['omitted']
        );
    }

    public function testWatcherMailNeverCarriesCommentAttachments(): void
    {
        // FM-05/AS-05: watchers use the app — staff legs get no files and no
        // notice block even when the customer leg bundles them.
        $mailer = $this->createMock(IMailer::class);
        $message = $this->createMock(IMessage::class);
        $mailer->method('createMessage')->willReturn($message);
        $mailer->expects(self::never())->method('createAttachment');
        $message->expects(self::never())->method('attach');
        $mailer->expects(self::once())->method('send')->with($message);

        $html = '';
        $message->method('setHtmlBody')->willReturnCallback(static function (string $h) use (&$html, $message) {
            $html = $h;
            return $message;
        });

        $watcherMapper = $this->createMock(TicketWatcherMapper::class);
        $watcherMapper->method('getUserIdsByTicketId')->with(55)->willReturn(['watcher1']);
        $watcher = $this->createMock(IUser::class);
        $watcher->method('getEMailAddress')->willReturn('watcher@example.com');
        $watcher->method('getDisplayName')->willReturn('Watcher');
        $userManager = $this->createMock(IUserManager::class);
        $userManager->method('get')->willReturnMap([['watcher1', $watcher]]);

        $mailAttachments = $this->realMailAttachments(
            [$this->attachmentRow(501, 'report.pdf', 'application/pdf')],
            true,
            '8388608',
            static fn (string $p): int => 8,
            static fn (string $p): string => '%PDF-1.4 fake'
        );

        $service = $this->buildService(
            $mailer, $this->commentMailConfig(), null, $userManager, null, null, $mailAttachments, $watcherMapper
        );

        // No guest recipients at all (project-less ticket, no claimable
        // address): the only mail that leaves is the watcher leg.
        $ticket = $this->commentMailTicket();
        $ticket->setProjectId(null);
        $ticket->setCustomerEmail('');

        $service->sendNewCommentNotification($ticket, 'Agent', 'hi', 'agent1', false, 'a@x.com', 77, $report);

        self::assertStringNotContainsString('email_attachments', $html);
        // MH-13: only the (attachment-free) watcher leg mailed — the customer
        // got nothing, so the report must not claim the file was included.
        self::assertSame(
            ['included' => [], 'omitted' => [['filename' => 'report.pdf', 'reason' => 'unavailable']]],
            $report
        );
    }

    public function testCustomerMailLogCarriesAttachmentStatsWithoutPii(): void
    {
        // FM-08 AC-1/AC-3: exactly one info line carries count/bytes/omitted
        // stats — never a filename or a raw address.
        $mailer = $this->createMock(IMailer::class);
        $mailer->method('createMessage')->willReturn($this->createMock(IMessage::class));
        $mailer->method('createAttachment')->willReturn($this->createMock(IAttachment::class));
        $mailer->method('send');

        $info = [];
        $logger = $this->createMock(LoggerInterface::class);
        $logger->method('info')->willReturnCallback(
            static function (string $message, array $context = []) use (&$info): void {
                $info[] = [$message, $context];
            }
        );

        [$guestProjectAccessMapper, $userManager] = $this->commentRecipients();
        $mailAttachments = $this->realMailAttachments(
            [
                $this->attachmentRow(501, 'report.pdf', 'application/pdf'),
                $this->attachmentRow(502, 'huge.zip', 'application/zip'),
            ],
            true,
            '8388608',
            static fn (string $p): int => $p === '/fake/501' ? 8 : 9000000,
            static fn (string $p): string => '%PDF-1.4 fake'
        );

        $service = $this->buildService(
            $mailer, $this->commentMailConfig(), $guestProjectAccessMapper, $userManager, null, null, $mailAttachments, null, $logger
        );

        $service->sendNewCommentNotification(
            $this->commentMailTicket(), 'Agent', 'hi', 'agent1', false, 'a@x.com', 77, $report
        );

        $lines = array_values(array_filter($info, static fn (array $e): bool => $e[0] === 'ticketcheck.customer_mail'));
        self::assertCount(1, $lines);
        $stats = $lines[0][1]['attachments'] ?? null;
        // bytes = strlen(attached data) — the §13 contract counts the bytes
        // actually mailed, not the pre-read filesize (TOCTOU fix).
        self::assertSame(['count' => 1, 'bytes' => strlen('%PDF-1.4 fake'), 'omitted_count' => 1, 'policy' => 'enabled'], $stats);

        $blob = (string)json_encode($info);
        self::assertStringNotContainsString('report.pdf', $blob);
        self::assertStringNotContainsString('huge.zip', $blob);
        self::assertStringNotContainsString('guest@example.com', $blob);
        self::assertStringNotContainsString('a@x.com', $blob);
    }

    public function testCustomerMailLogShowsDisabledPolicy(): void
    {
        // FM-08 AC-2: disabled policy => policy=disabled, count=0 — support
        // can tell a kill-switch omission from a size omission.
        $mailer = $this->createMock(IMailer::class);
        $mailer->method('createMessage')->willReturn($this->createMock(IMessage::class));
        $mailer->expects(self::never())->method('createAttachment');
        $mailer->method('send');

        $info = [];
        $logger = $this->createMock(LoggerInterface::class);
        $logger->method('info')->willReturnCallback(
            static function (string $message, array $context = []) use (&$info): void {
                $info[] = [$message, $context];
            }
        );

        [$guestProjectAccessMapper, $userManager] = $this->commentRecipients();
        // Disabled policy: every row lands on omitted, zero disk reads.
        $mailAttachments = $this->realMailAttachments(
            [$this->attachmentRow(501, 'report.pdf', 'application/pdf')],
            false
        );

        $service = $this->buildService(
            $mailer, $this->commentMailConfig(), $guestProjectAccessMapper, $userManager, null, null, $mailAttachments, null, $logger
        );

        $service->sendNewCommentNotification(
            $this->commentMailTicket(), 'Agent', 'hi', 'agent1', false, 'a@x.com', 77, $report
        );

        $lines = array_values(array_filter($info, static fn (array $e): bool => $e[0] === 'ticketcheck.customer_mail'));
        self::assertCount(1, $lines);
        $stats = $lines[0][1]['attachments'] ?? null;
        self::assertSame(0, $stats['count']);
        self::assertSame('disabled', $stats['policy']);
    }

    private function buildService(
        IMailer $mailer,
        IConfig $config,
        ?GuestProjectAccessMapper $guestProjectAccessMapper = null,
        ?IUserManager $userManager = null,
        ?ProjectService $projectService = null,
        ?EmailHeaderSanitizer $sanitizer = null,
        ?MailAttachmentService $mailAttachments = null,
        ?TicketWatcherMapper $watcherMapper = null,
        ?LoggerInterface $logger = null,
        ?CustomerMailOutboxService $customerMailOutbox = null
    ): EmailService {
        $urlGenerator = $this->createMock(IURLGenerator::class);
        $urlGenerator->method('linkToRouteAbsolute')->willReturn('https://example.com/ticket');

        $logger = $logger ?? $this->createMock(LoggerInterface::class);
        $projectService = $projectService ?? $this->createMock(ProjectService::class);

        $l10n = $this->createMock(IL10N::class);
        $l10n->method('t')->willReturnCallback(static fn (string $key, array $params = []): string => $key);
        $l10nFactory = $this->createMock(IFactory::class);
        $l10nFactory->method('get')->willReturn($l10n);

        $emailPreferences = $this->createMock(EmailPreferencesService::class);
        $emailPreferences->method('userWantsEmail')->willReturn(true);

        $sanitizer = $sanitizer ?? $this->createMock(EmailHeaderSanitizer::class);
        if ($sanitizer instanceof \PHPUnit\Framework\MockObject\MockObject) {
            $sanitizer->method('sanitizeWithDefault')->willReturnCallback(
                static fn (?string $value, string $default): string => $value !== null && trim($value) !== '' ? trim($value) : $default
            );
            $sanitizer->method('sanitize')->willReturnCallback(
                static fn (string $value): string => trim(preg_replace('/[\r\n\x00]/', '', $value) ?? '')
            );
        }

        $groupManager = $this->createMock(IGroupManager::class);

        return new EmailService(
            $mailer,
            $config,
            $urlGenerator,
            $logger,
            'ticketcheck',
            $guestProjectAccessMapper ?? $this->createMock(GuestProjectAccessMapper::class),
            $projectService,
            $l10nFactory,
            $emailPreferences,
            $sanitizer,
            $userManager ?? $this->createMock(IUserManager::class),
            $groupManager,
            $watcherMapper,
            null,
            null,
            null,
            null,
            null,
            null,
            $mailAttachments,
            $customerMailOutbox,
            outboundMailBudget: $this->allowMailBudget()
        );
    }
}

