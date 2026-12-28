<?php
declare(strict_types=1);

namespace Tds\Ext\SupportTickets\Tests;

use PHPUnit\Framework\TestCase;
use Tds\Ext\SupportTickets\Service\ImapTicketIngest;
use Tds\Ext\SupportTickets\TicketMailTemplates;
use Tds\Frontend\Contract\MailTemplateRenderer;

final class TicketMailTemplatesTest extends TestCase
{
    public function testAnAnswerToACustomerMailFindsItsTicket(): void
    {
        foreach ([TicketMailTemplates::reply(), TicketMailTemplates::status()] as $template) {
            $mail = MailTemplateRenderer::render($template, ['ticket' => '#42', 'subject' => 'Rechnung #7']);
            self::assertSame(42, ImapTicketIngest::parseTicketIdFromSubject('AW: ' . $mail['subject']), $template->id);
            self::assertSame('subject', $template->placeholders[0]->requiredIn, 'an edited subject must keep the number');
        }
    }
}
