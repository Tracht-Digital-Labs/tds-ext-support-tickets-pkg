<?php
declare(strict_types=1);

namespace Tds\Ext\SupportTickets\Tests;

use PDO;
use Phinx\Config\Config;
use Phinx\Migration\Manager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\StringInput;
use Symfony\Component\Console\Output\NullOutput;
use Tds\Ext\SupportTickets\Domain\AutoReplyLog;
use Tds\Ext\SupportTickets\Domain\SenderRepository;
use Tds\Ext\SupportTickets\Domain\TicketRepository;
use Tds\Ext\SupportTickets\Domain\TicketSettings;
use Tds\Ext\SupportTickets\Service\AutoReplyText;
use Tds\Ext\SupportTickets\Service\AutoResponder;
use Tds\Ext\SupportTickets\Service\ImapConfig;
use Tds\Ext\SupportTickets\Service\ImapTicketIngest;
use Tds\Ext\SupportTickets\Support\AttachmentStorage;
use Tds\Frontend\Contract\Email;
use Tds\Frontend\Contract\Mailer;

final class RecordingMailer implements Mailer
{
    /** @var list<Email> */
    public array $sent = [];
    public bool $broken = false;

    public function send(Email $email): void
    {
        if ($this->broken) {
            throw new \RuntimeException('SMTP is down');
        }
        $this->sent[] = $email;
    }

    public function isConfigured(): bool
    {
        return true;
    }
}

/**
 * From an incoming mail to the ticket and its automatic reply, against a real
 * MySQL with the schema built by this module's migrations.
 *
 * Set TDS_TEST_DB_DSN (+ _USER/_PASS) to run; skipped otherwise.
 */
final class EmailIntakeDatabaseTest extends TestCase
{
    private PDO $pdo;
    private RecordingMailer $mailer;

