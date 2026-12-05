<?php
declare(strict_types=1);
namespace OCA\Ticketcheck\Tests\Integration;

use Test\TestCase;

class MailerHeaderProbeTest extends TestCase
{
    public function testProbeDisplayNameCrlf(): void
    {
        $mailer = \OC::$server->get(\OCP\Mail\IMailer::class);
        $msg = $mailer->createMessage();
        $evil = "Evil\r\nBcc: attacker@evil.example";
        $msg->setTo(['victim@example.invalid' => $evil]);
        $ref = new \ReflectionProperty(\OC\Mail\Message::class, 'symfonyEmail');
        $ref->setAccessible(true);
        $email = $ref->getValue($msg);
        foreach ($email->getTo() as $addr) {
            $name = $addr->getName();
            file_put_contents("/tmp/probe-out.txt",  "\nPROBE stored-has-crlf=" . (preg_match("/[\r\n]/", $name) ? 'YES' : 'no') . "\n");
            $hdr = new \Symfony\Component\Mime\Header\MailboxHeader('To', $addr);
            $rendered = $hdr->getBodyAsString();
            fwrite(STDERR, 'PROBE rendered=[' . str_replace(["\r", "\n"], ['\\r', '\\n'], $rendered) . "]\n");
            fwrite(STDERR, 'PROBE injected=' . (strpos($rendered, 'attacker@evil') !== false ? 'PRESENT' : 'absent') . "\n");
        }
        $this->assertTrue(true);
    }
}
