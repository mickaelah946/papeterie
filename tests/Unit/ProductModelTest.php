<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Model\Product;
use flight\database\SimplePdo;
use flight\util\Collection;
use InvalidArgumentException;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Le modèle des produits (App\Model\Product) est essayé sur une vraie base SQLite en mémoire,
 * créée à partir de database/schema.sql et database/seed.sql (8 produits : « Stylo bleu » n° 3 dans la catégorie 2,
 * et « Classeur à levier » n° 8 déjà supprimé).
 */
class ProductModelTest extends TestCase
{
    private const ISO_DATE = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/';

    /** @var SimplePdo */
    private $db;

    protected function setUp(): void
    {
        $this->db = new SimplePdo('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        // schema.sql active lui-même les clés étrangères (PRAGMA foreign_keys = ON).
        $this->db->exec($this->read('database/schema.sql'));
        $this->db->exec($this->read('database/seed.sql'));
    }

    private function read(string $relativePath): string
    {
        $content = file_get_contents(dirname(__DIR__, 2) . '/' . $relativePath);
        $this->assertIsString($content, $relativePath . ' est introuvable');

        return $content;
    }

    private function model(): Product
    {
        return new Product($this->db);
    }

    private function countRows(string $sql): int
    {
        return (int) $this->db->fetchField($sql);
    }

    /**
     * @return array<string, mixed>
     */
    private function row(int $id): array
    {
        $rows = $this->db->fetchAll('SELECT * FROM products WHERE id = ?', [$id]);
        $this->assertCount(1, $rows, 'le produit n° ' . $id . ' doit être dans la table');

        // SimplePdo rend chaque ligne sous la forme d'un objet Collection.
        return $rows[0] instanceof Collection ? $rows[0]->getData() : $rows[0];
    }

    // ------------------------------------------------------------------
    // findActive
    // ------------------------------------------------------------------

    public function testFindActiveGivesTheColumnsOfTheProduct(): void
    {
        $product = $this->model()->findActive(3);

        $this->assertIsArray($product);
        $this->assertSame(['id', 'category_id', 'name', 'price', 'stock', 'created_at', 'deleted_at'], array_keys($product));
        $this->assertSame(3, (int) $product['id']);
        $this->assertSame(2, (int) $product['category_id']);
        $this->assertSame('Stylo bleu', $product['name']);
        $this->assertSame(500, (int) $product['price']);
        $this->assertSame(300, (int) $product['stock']);
        $this->assertNull($product['deleted_at']);
    }

    public function testFindActiveOfAnUnknownProductIsNull(): void
    {
        $this->assertNull($this->model()->findActive(9999));
        $this->assertNull($this->model()->findActive(0));
        $this->assertNull($this->model()->findActive(-1));
    }

    public function testFindActiveIgnoresTheProductAlreadyDeletedInTheDemoData(): void
    {
        $this->assertNull($this->model()->findActive(8));
    }

    public function testFindActiveIgnoresAProductDeletedLater(): void
    {
        $this->db->exec("UPDATE products SET deleted_at = '2026-12-10T08:00:00Z' WHERE id = 3");

        $this->assertNull($this->model()->findActive(3));
        $this->assertNotNull($this->model()->findActive(4), 'les autres produits ne changent pas');
    }

    public function testTheSameModelObjectCanBeUsedForSeveralSearches(): void
    {
        $model = $this->model();

        $this->assertSame('Stylo bleu', $model->findActive(3)['name'] ?? null);
        $this->assertNull($model->findActive(9999));
        $this->assertSame('Stylo bleu', $model->findActive(3)['name'] ?? null);
        $this->assertSame('Stylo noir', $model->findActive(4)['name'] ?? null);
    }

    // ------------------------------------------------------------------
    // findWithCategory
    // ------------------------------------------------------------------

    public function testFindWithCategoryGivesTheProductAndTheNameOfItsCategory(): void
    {
        $product = $this->model()->findWithCategory(3);

        $this->assertIsArray($product);
        // Avant PHP 8.1, SQLite rend les nombres sous forme de texte : on compare les valeurs, pas leur type.
        $this->assertEquals([
            'id' => 3,
            'name' => 'Stylo bleu',
            'price' => 500,
            'stock' => 300,
            'created_at' => '2026-12-01T09:00:00Z',
            'category_id' => 2,
            'category' => 'Stylos et crayons',
        ], $product);
    }

    public function testFindWithCategoryHasTheSameColumnsAsThePageOfTheProduct(): void
    {
        $product = $this->model()->findWithCategory(1);

        $this->assertIsArray($product);
        $this->assertSame(['id', 'name', 'price', 'stock', 'created_at', 'category_id', 'category'], array_keys($product));
        $this->assertSame('Cahiers', $product['category']);
    }

    public function testFindWithCategoryOfAnUnknownProductIsNull(): void
    {
        $this->assertNull($this->model()->findWithCategory(9999));
        $this->assertNull($this->model()->findWithCategory(0));
    }

    public function testFindWithCategoryIgnoresADeletedProduct(): void
    {
        $this->assertNull($this->model()->findWithCategory(8), 'supprimé dans les données de démonstration');

        $this->db->exec("UPDATE products SET deleted_at = '2026-12-10T08:00:00Z' WHERE id = 3");
        $this->assertNull($this->model()->findWithCategory(3));
        $this->assertNotNull($this->model()->findWithCategory(4));
    }

    public function testFindWithCategoryFollowsTheNewNameOfTheCategory(): void
    {
        $this->db->exec("UPDATE categories SET name = 'Écriture' WHERE id = 2");

        $product = $this->model()->findWithCategory(3);

        $this->assertIsArray($product);
        $this->assertSame('Écriture', $product['category']);
        $this->assertSame('Stylo bleu', $product['name'], 'le nom du produit n\'est pas confondu avec celui de la catégorie');
    }

    // ------------------------------------------------------------------
    // add
    // ------------------------------------------------------------------

    public function testAddInsertsTheProductAndGivesItsNumber(): void
    {
        $before = $this->countRows('SELECT COUNT(*) FROM products');

        $id = $this->model()->add(['category_id' => 3, 'name' => 'Ramette papier A3', 'price' => 25000, 'stock' => 15]);

        $this->assertSame($before + 1, $this->countRows('SELECT COUNT(*) FROM products'));
        $this->assertGreaterThan(8, $id);
        $row = $this->row($id);
        $this->assertSame('Ramette papier A3', $row['name']);
        $this->assertSame(3, (int) $row['category_id']);
        $this->assertSame(25000, (int) $row['price']);
        $this->assertSame(15, (int) $row['stock']);
        $this->assertNull($row['deleted_at']);
        $this->assertMatchesRegularExpression(self::ISO_DATE, (string) $row['created_at'], 'la date de création vient de la base, en UTC');
    }

    public function testAddKeepsAStockOfZero(): void
    {
        $id = $this->model()->add(['category_id' => 1, 'name' => 'Cahier rupture', 'price' => 1000, 'stock' => 0]);

        $this->assertSame(0, (int) $this->row($id)['stock']);
    }

    public function testAddIgnoresTheColumnsAFormMayNotWrite(): void
    {
        $id = $this->model()->add([
            'category_id' => 1, 'name' => 'Pirate', 'price' => 1, 'stock' => 1,
            'id' => 1, 'created_at' => '1999-01-01T00:00:00Z', 'deleted_at' => '2000-01-01T00:00:00Z',
        ]);

        $this->assertNotSame(1, $id, 'le numéro est choisi par la base');
        $row = $this->row($id);
        $this->assertNull($row['deleted_at']);
        $this->assertNotSame('1999-01-01T00:00:00Z', $row['created_at']);
        $this->assertSame('Cahier 96 pages', $this->row(1)['name'], 'le produit n° 1 n\'est pas touché');
    }

    public function testAddKeepsTextWithQuotesAsPlainText(): void
    {
        $name = "x'); DROP TABLE products; --";
        $before = $this->countRows('SELECT COUNT(*) FROM products');

        $id = $this->model()->add(['category_id' => 1, 'name' => $name, 'price' => 100, 'stock' => 1]);

        $this->assertSame($name, $this->row($id)['name']);
        $this->assertSame($before + 1, $this->countRows('SELECT COUNT(*) FROM products'), 'la table existe toujours');
    }

    public function testAddWithoutAnyAllowedColumnIsRefused(): void
    {
        $before = $this->countRows('SELECT COUNT(*) FROM products');

        try {
            $this->model()->add(['id' => 50, 'deleted_at' => 'x']);
            $this->fail('add() doit refuser des données sans colonne permise');
        } catch (InvalidArgumentException $e) {
            $this->assertSame($before, $this->countRows('SELECT COUNT(*) FROM products'));
        }
    }

    public function testAddWithAnUnknownCategoryIsRefusedByTheDatabase(): void
    {
        $before = $this->countRows('SELECT COUNT(*) FROM products');

        try {
            $this->model()->add(['category_id' => 99, 'name' => 'Sans catégorie', 'price' => 100, 'stock' => 1]);
            $this->fail('la base doit refuser une catégorie qui n\'existe pas');
        } catch (PDOException $e) {
            $this->assertSame($before, $this->countRows('SELECT COUNT(*) FROM products'));
        }
    }

    public function testAddWithANegativePriceIsRefusedByTheDatabase(): void
    {
        $before = $this->countRows('SELECT COUNT(*) FROM products');

        try {
            $this->model()->add(['category_id' => 1, 'name' => 'Prix négatif', 'price' => -5, 'stock' => 1]);
            $this->fail('la base doit refuser un prix négatif');
        } catch (PDOException $e) {
            $this->assertSame($before, $this->countRows('SELECT COUNT(*) FROM products'));
        }
    }

    // ------------------------------------------------------------------
    // change
    // ------------------------------------------------------------------

    public function testChangeUpdatesTheGivenColumnsOfOneProduct(): void
    {
        $before = $this->row(4);

        $changed = $this->model()->change(4, ['name' => 'Stylo rouge', 'price' => 600, 'stock' => 0, 'category_id' => 1]);

        $this->assertSame(1, $changed);
        $after = $this->row(4);
        $this->assertSame('Stylo rouge', $after['name']);
        $this->assertSame(600, (int) $after['price']);
        $this->assertSame(0, (int) $after['stock']);
        $this->assertSame(1, (int) $after['category_id']);
        $this->assertSame($before['created_at'], $after['created_at']);
        $this->assertSame('Stylo bleu', $this->row(3)['name'], 'les autres produits ne changent pas');
    }

    public function testChangeKeepsTheColumnsThatAreNotGiven(): void
    {
        $before = $this->row(4);

        $this->model()->change(4, ['price' => 750]);

        $after = $this->row(4);
        $this->assertSame(750, (int) $after['price']);
        $this->assertSame($before['name'], $after['name']);
        $this->assertSame($before['stock'], $after['stock']);
        $this->assertSame($before['category_id'], $after['category_id']);
    }

    public function testChangeIgnoresTheColumnsAFormMayNotWrite(): void
    {
        $before = $this->row(4);

        $this->model()->change(4, ['name' => 'Ok', 'id' => 99, 'created_at' => '1999-01-01T00:00:00Z', 'deleted_at' => '2000-01-01T00:00:00Z']);

        $after = $this->row(4);
        $this->assertSame('Ok', $after['name']);
        $this->assertSame($before['id'], $after['id']);
        $this->assertSame($before['created_at'], $after['created_at']);
        $this->assertNull($after['deleted_at'], 'on ne supprime pas un produit en le modifiant');
    }

    public function testChangeOfAnUnknownOrDeletedProductChangesNothing(): void
    {
        $deletedBefore = $this->row(8);

        $this->assertSame(0, $this->model()->change(9999, ['name' => 'X']));
        $this->assertSame(0, $this->model()->change(8, ['name' => 'X']));
        $this->assertSame($deletedBefore, $this->row(8));
    }

    public function testChangeWithoutAnyAllowedColumnDoesNothing(): void
    {
        $before = $this->row(4);

        $this->assertSame(0, $this->model()->change(4, []));
        $this->assertSame(0, $this->model()->change(4, ['id' => 99, 'deleted_at' => 'x']));
        $this->assertSame($before, $this->row(4));
    }

    public function testChangeWithAnUnknownCategoryIsRefusedAndKeepsTheProduct(): void
    {
        $before = $this->row(4);

        try {
            $this->model()->change(4, ['category_id' => 99]);
            $this->fail('la base doit refuser une catégorie qui n\'existe pas');
        } catch (PDOException $e) {
            $this->assertSame($before, $this->row(4));
        }
    }

    // ------------------------------------------------------------------
    // Transaction
    // ------------------------------------------------------------------

    public function testTheModelWorksInsideTheTransactionOfTheConnection(): void
    {
        $before = $this->row(4);

        try {
            $this->db->transaction(function (SimplePdo $db): void {
                $this->assertSame(1, (new Product($db))->change(4, ['stock' => 0]));
                $product = (new Product($db))->findActive(4);
                $this->assertIsArray($product);
                $this->assertSame(0, (int) $product['stock']);
                throw new RuntimeException('échec après la modification');
            });
            $this->fail('l\'exception aurait dû sortir de la transaction');
        } catch (RuntimeException $e) {
            // La transaction est annulée : le stock est revenu à sa valeur d'avant.
            $this->assertSame($before, $this->row(4));
        }
    }
}
