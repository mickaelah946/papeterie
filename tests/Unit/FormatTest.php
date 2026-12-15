<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Utils\Format;
use App\Utils\Pagination;
use PHPUnit\Framework\TestCase;

class FormatTest extends TestCase
{
    /**
     * @return array<string, array{mixed, string}>
     */
    public function moneyProvider(): array
    {
        $nbsp = "\u{00A0}";

        return [
            'zero' => [0, '0'],
            'centaines' => [500, '500'],
            'milliers' => [1500, '1' . $nbsp . '500'],
            'dizaines de milliers' => [131000, '131' . $nbsp . '000'],
            'millions' => [1234567, '1' . $nbsp . '234' . $nbsp . '567'],
            'texte numerique de la base' => ['44000', '44' . $nbsp . '000'],
            'null' => [null, '0'],
            'texte' => ['abc', '0'],
        ];
    }

    /**
     * @dataProvider moneyProvider
     *
     * @param mixed $value
     */
    public function testMoneyUsesNonBreakingSpacesBetweenThousands($value, string $expected): void
    {
        $this->assertSame($expected, Format::money($value));
    }

    /**
     * @return array<string, array{mixed, string}>
     */
    public function dateProvider(): array
    {
        return [
            'date et heure' => ['2026-12-07T09:15:00Z', '07/12/2026'],
            'date seule' => ['2026-12-01', '01/12/2026'],
            'vide' => ['', ''],
            'null' => [null, ''],
            'format inconnu' => ['07/12/2026', ''],
            'nombre' => [20261207, ''],
        ];
    }

    /**
     * @dataProvider dateProvider
     *
     * @param mixed $value
     */
    public function testDateFr($value, string $expected): void
    {
        $this->assertSame($expected, Format::dateFr($value));
    }

    /**
     * @return array<string, array{mixed, string, string}>
     */
    public function dateTimeProvider(): array
    {
        return [
            'heure UTC' => ['2026-12-07T09:15:00Z', 'UTC', '07/12/2026 09:15'],
            'Madagascar, trois heures plus tard' => ['2026-12-07T09:15:00Z', 'Indian/Antananarivo', '07/12/2026 12:15'],
            'passe au jour suivant' => ['2026-12-07T22:30:00Z', 'Indian/Antananarivo', '08/12/2026 01:30'],
            'date sans heure' => ['2026-12-07', 'UTC', ''],
            'sans le Z final' => ['2026-12-07T09:15:00', 'UTC', ''],
            'jour qui n\'existe pas' => ['2026-02-31T10:00:00Z', 'UTC', ''],
            'heure qui n\'existe pas' => ['2026-12-07T25:00:00Z', 'UTC', ''],
            'texte' => ['abc', 'UTC', ''],
            'vide' => ['', 'UTC', ''],
            'null' => [null, 'UTC', ''],
            'nombre' => [123, 'UTC', ''],
        ];
    }

    /**
     * @dataProvider dateTimeProvider
     *
     * @param mixed $value
     */
    public function testDateTimeFrConvertsUtcToTheTimezoneOfTheApplication($value, string $timezone, string $expected): void
    {
        $previous = date_default_timezone_get();
        date_default_timezone_set($timezone);
        try {
            $this->assertSame($expected, Format::dateTimeFr($value));
        } finally {
            date_default_timezone_set($previous);
        }
    }

    public function testStatusLabels(): void
    {
        $this->assertSame('En cours', Format::statusLabel('en_cours'));
        $this->assertSame('Livrée', Format::statusLabel('livree'));
        $this->assertSame('Annulée', Format::statusLabel('annulee'));
        $this->assertSame('', Format::statusLabel('brouillon'));
        $this->assertSame('', Format::statusLabel('validee'));
        $this->assertSame('', Format::statusLabel('autre'));
        $this->assertSame('', Format::statusLabel(null));
    }

    /**
     * @return array<string, array{mixed, int, int, int, int, int}>
     */
    public function paginationProvider(): array
    {
        // demandée, total, par page, page attendue, pages au total, décalage
        return [
            'page 2' => ['2', 7, 3, 2, 3, 3],
            'absente' => [null, 7, 3, 1, 3, 0],
            'invalide' => ['abc', 7, 3, 1, 3, 0],
            'negative' => ['-4', 7, 3, 1, 3, 0],
            'zero' => ['0', 7, 3, 1, 3, 0],
            'trop grande' => ['99', 7, 3, 3, 3, 6],
            'aucun resultat' => ['1', 0, 3, 1, 1, 0],
            'pile' => ['2', 6, 3, 2, 2, 3],
            'decimale' => ['1.5', 7, 3, 1, 3, 0],
        ];
    }

    /**
     * @dataProvider paginationProvider
     *
     * @param mixed $requested
     */
    public function testPagination($requested, int $total, int $perPage, int $page, int $pages, int $offset): void
    {
        $this->assertSame(
            ['page' => $page, 'totalPages' => $pages, 'offset' => $offset],
            Pagination::resolve($requested, $total, $perPage)
        );
    }
}
