<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controller\ProductController;
use App\Model\Product;
use App\Utils\AuditLog;
use App\Utils\Auth;
use App\Utils\CsrfGuard;
use App\Utils\Flash;
use flight\database\SimplePdo;
use flight\Engine;
use flight\net\Request;
use flight\net\Response;
use flight\util\Collection;
use PDOException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\ArraySession;

class ProductControllerTest extends TestCase
{
    /** @var Engine&MockObject */
    private $app;

    /** @var SimplePdo&MockObject */
    private $db;

    /** @var Product&MockObject le faux modèle des produits : la vraie base est testée dans ProductModelTest */
    private $products;

    /** @var ArraySession */
    private $session;

    /** @var CsrfGuard */
    private $csrf;

    /** @var Response */
    private $response;

    /** @var Auth */
    private $auth;

    /** @var AuditLog&MockObject */
    private $audit;

    /** @var bool vrai pendant qu'une transaction est ouverte (voir setUp) */
    private $inTransaction = false;

    protected function setUp(): void
    {
        $this->app = $this->getMockBuilder(Engine::class)
            ->disableOriginalConstructor()
            ->addMethods(['render', 'request', 'response', 'redirect', 'notFound'])
            ->getMock();

        $this->db = $this->getMockBuilder(SimplePdo::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['fetchAll', 'fetchField', 'update', 'delete', 'transaction'])
            ->getMock();
        // transaction() exécute la fonction reçue, et on note qu'elle tourne « dans une transaction ».
        $this->db->method('transaction')->willReturnCallback(function (callable $callback) {
            $this->inTransaction = true;
            try {
                return $callback($this->db);
            } finally {
                $this->inTransaction = false;
            }
        });
        $this->audit = $this->createMock(AuditLog::class);
        $this->products = $this->getMockBuilder(Product::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['findActive', 'findWithCategory', 'add', 'change'])
            ->getMock();

        $this->session = new ArraySession();
        $this->csrf = new CsrfGuard($this->session);
        $this->auth = new Auth($this->session);
        $this->response = new Response();
        $this->app->method('response')->willReturn($this->response);
    }

