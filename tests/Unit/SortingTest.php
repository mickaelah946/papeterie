<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Utils\Sorting;
use PHPUnit\Framework\TestCase;

class SortingTest extends TestCase
{
    private const COLUMNS = [
        'name' => ['label' => 'Nom', 'sql' => 'name COLLATE NOCASE'],
        'email' => ['label' => 'E-mail', 'sql' => 'email COLLATE NOCASE', 'empty_last' => 'email'],
        'created' => ['label' => 'Créé le', 'sql' => 'created_at'],
    ];

    /**
     * @param mixed $sort
     * @param mixed $dir
     *
     * @return array{sort: string, dir: string, orderBy: string, params: array<string, string>}
     */
    private function resolve($sort, $dir): array
    {
        return Sorting::resolve($sort, $dir, self::COLUMNS, 'created', Sorting::ASC, 'id ASC');
    }

    public function testWithoutParametersTheDefaultSortApplies(): void
    {
        $this->assertSame(
            ['sort' => 'created', 'dir' => 'asc', 'orderBy' => 'created_at ASC, id ASC', 'params' => []],
            $this->resolve(null, null)
        );
    }

    public function testAKnownColumnIsSortedAscendingByDefault(): void
    {
        $result = $this->resolve('name', null);

        $this->assertSame('name COLLATE NOCASE ASC, id ASC', $result['orderBy']);
        $this->assertSame(['sort' => 'name', 'dir' => 'asc'], $result['params']);
    }

    /**
     * @return array<string, array{mixed, string}>
     */
    public function directionProvider(): array
    {
        return [
            'desc' => ['desc', 'desc'],
            'majuscules' => ['DESC', 'desc'],
            'asc' => ['asc', 'asc'],
            'inconnu' => ['up', 'asc'],
            'injection' => ['desc; DROP TABLE customers', 'asc'],
            'tableau' => [['desc'], 'asc'],
            'vide' => ['', 'asc'],
        ];
    }

    /**
     * @dataProvider directionProvider
     *
     * @param mixed $dir
     */
    public function testOnlyAscAndDescAreAcceptedAsDirection($dir, string $expected): void
    {
        $result = $this->resolve('name', $dir);

        $this->assertSame($expected, $result['dir']);
        $this->assertSame('name COLLATE NOCASE ' . strtoupper($expected) . ', id ASC', $result['orderBy']);
    }

    /**
     * @return array<string, array{mixed}>
     */
    public function unknownColumnProvider(): array
    {
        return [
            'inconnue' => ['password_hash'],
            'injection' => ['id; DROP TABLE customers'],
            'sql dans la valeur' => ['name, (SELECT 1)'],
            'tableau' => [['name']],
            'vide' => [''],
            'nombre' => [3],
        ];
    }

    /**
     * Une colonne qui n'est pas dans la liste autorisée est ignorée : le tri par défaut s'applique.
     *
     * @dataProvider unknownColumnProvider
     *
     * @param mixed $sort
     */
    public function testAnUnknownColumnFallsBackToTheDefaultSort($sort): void
    {
        $result = $this->resolve($sort, 'desc');

        $this->assertSame('created', $result['sort']);
        $this->assertSame('created_at DESC, id ASC', $result['orderBy']);
        $this->assertStringNotContainsString('DROP', $result['orderBy']);
        $this->assertStringNotContainsString('password_hash', $result['orderBy']);
    }

    public function testTheDefaultColumnKeepsItsDefaultDirectionWhenNoneIsGiven(): void
    {
        $result = Sorting::resolve('id', null, ['id' => ['label' => 'N°', 'sql' => 'o.id'], 'total' => ['label' => 'Total', 'sql' => 'total']], 'id', Sorting::DESC, 'o.id DESC');

        $this->assertSame('desc', $result['dir']);
        $this->assertSame([], $result['params']); // c'est le tri par défaut : rien à écrire dans l'adresse
    }

    public function testAUniqueColumnNeedsNoTieBreaker(): void
    {
        $columns = ['id' => ['label' => 'N°', 'sql' => 'o.id', 'unique' => true], 'total' => ['label' => 'Total', 'sql' => 'total']];

        $this->assertSame('o.id ASC', Sorting::resolve('id', 'asc', $columns, 'id', Sorting::DESC, 'o.id DESC')['orderBy']);
        $this->assertSame('total DESC, o.id DESC', Sorting::resolve('total', 'desc', $columns, 'id', Sorting::DESC, 'o.id DESC')['orderBy']);
    }

    public function testEmptyValuesAreAlwaysLast(): void
    {
        $asc = $this->resolve('email', 'asc');
        $desc = $this->resolve('email', 'desc');

        $this->assertSame("(email IS NULL OR email = '') ASC, email COLLATE NOCASE ASC, id ASC", $asc['orderBy']);
        $this->assertSame("(email IS NULL OR email = '') ASC, email COLLATE NOCASE DESC, id ASC", $desc['orderBy']);
    }

    public function testParamsAreOmittedOnlyForTheDefaultSort(): void
    {
        $this->assertSame([], Sorting::params('created', 'asc', 'created', 'asc'));
        $this->assertSame(['sort' => 'created', 'dir' => 'desc'], Sorting::params('created', 'desc', 'created', 'asc'));
        $this->assertSame(['sort' => 'name', 'dir' => 'asc'], Sorting::params('name', 'asc', 'created', 'asc'));
    }

    public function testHeadersToggleTheDirectionOfTheSortedColumnOnly(): void
    {
        $headers = Sorting::headers(self::COLUMNS, 'name', 'asc', []);

        $this->assertSame(['name', 'email', 'created'], array_keys($headers));
        // colonne triée croissante : le clic inverse le sens
        $this->assertSame('sort=name&dir=desc', $headers['name']['query']);
        $this->assertTrue($headers['name']['active']);
        $this->assertSame('ascending', $headers['name']['aria']);
        $this->assertSame('asc', $headers['name']['dir']);
        $this->assertSame('desc', $headers['name']['next']);
        // autres colonnes : le clic trie par ordre croissant
        $this->assertSame('sort=email&dir=asc', $headers['email']['query']);
        $this->assertFalse($headers['email']['active']);
        $this->assertSame('none', $headers['email']['aria']);
        $this->assertSame('', $headers['email']['dir']);
    }

    public function testHeadersOfADescendingColumnGoBackToAscending(): void
    {
        $headers = Sorting::headers(self::COLUMNS, 'created', 'desc', []);

        $this->assertSame('sort=created&dir=asc', $headers['created']['query']);
        $this->assertSame('descending', $headers['created']['aria']);
    }

    public function testHeadersKeepTheSearchButNotThePage(): void
    {
        $headers = Sorting::headers(self::COLUMNS, 'name', 'asc', ['q' => 'Les Lys & Fils']);

        $this->assertSame('q=Les+Lys+%26+Fils&sort=email&dir=asc', $headers['email']['query']);
        $this->assertStringNotContainsString('page', $headers['email']['query']);
    }
}
