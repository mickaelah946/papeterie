<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Utils\AuditFilter;
use PHPUnit\Framework\TestCase;

class AuditFilterTest extends TestCase
{
    /** @var string */
    private $timezone;

    protected function setUp(): void
    {
        $this->timezone = date_default_timezone_get();
        date_default_timezone_set('UTC');
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->timezone);
    }

    public function testWithoutParametersNothingIsFiltered(): void
    {
        $filter = AuditFilter::resolve([]);

        $this->assertFalse($filter['active']);
        $this->assertNull($filter['error']);
        $this->assertSame([], $filter['where']);
        $this->assertSame([], $filter['bindings']);
        $this->assertSame([], $filter['params']);
    }

    public function testAKnownActionIsKeptAndBoundAsAParameter(): void
    {
        $filter = AuditFilter::resolve(['action' => 'login_failed']);

        $this->assertTrue($filter['active']);
        $this->assertSame('login_failed', $filter['action']);
        $this->assertSame(['a.action = ?'], $filter['where']);
        $this->assertSame(['login_failed'], $filter['bindings']);
        $this->assertSame(['action' => 'login_failed'], $filter['params']);
    }

    /**
     * @return array<string, array{mixed}>
     */
    public function badActionProvider(): array
    {
        return [
            'action inconnue' => ['mot_de_passe_change'],
            'injection SQL' => ["login_failed' OR '1'='1"],
            'majuscules' => ['LOGIN_FAILED'],
            'vide' => [''],
            'tableau' => [['login_failed']],
            'nombre' => [3],
        ];
    }

    /**
     * @dataProvider badActionProvider
     *
     * @param mixed $action
     */
    public function testAnUnknownActionIsIgnored($action): void
    {
        $filter = AuditFilter::resolve(['action' => $action]);

        $this->assertFalse($filter['active']);
        $this->assertSame('', $filter['action']);
        $this->assertSame([], $filter['where']);
    }

    public function testAPersonIsKeptAsAnInteger(): void
    {
        $filter = AuditFilter::resolve(['user' => '007']);

        $this->assertSame('7', $filter['user']);
        $this->assertSame(['a.user_id = ?'], $filter['where']);
        $this->assertSame([7], $filter['bindings']);
        $this->assertSame(['user' => '7'], $filter['params']);
    }

    /**
     * @return array<string, array{mixed}>
     */
    public function badUserProvider(): array
    {
        return [
            'texte' => ['admin'],
            'injection SQL' => ['3; DROP TABLE users'],
            'négatif' => ['-1'],
            'décimal' => ['1.5'],
            'trop long' => ['12345678901'],
            'vide' => [''],
            'tableau' => [['3']],
        ];
    }

    /**
     * @dataProvider badUserProvider
     *
     * @param mixed $user
     */
    public function testAnInvalidPersonIsIgnored($user): void
    {
        $filter = AuditFilter::resolve(['user' => $user]);

        $this->assertFalse($filter['active']);
        $this->assertSame('', $filter['user']);
        $this->assertSame([], $filter['bindings']);
    }

    public function testDatesGiveTheWholeDayInUtc(): void
    {
        $filter = AuditFilter::resolve(['from' => '2026-12-05', 'to' => '2026-12-06']);

        $this->assertNull($filter['error']);
        $this->assertSame(['a.created_at >= ?', 'a.created_at <= ?'], $filter['where']);
        $this->assertSame(['2026-12-05T00:00:00Z', '2026-12-06T23:59:59Z'], $filter['bindings']);
        $this->assertSame(['from' => '2026-12-05', 'to' => '2026-12-06'], $filter['params']);
    }

    public function testADayIsADayOfTheTimezoneOfTheApplicationNotOfUtc(): void
    {
        // À Antananarivo (UTC+3), le 15 décembre commence le 14 à 21 h UTC et finit le 15 à 20 h 59 UTC :
        // une action faite le 15 à 01 h 00 locale doit être trouvée en filtrant sur le 15.
        date_default_timezone_set('Indian/Antananarivo');

        $filter = AuditFilter::resolve(['from' => '2026-12-15', 'to' => '2026-12-15']);

        $this->assertSame(['2026-12-14T21:00:00Z', '2026-12-15T20:59:59Z'], $filter['bindings']);
    }

    public function testOneDateAloneIsEnough(): void
    {
        $this->assertSame(['2026-12-05T00:00:00Z'], AuditFilter::resolve(['from' => '2026-12-05'])['bindings']);
        $this->assertSame(['2026-12-05T23:59:59Z'], AuditFilter::resolve(['to' => '2026-12-05'])['bindings']);
    }

    public function testTheSameDayForBothDatesIsAllowed(): void
    {
        $this->assertNull(AuditFilter::resolve(['from' => '2026-12-05', 'to' => '2026-12-05'])['error']);
    }

    /**
     * @return array<string, array{string}>
     */
    public function badDateProvider(): array
    {
        return [
            'texte' => ['hier'],
            'jour impossible' => ['2026-02-31'],
            'mois impossible' => ['2026-13-01'],
            'format français' => ['05/12/2026'],
            'avec heure' => ['2026-12-05 10:00'],
        ];
    }

    /**
     * @dataProvider badDateProvider
     */
    public function testAnInvalidDateGivesAMessageAndNoDateFilter(string $date): void
    {
        $filter = AuditFilter::resolve(['action' => 'delete_soft', 'from' => $date]);

        $this->assertSame(AuditFilter::ERROR_DATE, $filter['error']);
        // Les autres filtres restent appliqués ; le champ garde ce qui a été saisi.
        $this->assertSame(['a.action = ?'], $filter['where']);
        $this->assertSame($date, $filter['from']);
        $this->assertArrayNotHasKey('from', $filter['params']);
    }

    public function testDatesInTheWrongOrderGiveAMessageAndNoDateFilter(): void
    {
        $filter = AuditFilter::resolve(['from' => '2026-12-10', 'to' => '2026-12-01']);

        $this->assertSame(AuditFilter::ERROR_ORDER, $filter['error']);
        $this->assertSame([], $filter['where']);
        $this->assertFalse($filter['active']);
    }

    public function testAllFiltersTogetherKeepTheOrderOfTheirValues(): void
    {
        $filter = AuditFilter::resolve(['action' => 'role_changed', 'user' => '1', 'from' => '2026-12-01', 'to' => '2026-12-31']);

        $this->assertSame(
            ['a.action = ?', 'a.user_id = ?', 'a.created_at >= ?', 'a.created_at <= ?'],
            $filter['where']
        );
        $this->assertSame(['role_changed', 1, '2026-12-01T00:00:00Z', '2026-12-31T23:59:59Z'], $filter['bindings']);
        $this->assertSame(['action', 'user', 'from', 'to'], array_keys($filter['params']));
    }

    public function testNoValueReceivedIsPastedInTheSqlText(): void
    {
        $filter = AuditFilter::resolve(['action' => 'login_failed', 'user' => '3', 'from' => '2026-12-01', 'to' => '2026-12-31']);

        $sql = implode(' AND ', $filter['where']);
        foreach (['login_failed', '2026', '3'] as $value) {
            $this->assertStringNotContainsString($value, $sql);
        }
    }

    public function testParametersThatAreNotTextAreIgnored(): void
    {
        $filter = AuditFilter::resolve(['from' => ['2026-12-01'], 'to' => ['x'], 'action' => ['login_failed'], 'user' => ['1']]);

        $this->assertFalse($filter['active']);
        $this->assertNull($filter['error']);
        $this->assertSame('', $filter['from']);
    }
}