    private function controller(): ProductController
    {
        $controller = new class ($this->app, $this->db, new Flash($this->session), $this->csrf, $this->auth, $this->audit) extends ProductController {
            /** @var Product le faux modèle donné par le test */
            public $model;

            protected function products(SimplePdo $db): Product
            {
                return $this->model;
            }
        };
        $controller->model = $this->products;

        return $controller;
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
            ->with('products/index', $this->callback(function (array $data) use ($products): bool {
                $labels = array_column($data['sortOptions'], 'label');

                return $data['categories'] === $this->categories()
                    && $data['products'] === $products
                    && $data['selected'] === null
                    && $data['total'] === 6
                    // tri par défaut : rien à garder dans les adresses, le bouton « Catégorie » est actif
                    && $data['sortParams'] === []
                    && $labels === ['Catégorie', 'Nom (A à Z)', 'Nom (Z à A)', 'Prix croissant', 'Prix décroissant']
                    && $data['sortOptions'][0]['active'] === true
                    && $data['sortOptions'][0]['query'] === ''
                    && $data['sortOptions'][4]['query'] === 'sort=price&dir=desc'
                    && $data['sortOptions'][4]['active'] === false;
            }));

        $this->controller()->index();
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public function productSortProvider(): array
    {
        return [
            'par defaut' => [[], 'ORDER BY c.name COLLATE NOCASE ASC, p.name COLLATE NOCASE ASC, p.id ASC'],
            'nom' => [['sort' => 'name'], 'ORDER BY p.name COLLATE NOCASE ASC, p.name COLLATE NOCASE ASC, p.id ASC'],
            'nom decroissant' => [['sort' => 'name', 'dir' => 'desc'], 'ORDER BY p.name COLLATE NOCASE DESC, p.name COLLATE NOCASE ASC, p.id ASC'],
            'prix croissant' => [['sort' => 'price', 'dir' => 'asc'], 'ORDER BY p.price ASC, p.name COLLATE NOCASE ASC, p.id ASC'],
            'prix decroissant' => [['sort' => 'price', 'dir' => 'desc'], 'ORDER BY p.price DESC, p.name COLLATE NOCASE ASC, p.id ASC'],
            'sens invalide' => [['sort' => 'price', 'dir' => 'x'], 'ORDER BY p.price ASC, p.name COLLATE NOCASE ASC, p.id ASC'],
            'colonne cachee' => [['sort' => 'stock'], 'ORDER BY c.name COLLATE NOCASE ASC, p.name COLLATE NOCASE ASC, p.id ASC'],
            'injection' => [['sort' => 'price; DROP TABLE products'], 'ORDER BY c.name COLLATE NOCASE ASC, p.name COLLATE NOCASE ASC, p.id ASC'],
            'tableau' => [['sort' => ['price']], 'ORDER BY c.name COLLATE NOCASE ASC, p.name COLLATE NOCASE ASC, p.id ASC'],
        ];
    }

    /**
     * Seules les clés de la liste autorisée choisissent l'ordre : le texte reçu n'entre jamais dans le SQL.
     *
     * @dataProvider productSortProvider
     *
     * @param array<string, mixed> $query
     */
    public function testIndexSortComesFromAnAllowedList(array $query, string $expectedOrderBy): void
    {
        $this->get($query);
        $this->db->expects($this->exactly(2))
            ->method('fetchAll')
            ->withConsecutive(
                [$this->anything()],
                [$this->logicalAnd($this->stringContains($expectedOrderBy), $this->logicalNot($this->stringContains('DROP'))), []]
            )
            ->willReturnOnConsecutiveCalls($this->categories(), []);

        $this->controller()->index();
    }

    public function testSortAndCategoryStayInTheLinks(): void
    {
        $this->get(['category' => '2', 'sort' => 'price', 'dir' => 'desc']);
        $this->db->expects($this->exactly(2))
            ->method('fetchAll')
            ->willReturnOnConsecutiveCalls($this->categories(), []);

        $this->app->expects($this->once())
            ->method('render')
            ->with('products/index', $this->callback(static function (array $data): bool {
                $queries = array_column($data['sortOptions'], 'query', 'label');
                $active = array_column(array_filter($data['sortOptions'], static function (array $option): bool {
                    return $option['active'];
                }), 'label');

                return $data['selected'] === 2
                    // les liens des catégories gardent le tri
                    && $data['sortParams'] === ['sort' => 'price', 'dir' => 'desc']
                    // les boutons de tri gardent la catégorie ; celui du tri par défaut n'écrit que la catégorie
                    && $queries['Catégorie'] === 'category=2'
                    && $queries['Prix croissant'] === 'category=2&sort=price&dir=asc'
                    && $queries['Prix décroissant'] === 'category=2&sort=price&dir=desc'
                    && $active === ['Prix décroissant'];
            }));

        $this->controller()->index();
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

        $this->controller()->index();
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

        $this->controller()->index();
    }

    public function testShowRendersTheProduct(): void
    {
        $product = [
            'id' => 3, 'name' => 'Stylo bleu', 'price' => 500, 'stock' => 300,
            'created_at' => '2026-12-01T09:00:00Z', 'category_id' => 2, 'category' => 'Stylos et crayons',
        ];
        $this->products->expects($this->once())->method('findWithCategory')->with(3)->willReturn($product);
        $this->db->expects($this->never())->method('fetchAll');

        $this->app->expects($this->never())->method('notFound');
        $this->app->expects($this->once())
            ->method('render')
            ->with('products/show', ['product' => $product]);

        $this->controller()->show('3');
    }

    public function testShowUnknownOrDeletedProductIsNotFound(): void
    {
        // Le modèle ne trouve rien : l'identifiant n'existe pas, ou le produit est supprimé (deleted_at rempli).
        $this->products->method('findWithCategory')->willReturn(null);

        $this->app->expects($this->never())->method('render');
        $this->app->expects($this->once())->method('notFound');

        $this->controller()->show('9999');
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
        $this->products->expects($this->once())
            ->method('findWithCategory')
            ->with($expected)
            ->willReturn(null);

        $this->controller()->show($id);
    }

    // ------------------------------------------------------------------
    // Création et modification (gestionnaire et administrateur)
    // ------------------------------------------------------------------

    /**
     * @param array<string, mixed> $data
     */
    private function post(array $data): void
    {
        $request = new Request([
            'url' => '/products',
            'base' => '/',
            'method' => 'POST',
            'type' => '',
            'query' => new Collection(),
            'data' => new Collection($data),
        ]);
        $this->app->method('request')->willReturn($request);
    }

    /**
     * @return array<string, mixed>
     */
    private function validForm(): array
    {
        return [
            'csrf_token' => $this->csrf->token(),
            'name' => '  Stylo bleu ',
            'category_id' => '2',
            'price' => '500',
            'stock' => '300',
        ];
    }

    /**
     * @return list<array{id: int, name: string}>
     */
    private function categoryList(): array
    {
        return [
            ['id' => 1, 'name' => 'Cahiers'],
            ['id' => 2, 'name' => 'Stylos et crayons'],
            ['id' => 3, 'name' => 'Papier'],
        ];
    }

    public function testCreateRendersAnEmptyFormWithCategoriesAndToken(): void
    {
        $this->db->expects($this->once())
            ->method('fetchAll')
            ->with($this->stringContains('FROM categories'))
            ->willReturn($this->categoryList());

        $this->app->expects($this->once())
            ->method('render')
            ->with('products/form', [
                'values' => ['name' => '', 'category_id' => '', 'price' => '', 'stock' => '0'],
                'errors' => [],
                'categories' => $this->categoryList(),
                'csrf_token' => $this->csrf->token(),
                'product_id' => null,
            ]);

        $this->controller()->create();

        $this->assertSame(200, $this->response->status());
    }

    public function testStoreInsertsAValidProductThenRedirectsToItsPage(): void
    {
        $this->post($this->validForm());
        $this->db->method('fetchAll')->willReturn($this->categoryList());

        $this->products->expects($this->once())
            ->method('add')
            ->with(['category_id' => 2, 'name' => 'Stylo bleu', 'price' => 500, 'stock' => 300])
            ->willReturn(9);
        $this->app->expects($this->never())->method('render');
        $this->app->expects($this->once())->method('redirect')->with('/products/9');

        $this->controller()->store();

        $this->assertSame('Le produit « Stylo bleu » a été ajouté.', $this->session->get('flash_success'));
    }

    /**
     * @return array<string, array{array<string, mixed>, list<string>}>
     */
    public function invalidFormProvider(): array
    {
        return [
            'prix en texte' => [['price' => 'abc'], ['price']],
            'prix avec virgule' => [['price' => '12,5'], ['price']],
            'stock negatif' => [['stock' => '-3'], ['stock']],
            'categorie inconnue' => [['category_id' => '99'], ['category_id']],
            'nom vide' => [['name' => ' '], ['name']],
            'tout est faux' => [['name' => '', 'category_id' => 'x', 'price' => '', 'stock' => 'y'], ['name', 'category_id', 'price', 'stock']],
        ];
    }

    /**
     * @dataProvider invalidFormProvider
     *
     * @param array<string, mixed> $changes
     * @param list<string>         $expectedFields
     */
    public function testStoreWithInvalidDataShowsTheFormAgainAndInsertsNothing(array $changes, array $expectedFields): void
    {
        $this->post(array_merge($this->validForm(), $changes));
        $this->db->method('fetchAll')->willReturn($this->categoryList());

        $this->products->expects($this->never())->method('add');
        $this->app->expects($this->never())->method('redirect');
        $this->app->expects($this->once())
            ->method('render')
            ->with(
                'products/form',
                $this->callback(static function (array $data) use ($expectedFields): bool {
                    return array_keys($data['errors']) === $expectedFields && $data['product_id'] === null;
                })
            );

        $this->controller()->store();

        $this->assertSame(422, $this->response->status());
        $this->assertNull($this->session->get('flash_success'));
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public function badCsrfProvider(): array
    {
        return [
            'jeton absent' => [['name' => 'Pirate', 'category_id' => '1', 'price' => '100', 'stock' => '1']],
            'jeton faux' => [['name' => 'Pirate', 'category_id' => '1', 'price' => '100', 'stock' => '1', 'csrf_token' => 'deadbeef']],
            'jeton en tableau' => [['name' => 'Pirate', 'category_id' => '1', 'price' => '100', 'stock' => '1', 'csrf_token' => ['x']]],
        ];
    }

    /**
     * @dataProvider badCsrfProvider
     *
     * @param array<string, mixed> $data
     */
    public function testStoreWithABadCsrfTokenIsRefused(array $data): void
    {
        $this->csrf->token();
        $this->post($data);
        $this->db->method('fetchAll')->willReturn($this->categoryList());

        $this->products->expects($this->never())->method('add');
        $this->app->expects($this->never())->method('redirect');
        $this->app->expects($this->once())
            ->method('render')
            ->with(
                'products/form',
                $this->callback(static function (array $form): bool {
                    return isset($form['errors']['form']);
                })
            );

        $this->controller()->store();

        $this->assertSame(403, $this->response->status());
    }

    /**
     * @return array<string, mixed>
     */
    private function existingProduct(): array
    {
        return ['id' => 4, 'category_id' => 2, 'name' => 'Stylo bleu', 'price' => 500, 'stock' => 300];
    }

    public function testEditRendersTheFormFilledWithTheCurrentValues(): void
    {
        $this->products->expects($this->once())->method('findActive')->with(4)->willReturn($this->existingProduct());
        $this->db->expects($this->once())
            ->method('fetchAll')
            ->with($this->stringContains('FROM categories'))
            ->willReturn($this->categoryList());

        $this->app->expects($this->once())
            ->method('render')
            ->with('products/form', [
                'values' => ['name' => 'Stylo bleu', 'category_id' => '2', 'price' => '500', 'stock' => '300'],
                'errors' => [],
                'categories' => $this->categoryList(),
                'csrf_token' => $this->csrf->token(),
                'product_id' => 4,
            ]);

        $this->controller()->edit('4');
    }

    public function testEditUnknownOrDeletedProductIsNotFound(): void
    {
        $this->products->method('findActive')->willReturn(null);

        $this->app->expects($this->never())->method('render');
        $this->app->expects($this->once())->method('notFound');

        $this->controller()->edit('9999');
    }

    public function testUpdateSavesAValidProductThenRedirectsToItsPage(): void
    {
        $this->post($this->validForm());
        $this->products->method('findActive')->willReturn($this->existingProduct());
        $this->db->method('fetchAll')->willReturn($this->categoryList());

        $this->products->expects($this->once())
            ->method('change')
            ->with(4, ['category_id' => 2, 'name' => 'Stylo bleu', 'price' => 500, 'stock' => 300])
            ->willReturn(1);
        $this->products->expects($this->never())->method('add');
        $this->app->expects($this->never())->method('render');
        $this->app->expects($this->once())->method('redirect')->with('/products/4');

        $this->controller()->update('4');

        $this->assertSame('Le produit « Stylo bleu » a été modifié.', $this->session->get('flash_success'));
    }

    public function testUpdateWithInvalidDataShowsTheFormAgainAndChangesNothing(): void
    {
        $this->post(array_merge($this->validForm(), ['price' => 'abc']));
        $this->products->method('findActive')->willReturn($this->existingProduct());
        $this->db->method('fetchAll')->willReturn($this->categoryList());

        $this->products->expects($this->never())->method('change');
        $this->app->expects($this->never())->method('redirect');
        $this->app->expects($this->once())
            ->method('render')
            ->with(
                'products/form',
                $this->callback(static function (array $data): bool {
                    return array_keys($data['errors']) === ['price']
                        && $data['product_id'] === 4
                        && $data['values']['price'] === 'abc';
                })
            );

        $this->controller()->update('4');

        $this->assertSame(422, $this->response->status());
    }

    /**
     * @dataProvider badCsrfProvider
     *
     * @param array<string, mixed> $data
     */
    public function testUpdateWithABadCsrfTokenIsRefused(array $data): void
    {
        $this->csrf->token();
        $this->post($data);
        $this->products->method('findActive')->willReturn($this->existingProduct());
        $this->db->method('fetchAll')->willReturn($this->categoryList());

        $this->products->expects($this->never())->method('change');
        $this->app->expects($this->never())->method('redirect');
        $this->app->expects($this->once())->method('render');

        $this->controller()->update('4');

        $this->assertSame(403, $this->response->status());
    }

    public function testUpdateUnknownProductIsNotFoundAndChangesNothing(): void
    {
        $this->post($this->validForm());
        $this->products->method('findActive')->willReturn(null);

        $this->products->expects($this->never())->method('change');
        $this->app->expects($this->never())->method('render');
        $this->app->expects($this->once())->method('notFound');

        $this->controller()->update('9999');
    }

    // ------------------------------------------------------------------
    // Suppression logique et suppression définitive
    // ------------------------------------------------------------------

    public function testConfirmDeleteAsksConfirmationAndDeletesNothing(): void
    {
        $product = $this->existingProduct();
        $this->products->method('findActive')->willReturn($product);

        $this->db->expects($this->never())->method('update');
        $this->db->expects($this->never())->method('delete');
        $this->app->expects($this->once())
            ->method('render')
            ->with('products/delete', ['product' => $product, 'csrf_token' => $this->csrf->token(), 'error' => null]);

        $this->controller()->confirmDelete('4');
    }

    public function testConfirmDeleteUnknownProductIsNotFound(): void
    {
        $this->products->method('findActive')->willReturn(null);

        $this->app->expects($this->never())->method('render');
        $this->app->expects($this->once())->method('notFound');

        $this->controller()->confirmDelete('9999');
    }

    public function testDeleteIsLogicalAndRedirectsToTheCatalog(): void
    {
        $this->products->method('findActive')->willReturn($this->existingProduct());
        $this->post(['csrf_token' => $this->csrf->token()]);

        $this->db->expects($this->never())->method('delete');
        $this->db->expects($this->once())
            ->method('update')
            ->with(
                'products',
                $this->callback(static function (array $data): bool {
                    return array_keys($data) === ['deleted_at']
                        && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', (string) $data['deleted_at']) === 1;
                }),
                'id = ? AND deleted_at IS NULL',
                [4]
            )
            ->willReturnCallback(function (): int {
                $this->assertTrue($this->inTransaction, 'la suppression doit être dans la transaction');

                return 1;
            });
        $this->audit->expects($this->once())
            ->method('record')
            ->with('delete_soft', null, 'product', 4, 'Produit « Stylo bleu »')
            ->willReturnCallback(function (): void {
                $this->assertTrue($this->inTransaction, 'la ligne de journal doit être dans la transaction');
            });
        $this->app->expects($this->once())->method('redirect')->with('/products');

        $this->controller()->delete('4');

        $this->assertSame('Le produit « Stylo bleu » a été supprimé.', $this->session->get('flash_success'));
    }

    public function testDeleteWritesTheNameOfThePersonWhoDeletedInTheJournal(): void
    {
        $this->auth->login(2, 'Gestionnaire Test', 'gestionnaire');
        $this->products->method('findActive')->willReturn($this->existingProduct());
        $this->db->method('update')->willReturn(1);
        $this->post(['csrf_token' => $this->csrf->token()]);

        $this->audit->expects($this->once())
            ->method('record')
            ->with('delete_soft', 2, 'product', 4, 'Produit « Stylo bleu »');

        $this->controller()->delete('4');
    }

    public function testDeleteOfAProductAlreadyDeletedByAnotherPersonWritesNothingInTheJournal(): void
    {
        $this->products->method('findActive')->willReturn($this->existingProduct());
        $this->post(['csrf_token' => $this->csrf->token()]);

        // Aucune ligne changée : quelqu'un a supprimé ce produit juste avant.
        $this->db->expects($this->once())->method('update')->willReturn(0);
        $this->audit->expects($this->never())->method('record');
        $this->app->expects($this->once())->method('redirect')->with('/products');

        $this->controller()->delete('4');
    }

    public function testDeleteWithBadCsrfTokenIsRefused(): void
    {
        $this->products->method('findActive')->willReturn($this->existingProduct());
        $this->csrf->token();
        $this->post(['csrf_token' => 'faux']);

        $this->db->expects($this->never())->method('update');
        $this->audit->expects($this->never())->method('record');
        $this->app->expects($this->never())->method('redirect');
        $this->app->expects($this->once())->method('render')->with('products/delete', $this->anything());

        $this->controller()->delete('4');

        $this->assertSame(403, $this->response->status());
    }

    public function testDeleteUnknownProductIsNotFound(): void
    {
        $this->products->method('findActive')->willReturn(null);
        $this->post(['csrf_token' => $this->csrf->token()]);

        $this->db->expects($this->never())->method('update');
        $this->audit->expects($this->never())->method('record');
        $this->app->expects($this->once())->method('notFound');

        $this->controller()->delete('9999');
    }

    public function testPurgeDeletesTheRowForGoodWhenNoOrderLineUsesTheProduct(): void
    {
        $this->products->method('findActive')->willReturn($this->existingProduct());
        $this->db->expects($this->once())
            ->method('fetchField')
            ->with($this->stringContains('FROM order_lines WHERE product_id = ?'), [4])
            ->willReturn('0');
        $this->post(['csrf_token' => $this->csrf->token()]);

        $this->db->expects($this->once())
            ->method('delete')
            ->with('products', 'id = ?', [4])
            ->willReturnCallback(function (): int {
                $this->assertTrue($this->inTransaction, 'la suppression doit être dans la transaction');

                return 1;
            });
        $this->audit->expects($this->once())
            ->method('record')
            ->with('delete_hard', null, 'product', 4, 'Produit « Stylo bleu »')
            ->willReturnCallback(function (): void {
                $this->assertTrue($this->inTransaction, 'la ligne de journal doit être dans la transaction');
            });
        $this->app->expects($this->once())->method('redirect')->with('/products');

        $this->controller()->purge('4');

        $this->assertSame('Le produit « Stylo bleu » a été supprimé définitivement.', $this->session->get('flash_success'));
    }

    public function testPurgeWritesTheNameOfTheAdministratorInTheJournal(): void
    {
        $this->auth->login(1, 'Admin Test', 'administrateur');
        $this->products->method('findActive')->willReturn($this->existingProduct());
        $this->db->method('fetchField')->willReturn('0');
        $this->post(['csrf_token' => $this->csrf->token()]);

        $this->audit->expects($this->once())
            ->method('record')
            ->with('delete_hard', 1, 'product', 4, 'Produit « Stylo bleu »');

        $this->controller()->purge('4');
    }

    public function testPurgeIsBlockedWhileOrderLinesStillUseTheProduct(): void
    {
        $this->products->method('findActive')->willReturn($this->existingProduct());
        $this->db->method('fetchField')->willReturn('1');
        $this->audit->expects($this->never())->method('record');
        $this->post(['csrf_token' => $this->csrf->token()]);

        $this->db->expects($this->never())->method('delete');
        $this->app->expects($this->never())->method('redirect');
        $this->app->expects($this->once())
            ->method('render')
            ->with(
                'products/delete',
                $this->callback(static function (array $page): bool {
                    return is_string($page['error']) && strpos($page['error'], '1 ligne de commande utilise') !== false;
                })
            );

        $this->controller()->purge('4');

        $this->assertSame(409, $this->response->status());
    }

    public function testPurgeIsBlockedWhenTheDatabaseRefusesTheDelete(): void
    {
        $this->products->method('findActive')->willReturn($this->existingProduct());
        $this->db->method('fetchField')->willReturn('0');
        $this->db->method('delete')->willThrowException(new PDOException('FOREIGN KEY constraint failed'));
        $this->audit->expects($this->never())->method('record');
        $this->post(['csrf_token' => $this->csrf->token()]);

        $this->app->expects($this->never())->method('redirect');
        $this->app->expects($this->once())->method('render')->with('products/delete', $this->anything());

        $this->controller()->purge('4');

        $this->assertSame(409, $this->response->status());
    }

    public function testPurgeWithBadCsrfTokenIsRefused(): void
    {
        $this->products->method('findActive')->willReturn($this->existingProduct());
        $this->csrf->token();
        $this->post([]);

        $this->db->expects($this->never())->method('delete');
        $this->audit->expects($this->never())->method('record');
        $this->app->expects($this->once())->method('render')->with('products/delete', $this->anything());

        $this->controller()->purge('4');

        $this->assertSame(403, $this->response->status());
    }

    public function testPurgeUnknownProductIsNotFound(): void
    {
        $this->products->method('findActive')->willReturn(null);
        $this->post(['csrf_token' => $this->csrf->token()]);

        $this->db->expects($this->never())->method('delete');
        $this->audit->expects($this->never())->method('record');
        $this->app->expects($this->once())->method('notFound');

        $this->controller()->purge('9999');
    }
}
