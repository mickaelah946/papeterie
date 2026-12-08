<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controller\ProductController;
use flight\database\SimplePdo;
use flight\Engine;
use flight\net\Request;
use flight\util\Collection;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ProductControllerTest extends TestCase
{
    /** @var Engine&MockObject */
    private $app;

    /** @var SimplePdo&MockObject */
    private $db;

    protected function setUp(): void
    {
        $this->app = $this->getMockBuilder(Engine::class)
            ->disableOriginalConstructor()
            ->addMethods(['render', 'request', 'notFound'])
            ->getMock();

        $this->db = $this->getMockBuilder(SimplePdo::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['fetchAll'])
            ->getMock();
    }

    /**
     * @param array<string, mixed> $query
     */
    private function get(array $query): void
    {
        $request = new Request(['url' => '/products', 'base' => '/', 'method' => 'GET', 'type' => '', 'query' => new Collection(), 'data' => new Collection()]);
        // Request::init() remplit « query » avec $_GET : on pose nos paramètres après, sans toucher à $_GET.
        $request->query = new Collection($query);
        $this->app->method('request')->willReturn($request);
    }

    /**
     * @return list<array{id: int, name: string, total: int}>
     */
    private function categories(): array
    {
        return [
            ['id' => 1, 'name' => 'Cahiers', 'total' => 2],
            ['id' => 2, 'name' => 'Stylos et crayons', 'total' => 3],
            ['id' => 3, 'name' => 'Papier', 'total' => 1],
        ];
    }

    public function testIndexListsEveryProductWhenNoCategoryIsChosen(): void
    {
        $this->get([]);
        $products = [['id' => 1, 'name' => 'Cahier 96 pages', 'price' => 1500, 'category' => 'Cahiers']];
        $this->db->expects($this->exactly(2))
            ->method('fetchAll')
            ->withConsecutive(
                [$this->stringContains('FROM categories')],
                [$this->logicalAnd($this->stringContains('p.deleted_at IS NULL'), $this->logicalNot($this->stringContains('p.category_id = ?'))), []]
            )
            ->willReturnOnConsecutiveCalls($this->categories(), $products);

        $this->app->expects($this->once())
            ->method('render')
            ->with('products/index', [
                'categories' => $this->categories(),
                'products' => $products,
                'selected' => null,
                'total' => 6,
            ]);

        (new ProductController($this->app, $this->db))->index();
    }

    public function testIndexFiltersByAKnownCategory(): void
    {
        $this->get(['category' => '2']);
        $this->db->expects($this->exactly(2))
            ->method('fetchAll')
            ->withConsecutive(
                [$this->anything()],
                [$this->stringContains('p.category_id = ?'), [2]]
            )
            ->willReturnOnConsecutiveCalls($this->categories(), []);

        $this->app->expects($this->once())
            ->method('render')
            ->with('products/index', $this->callback(static function (array $data): bool {
                return $data['selected'] === 2 && $data['total'] === 6;
            }));

        (new ProductController($this->app, $this->db))->index();
    }

    /**
     * @return array<string, array{mixed}>
     */
    public function ignoredCategoryProvider(): array
    {
        return [
            'inconnue' => ['99'],
            'texte' => ['abc'],
            'negative' => ['-1'],
            'injection' => ['1 OR 1=1'],
            'tableau' => [['1']],
            'vide' => [''],
        ];
    }

    /**
     * @dataProvider ignoredCategoryProvider
     *
     * @param mixed $category
     */
    public function testIndexIgnoresAnUnknownOrInvalidCategory($category): void
    {
        $this->get(['category' => $category]);
        $this->db->expects($this->exactly(2))
            ->method('fetchAll')
            ->withConsecutive(
                [$this->anything()],
                [$this->logicalNot($this->stringContains('p.category_id = ?')), []]
            )
            ->willReturnOnConsecutiveCalls($this->categories(), []);

        $this->app->expects($this->once())
            ->method('render')
            ->with('products/index', $this->callback(static function (array $data): bool {
                return $data['selected'] === null;
            }));

        (new ProductController($this->app, $this->db))->index();
    }

    public function testShowRendersTheProduct(): void
    {
        $product = [
            'id' => 3, 'name' => 'Stylo bleu', 'price' => 500, 'stock' => 300,
            'created_at' => '2026-12-01T09:00:00Z', 'category_id' => 2, 'category' => 'Stylos et crayons',
        ];
        $this->db->expects($this->once())
            ->method('fetchAll')
            ->with($this->logicalAnd($this->stringContains('p.id = ?'), $this->stringContains('p.deleted_at IS NULL')), [3])
            ->willReturn([$product]);

        $this->app->expects($this->never())->method('notFound');
        $this->app->expects($this->once())
            ->method('render')
            ->with('products/show', ['product' => $product]);

        (new ProductController($this->app, $this->db))->show('3');
    }

    public function testShowUnknownOrDeletedProductIsNotFound(): void
    {
        // Aucune ligne : l'identifiant n'existe pas, ou le produit est supprimé (deleted_at rempli).
        $this->db->method('fetchAll')->willReturn([]);

        $this->app->expects($this->never())->method('render');
        $this->app->expects($this->once())->method('notFound');

        (new ProductController($this->app, $this->db))->show('9999');
    }

    /**
     * @return array<string, array{string|int, int}>
     */
    public function idProvider(): array
    {
        return [
            'texte numérique' => ['12', 12],
            'zéros devant' => ['007', 7],
            'entier' => [5, 5],
        ];
    }

    /**
     * @dataProvider idProvider
     *
     * @param string|int $id
     */
    public function testShowSendsTheIdAsAnIntegerParameter($id, int $expected): void
    {
        $this->db->expects($this->once())
            ->method('fetchAll')
            ->with($this->anything(), [$expected])
            ->willReturn([]);

        (new ProductController($this->app, $this->db))->show($id);
    }
}
