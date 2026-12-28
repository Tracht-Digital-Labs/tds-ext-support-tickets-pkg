<?php
declare(strict_types=1);

namespace Tds\Ext\SupportTickets\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tds\Ext\SupportTickets\Service\AutoReplyText;
use Tds\Ext\SupportTickets\Service\AutoResponder;
use Tds\Ext\SupportTickets\Service\ImapTicketIngest;

/** Which mails are answered, and what the answer says. No mailbox, no database. */
final class AutoResponderTest extends TestCase
{
    private const NOW = 1_790_000_000;
    private const OWN = ['support@firma.de', 'no-reply@firma.de'];

    /** @return array<string,array{string}> */
    public static function automaticHeaders(): array
    {
        return [
            'vacation reply' => ['Auto-Submitted: auto-replied'],
            'generated' => ['auto-submitted: auto-generated'],
            'bulk' => ['Precedence: bulk'],
            'mailing list' => ['List-Id: <liste.example.de>'],
            'newsletter' => ['List-Unsubscribe: <https://example.de/ab>'],
            'Exchange' => ['X-Auto-Response-Suppress: All'],
            'bounce' => ['Return-Path: <>'],
            'delivery report' => ["Content-Type: multipart/report;\r\n report-type=delivery-status"],
            'folded header' => ["Auto-Submitted:\r\n auto-replied"],
        ];
    }

    #[DataProvider('automaticHeaders')]
    public function testRecognisesAMachine(string $line): void
    {
        self::assertTrue(AutoResponder::isAutomatic("From: a@b.de\r\n{$line}\r\nSubject: x\r\n"));
    }

    public function testAPersonIsNoMachine(): void
    {
        $header = "Return-Path: <anna@example.de>\r\nAuto-Submitted: no\r\nContent-Type: text/plain\r\n"
            . "Subject: Precedence: bulk\r\n";
        self::assertFalse(AutoResponder::isAutomatic($header));
    }

    public function testReadsTheDateHeader(): void
    {
        self::assertSame(
            strtotime('2026-12-28 10:00:00 +0100'),
            AutoResponder::sentAt("Date: Mon, 28 Dec 2026 10:00:00 +0100 (CET)\r\nFrom: a@b.de"),
        );
        self::assertNull(AutoResponder::sentAt('From: a@b.de'));
    }

    /** @param array<string,mixed> $over */
    private static function answerable(array $over = []): bool
    {
        $mail = [...['from' => 'anna@example.de', 'automatic' => false, 'sent_at' => self::NOW - 600], ...$over];
        return AutoResponder::isAnswerable($mail, self::OWN, self::NOW);
    }

    public function testAnswersAPerson(): void
    {
        self::assertTrue(self::answerable());
    }

    /** @return array<string,array{array<string,mixed>}> */
    public static function unanswerable(): array
    {
        return [
            'a machine' => [['automatic' => true]],
            'unknown origin' => [['automatic' => null]],
            'the mailbox itself' => [['from' => 'Support@firma.de']],
            'the platform sender' => [['from' => 'no-reply@firma.de']],
            'a no-reply address' => [['from' => 'noreply@shop.example']],
            'a mail daemon' => [['from' => 'mailer-daemon@mx.example']],
            'no usable address' => [['from' => 'root@localhost']],
            'the backlog of a new mailbox' => [['sent_at' => self::NOW - 3 * 86400]],
            'no date' => [['sent_at' => null]],
        ];
    }

    /** @param array<string,mixed> $over */
    #[DataProvider('unanswerable')]
    public function testLeavesUnanswered(array $over): void
    {
        self::assertFalse(self::answerable($over));
    }

    public function testTheConfirmationThreadsAnAnswerBackOntoItsTicket(): void
    {
        $mail = (new AutoReplyText(null))->render('new', 'anna@example.de', 'Anna Berg', 42, 'Rechnung #7', 'support@firma.de');
        self::assertSame('[Ticket #42] Rechnung #7', $mail->subject);
        self::assertSame(42, ImapTicketIngest::parseTicketIdFromSubject('AW: ' . $mail->subject));
        self::assertSame('support@firma.de', $mail->replyTo);
        self::assertStringContainsString('Guten Tag Anna Berg,', (string) $mail->textBody);
        self::assertStringContainsString('Ticketnummer #42', (string) $mail->textBody);
        self::assertStringNotContainsString('{{', (string) $mail->textBody . $mail->htmlBody);
    }

    public function testARefusalQuotesNothingOfTheMail(): void
    {
        $mail = (new AutoReplyText(null))->render('rejected', 'anna@example.de', '', null, 'Kaufen Sie jetzt', '');
        self::assertStringNotContainsString('Kaufen', $mail->subject . $mail->htmlBody . $mail->textBody);
        self::assertNull($mail->replyTo);
    }

    /** @return array<string,array{string,string}> */
    public static function names(): array
    {
        return [
            'plain' => ['Anna Berg', 'Anna Berg'],
            'title and hyphen' => ['Dr. Jörg Meyer-Lüdenscheid', 'Dr. Jörg Meyer-Lüdenscheid'],
            'quoted' => ['"Anna Berg"', 'Anna Berg'],
            'a link' => ['Gewinn auf https://evil.example', ''],
            'a bare domain' => ['Besuche evil.example', ''],
            'an address' => ['anna@example.de', ''],
            'markup' => ['<b>Anna</b>', ''],
            'a message' => [str_repeat('Bitte sofort anrufen ', 5), ''],
        ];
    }

    #[DataProvider('names')]
    public function testGreetsOnlyByAName(string $raw, string $expected): void
    {
        self::assertSame($expected, AutoReplyText::personName($raw));
    }
}
