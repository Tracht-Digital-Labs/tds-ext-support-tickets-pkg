<?php
declare(strict_types=1);

namespace Tds\Ext\SupportTickets\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tds\Ext\SupportTickets\Domain\SenderRepository;

/** Who counts as permitted, and what may be entered. No database needed. */
final class SenderRepositoryTest extends TestCase
{
    private const SENDERS = [
        ['kind' => 'company', 'address' => 'mueller.de', 'company_id' => 7, 'company_email' => 'info@mueller-bau.de'],
        ['kind' => 'company', 'address' => '', 'company_id' => 8, 'company_email' => 'buero@schmidt.de'],
        ['kind' => 'person', 'address' => 'extern@mueller.de', 'company_id' => 9, 'company_email' => null],
        ['kind' => 'person', 'address' => 'anna@example.de', 'company_id' => null, 'company_email' => null],
    ];

    /** @return array<string,array{string,int|null|false}> */
    public static function addresses(): array
    {
        return [
            'person' => ['anna@example.de', null],
            'case does not matter' => ['Anna@Example.DE', null],
            'company domain' => ['chef@mueller.de', 7],
            'subdomain' => ['lager@nord.mueller.de', 7],
            'company directory address' => ['info@mueller-bau.de', 7],
            'company without a domain' => ['buero@schmidt.de', 8],
            'a colleague at a company without a domain' => ['chef@schmidt.de', false],
            'person before company' => ['extern@mueller.de', 9],
            'look-alike domain' => ['chef@notmueller.de', false],
            'stranger' => ['spam@example.net', false],
            'no address' => ['', false],
        ];
    }

    #[DataProvider('addresses')]
    public function testMatch(string $email, int|null|false $company): void
    {
        $match = SenderRepository::match($email, self::SENDERS);
        if ($company === false) {
            self::assertNull($match);
            return;
        }
        self::assertNotNull($match);
        self::assertSame($company, $match['company_id']);
    }

    public function testNormalisesWhatIsEntered(): void
    {
        self::assertSame(
            ['kind' => 'person', 'address' => 'anna@example.de', 'name' => 'Anna', 'company_id' => null],
            SenderRepository::validate(['kind' => 'person', 'address' => ' Anna@Example.de ', 'name' => ' Anna '], []),
        );
        self::assertSame(
            ['kind' => 'company', 'address' => 'mueller.de', 'name' => null, 'company_id' => 7],
            SenderRepository::validate(['kind' => 'company', 'address' => '@Mueller.de', 'company_id' => 7], []),
        );
    }

    /** @return array<string,array{array<string,mixed>}> */
    public static function refused(): array
    {
        return [
            'no kind' => [['address' => 'anna@example.de']],
            'person without an address' => [['kind' => 'person', 'address' => 'anna']],
            'company without a company' => [['kind' => 'company', 'address' => 'mueller.de']],
            'an address as a domain' => [['kind' => 'company', 'company_id' => 7, 'address' => 'info@mueller.de']],
            'a freemail domain' => [['kind' => 'company', 'company_id' => 7, 'address' => 'gmail.com']],
            'a person twice' => [['kind' => 'person', 'address' => 'anna@example.de']],
            'one domain for two companies' => [['kind' => 'company', 'company_id' => 8, 'address' => 'mueller.de']],
            'a company without a domain twice' => [['kind' => 'company', 'company_id' => 8]],
        ];
    }

    /** @param array<string,mixed> $body */
    #[DataProvider('refused')]
    public function testRefuses(array $body): void
    {
        self::assertIsString(SenderRepository::validate($body, self::SENDERS));
    }

    public function testTwoCompaniesWithoutADomainAreTwoEntries(): void
    {
        self::assertIsArray(SenderRepository::validate(['kind' => 'company', 'company_id' => 12], self::SENDERS));
    }
}
