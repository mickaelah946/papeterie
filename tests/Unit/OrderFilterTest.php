<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Utils\OrderFilter;
use PHPUnit\Framework\TestCase;

class OrderFilterTest extends TestCase
{
    public function testWithoutParametersNothingIsFiltered(): void
    {
        $filter = OrderFilter::resolve([]);

        $this->assertFalse($filter['active']);
        $this->assertSame([], $filter['where']);
        $this->assertSame([], $filter['bindings']);
        $this->assertSame([], $filter['params']);
        $this->assertNull($filter['error']);
        $this->assertSame('', $filter['q']);
        $this->assertSame('', $filter['status']);
    }

    public function testStatusIsFilteredWhenItIsKnown(): void
    {
        $filter = OrderFilter::resolve(['status' => 'en_cours']);

        $this->assertTrue($filter['active']);
        $this->assertSame(['o.status = ?'], $filter['where']);
        $this->assertSame(['en_cours'], $filter['bindings']);
        $this->assertSame(['status' => 'en_cours'], $filter['params']);
        $this->assertSame('en_cours', $filter['status']);
    }

    /**
     * @return array<string, array{mixed}>
     */
    public function unknownStatusProvider(): array
    {
        return [
            'inconnu' => ['archivee'],
            'ancien statut brouillon' => ['brouillon'],
            'ancien statut validee' => ['validee'],
            'vide' => [''],
            'majuscule' => ['Livree'],
            'injection' => ["livree' OR '1'='1"],
            'tableau' => [['livree']],
            'nombre' => [3],
        ];
    }

    /**
     * Un statut qui n'est pas dans la liste connue est ignoré : pas de filtre, pas d'erreur.
     *
     * @dataProvider unknownStatusProvider
     *
     * @param mixed $status
     */
    public function testAnUnknownStatusIsIgnored($status): void
    {
        $filter = OrderFilter::resolve(['status' => $status]);

        $this->assertFalse($filter['active']);
        $this->assertSame([], $filter['where']);
        $this->assertSame('', $filter['status']);
        $this->assertNull($filter['error']);
    }

    public function testSearchLooksInTheCustomerNameAndTrimsTheText(): void
    {
        $filter = OrderFilter::resolve(['q' => '  Rakoto  ']);

        $this->assertSame(["c.name LIKE ? ESCAPE '\\'"], $filter['where']);
        $this->assertSame(['%Rakoto%'], $filter['bindings']);
        $this->assertSame(['q' => 'Rakoto'], $filter['params']);
        $this->assertSame('Rakoto', $filter['q']);
    }

    /**
     * @return array<string, array{string, int}>
     */
    public function orderNumberProvider(): array
    {
        return [
            'numero' => ['12', 12],
            'avec diese' => ['#12', 12],
            'zeros' => ['007', 7],
        ];
    }

    /**
     * Un numéro trouve la commande portant ce numéro, en plus des clients dont le nom le contient.
     *
     * @dataProvider orderNumberProvider
     */
    public function testANumberAlsoFindsTheOrderWithThatNumber(string $q, int $id): void
    {
        $filter = OrderFilter::resolve(['q' => $q]);

        $this->assertSame(["(c.name LIKE ? ESCAPE '\\' OR o.id = ?)"], $filter['where']);
        $this->assertSame(['%' . $q . '%', $id], $filter['bindings']);
    }

    public function testTooBigANumberIsOnlySearchedInTheNames(): void
    {
        $filter = OrderFilter::resolve(['q' => '12345678901']);

        $this->assertSame(["c.name LIKE ? ESCAPE '\\'"], $filter['where']);
    }

    public function testWildcardsTypedInTheSearchAreOrdinaryCharacters(): void
    {
        $filter = OrderFilter::resolve(['q' => '50%_a\\b']);

        $this->assertSame(['%50\\%\\_a\\\\b%'], $filter['bindings']);
    }

    public function testSearchIsLimitedToTheMaximumLength(): void
    {
        $filter = OrderFilter::resolve(['q' => str_repeat('é', OrderFilter::SEARCH_MAX + 20)]);

        $this->assertSame(OrderFilter::SEARCH_MAX, mb_strlen($filter['q']));
    }

    public function testASearchWhichIsNotTextIsEmpty(): void
    {
        $filter = OrderFilter::resolve(['q' => ['a', 'b']]);

        $this->assertSame('', $filter['q']);
        $this->assertFalse($filter['active']);
    }

    public function testASearchOfOnlySpacesIsEmpty(): void
    {
        $filter = OrderFilter::resolve(['q' => '   ']);

        $this->assertFalse($filter['active']);
        $this->assertSame([], $filter['params']);
    }