    protected function setUp(): void
    {
        $dsn = getenv('TDS_TEST_DB_DSN') ?: '';
        if ($dsn === '') {
            self::markTestSkipped('Set TDS_TEST_DB_DSN to run the email intake test.');
        }
        $this->pdo = new PDO($dsn, getenv('TDS_TEST_DB_USER') ?: null, getenv('TDS_TEST_DB_PASS') ?: null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach (['ticket_autoreply', 'ticket_email_sender', 'ticket_setting', 'ticket_attachment', 'ticket_comment', 'ticket', 'ticket_status', 'company', 'tickets_phinxlog'] as $table) {
            $this->pdo->exec("DROP TABLE IF EXISTS {$table}");
        }
        $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        preg_match('/dbname=([^;]+)/', $dsn, $m);
        $config = new Config([
            'paths' => ['migrations' => __DIR__ . '/../db/migrations'],
            'environments' => [
                'default_migration_table' => 'tickets_phinxlog',
                'default_environment' => 'test',
                'test' => ['adapter' => 'mysql', 'connection' => $this->pdo, 'name' => $m[1] ?? 'test'],
            ],
        ]);
        (new Manager($config, new StringInput(' '), new NullOutput()))->migrate('test');
        $this->pdo->exec('CREATE TABLE company (id INT UNSIGNED PRIMARY KEY, name VARCHAR(200), email VARCHAR(190))');
        $this->pdo->exec("INSERT INTO company VALUES (7, 'Müller Bau', 'info@mueller.de')");
        $this->mailer = new RecordingMailer();
    }

    private function ingest(string $mode): ImapTicketIngest
    {
        $config = ImapConfig::resolve(null, static fn (string $key): string => [
            'IMAP_HOST' => 'imap.example.de',
            'IMAP_USER' => 'support@firma.de',
            'TICKET_INGEST_MODE' => $mode,
        ][$key] ?? '');
        return new ImapTicketIngest(
            new TicketRepository($this->pdo),
            new AttachmentStorage(),
            $config,
            null,
            new SenderRepository($this->pdo),
            new AutoResponder(
                $this->mailer,
                new TicketSettings($this->pdo),
                new AutoReplyLog($this->pdo),
                new AutoReplyText(null),
                ['support@firma.de'],
            ),
        );
    }

    /** @param array<string,mixed> $over @return array<string,mixed> */
    private static function mail(string $from, array $over = []): array
    {
        static $n = 0;
        $n++;
        return [...[
            'message_id' => "m{$n}@example.de",
            'from' => $from,
            'from_name' => 'Anna Berg',
            'subject' => 'Drucker druckt nicht',
            'references' => [],
            'body' => 'Seit heute früh kommt kein Blatt mehr.',
            'attachments' => [],
            'automatic' => false,
            'sent_at' => time(),
        ], ...$over];
    }

    private function permit(array $body): void
    {
        $senders = new SenderRepository($this->pdo);
        $sender = SenderRepository::validate($body, $senders->all());
        self::assertIsArray($sender);
        $senders->create($sender);
    }

    private function ticketCompany(): ?int
    {
        $id = $this->pdo->query('SELECT customer_id FROM ticket ORDER BY id DESC LIMIT 1')->fetchColumn();
        return $id === null || $id === false ? null : (int) $id;
    }

    public function testAPermittedCompanyOpensATicketInItsOwnPortalAndGetsAConfirmation(): void
    {
        $this->permit(['kind' => 'company', 'company_id' => 7, 'address' => 'mueller.de']);
        self::assertSame('created', $this->ingest('allowlist')->handle(self::mail('lager@mueller.de')));
        self::assertSame(7, $this->ticketCompany());
        self::assertCount(1, $this->mailer->sent);
        self::assertSame('lager@mueller.de', $this->mailer->sent[0]->toEmail);
        self::assertMatchesRegularExpression('/^\[Ticket #\d+\] Drucker druckt nicht$/', $this->mailer->sent[0]->subject);
    }

    public function testAPermittedPersonOpensATicketWithoutACompany(): void
    {
        $this->permit(['kind' => 'person', 'address' => 'anna@example.de']);
        self::assertSame('created', $this->ingest('allowlist')->handle(self::mail('anna@example.de')));
        self::assertNull($this->ticketCompany());
    }

    public function testAWithdrawnRightOpensNothing(): void
    {
        $this->permit(['kind' => 'person', 'address' => 'anna@example.de']);
        $senders = new SenderRepository($this->pdo);
        self::assertTrue($senders->delete($senders->all()[0]['id']));
        self::assertSame('skipped', $this->ingest('allowlist')->handle(self::mail('anna@example.de')));
    }

    public function testRightsDoNotWidenTheReplyOnlyRule(): void
    {
        $this->permit(['kind' => 'person', 'address' => 'anna@example.de']);
        self::assertSame('skipped', $this->ingest('reply')->handle(self::mail('anna@example.de')));
    }

    public function testAnAnswerIsConfirmedOnceADay(): void
    {
        $ingest = $this->ingest('all');
        $ingest->handle(self::mail('anna@example.de'));
        $id = (int) $this->pdo->query('SELECT MAX(id) FROM ticket')->fetchColumn();
        // The confirmation of the new ticket already counts for today.
        self::assertSame('appended', $ingest->handle(self::mail('anna@example.de', ['subject' => "AW: [Ticket #{$id}] Drucker"])));
        self::assertCount(1, $this->mailer->sent);
        $this->pdo->exec('UPDATE ticket_autoreply SET sent_at = NOW() - INTERVAL 25 HOUR');
        foreach ([1, 2] as $_) {
            $ingest->handle(self::mail('anna@example.de', ['subject' => "AW: [Ticket #{$id}] Drucker"]));
        }
        self::assertCount(2, $this->mailer->sent);
        self::assertStringContainsString('Ihre Antwort ist angekommen', $this->mailer->sent[1]->subject);
    }

    public function testOneAddressGetsAtMostFiveRepliesADay(): void
    {
        $ingest = $this->ingest('all');
        for ($i = 0; $i < 8; $i++) {
            self::assertSame('created', $ingest->handle(self::mail('anna@example.de')));
        }
        self::assertCount(5, $this->mailer->sent);
    }

    public function testARefusedSenderHearsNothingUntilThatIsSwitchedOn(): void
    {
        $this->ingest('reply')->handle(self::mail('fremd@example.net'));
        self::assertCount(0, $this->mailer->sent);
        (new TicketSettings($this->pdo))->put(['autoreply_on_rejected' => true]);
        $this->ingest('reply')->handle(self::mail('fremd@example.net'));
        $this->ingest('reply')->handle(self::mail('fremd@example.net'));
        self::assertCount(1, $this->mailer->sent);
    }

    public function testAMachineOpensATicketButGetsNoReply(): void
    {
        self::assertSame('created', $this->ingest('all')->handle(self::mail('anna@example.de', ['automatic' => true])));
        self::assertCount(0, $this->mailer->sent);
    }

    public function testAFailingMailerDoesNotFailTheTicket(): void
    {
        $this->mailer->broken = true;
        $log = ini_set('error_log', '/dev/null');
        self::assertSame('created', $this->ingest('all')->handle(self::mail('anna@example.de')));
        ini_set('error_log', (string) $log);
    }

    public function testAStoredChoiceWinsOverTheDefault(): void
    {
        $settings = new TicketSettings($this->pdo);
        self::assertTrue($settings->enabled('autoreply_on_new'));
        self::assertFalse($settings->all()['autoreply_on_rejected']);
        $settings->put(['autoreply_on_new' => false]);
        self::assertFalse($settings->enabled('autoreply_on_new'));
        self::assertTrue($settings->all()['autoreply_on_reply']);
    }
}