    public function testDatesAreInclusiveDaysOnTheIsoText(): void
    {
        $filter = OrderFilter::resolve(['from' => '2026-12-01', 'to' => '2026-12-07']);

        $this->assertSame(['o.created_at >= ?', 'o.created_at <= ?'], $filter['where']);
        $this->assertSame(['2026-12-01T00:00:00Z', '2026-12-07T23:59:59Z'], $filter['bindings']);
        $this->assertSame(['from' => '2026-12-01', 'to' => '2026-12-07'], $filter['params']);
        $this->assertNull($filter['error']);
    }

    public function testOneDateAloneIsAllowed(): void
    {
        $from = OrderFilter::resolve(['from' => '2026-12-01']);
        $to = OrderFilter::resolve(['to' => '2026-12-07']);

        $this->assertSame(['o.created_at >= ?'], $from['where']);
        $this->assertSame(['2026-12-01T00:00:00Z'], $from['bindings']);
        $this->assertSame(['o.created_at <= ?'], $to['where']);
        $this->assertSame(['2026-12-07T23:59:59Z'], $to['bindings']);
    }

    public function testTheSameDayTwiceIsAllowed(): void
    {
        $filter = OrderFilter::resolve(['from' => '2026-12-07', 'to' => '2026-12-07']);

        $this->assertNull($filter['error']);
        $this->assertCount(2, $filter['where']);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public function invalidDatesProvider(): array
    {
        return [
            'date impossible' => [['from' => '2026-02-31']],
            'texte' => [['from' => 'abc']],
            'sans zero' => [['to' => '2026-1-5']],
            'format francais' => [['from' => '07/12/2026']],
            'une bonne et une fausse' => [['from' => '2026-12-01', 'to' => '2026-13-01']],
            'injection' => [['to' => "2026-12-01' OR '1'='1"]],
        ];
    }

    /**
     * @dataProvider invalidDatesProvider
     *
     * @param array<string, mixed> $query
     */
    public function testAnInvalidDateGivesAMessageAndNoDateCondition(array $query): void
    {
        $filter = OrderFilter::resolve($query);

        $this->assertSame(OrderFilter::ERROR_DATE, $filter['error']);
        $this->assertSame([], $filter['where']);
        $this->assertSame([], $filter['params']);
        $this->assertFalse($filter['active']);
    }

    public function testADateWhichIsNotTextIsTreatedAsEmpty(): void
    {
        $filter = OrderFilter::resolve(['from' => ['2026-12-01'], 'to' => ['2026-12-07']]);

        $this->assertNull($filter['error']);
        $this->assertSame([], $filter['where']);
        $this->assertSame('', $filter['from']);
    }

    public function testInvalidDatesKeepWhatWasTypedForTheFormFields(): void
    {
        $filter = OrderFilter::resolve(['from' => '2026-02-31', 'to' => '2026-12-07']);

        $this->assertSame('2026-02-31', $filter['from']);
        $this->assertSame('2026-12-07', $filter['to']);
    }

    public function testAStartAfterTheEndGivesAMessageAndNoDateCondition(): void
    {
        $filter = OrderFilter::resolve(['from' => '2026-12-08', 'to' => '2026-12-01']);

        $this->assertSame(OrderFilter::ERROR_ORDER, $filter['error']);
        $this->assertSame([], $filter['where']);
        $this->assertSame([], $filter['params']);
    }

    public function testOtherFiltersStillApplyWhenTheDatesAreRefused(): void
    {
        $filter = OrderFilter::resolve(['status' => 'livree', 'from' => 'abc']);

        $this->assertSame(OrderFilter::ERROR_DATE, $filter['error']);
        $this->assertSame(['o.status = ?'], $filter['where']);
        $this->assertSame(['status' => 'livree'], $filter['params']);
        $this->assertTrue($filter['active']);
    }

    public function testAllFiltersTogetherKeepTheirOrderInTheAddress(): void
    {
        $filter = OrderFilter::resolve(['to' => '2026-12-07', 'status' => 'annulee', 'from' => '2026-12-01', 'q' => 'Lys']);

        $this->assertSame(['q', 'status', 'from', 'to'], array_keys($filter['params']));
        $this->assertCount(4, $filter['where']);
        $this->assertSame(['%Lys%', 'annulee', '2026-12-01T00:00:00Z', '2026-12-07T23:59:59Z'], $filter['bindings']);
    }

    public function testNoValueReceivedIsWrittenInTheSqlText(): void
    {
        $filter = OrderFilter::resolve(['q' => "x'; DROP TABLE orders; --", 'status' => "livree' OR 1=1", 'from' => '2026-12-01', 'to' => '2026-12-07']);
        $sql = implode(' ', $filter['where']);

        $this->assertSame(0, substr_count($sql, 'DROP'));
        $this->assertSame(0, substr_count($sql, 'OR 1=1'));
        $this->assertSame(0, substr_count($sql, '2026'));
    }
}
