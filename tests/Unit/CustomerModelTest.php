<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Model\Customer;
use flight\database\SimplePdo;
use flight\util\Collection;
use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Le modèle des clients (App\Model\Customer) est essayé sur une vraie base SQLite en mémoire,
 * créée à partir de database/schema.sql et database/seed.sql (5 clients : « École Les Lys » n° 1, et « Ancien client » n° 5 déjà supprimé).
 */
class CustomerModelTest extends TestCase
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

    private function model(): Customer
    {
        return new Customer($this->db);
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
        $rows = $this->db->fetchAll('SELECT * FROM customers WHERE id = ?', [$id]);
        $this->assertCount(1, $rows, 'le client n° ' . $id . ' doit être dans la table');

        // SimplePdo rend chaque ligne sous la forme d'un objet Collection.
        return $rows[0] instanceof Collection ? $rows[0]->getData() : $rows[0];
    }

    // ------------------------------------------------------------------
    // findActive
    // ------------------------------------------------------------------

    public function testFindActiveGivesTheColumnsOfTheCustomer(): void
    {
        $customer = $this->model()->findActive(1);

        $this->assertIsArray($customer);
        $this->assertSame(['id', 'name', 'phone', 'email', 'address', 'created_at', 'deleted_at'], array_keys($customer));
        $this->assertSame(1, (int) $customer['id']);
        $this->assertSame('École Les Lys', $customer['name']);
        $this->assertNull($customer['deleted_at']);
    }

    public function testFindActiveOfAnUnknownCustomerIsNull(): void
    {
        $this->assertNull($this->model()->findActive(9999));
        $this->assertNull($this->model()->findActive(0));
        $this->assertNull($this->model()->findActive(-1));
    }

    public function testFindActiveIgnoresTheCustomerAlreadyDeletedInTheDemoData(): void
    {
        $this->assertNull($this->model()->findActive(5));
    }

    public function testFindActiveIgnoresADeletedCustomer(): void
    {
        $this->model()->softDelete(1);

        $this->assertNull($this->model()->findActive(1));
        $this->assertNotNull($this->model()->findActive(2), 'les autres clients ne changent pas');
    }

    public function testTheSameModelObjectCanBeUsedForSeveralSearches(): void
    {
        $model = $this->model();

        $this->assertSame('École Les Lys', $model->findActive(1)['name'] ?? null);
        $this->assertNull($model->findActive(9999));
        $this->assertSame('École Les Lys', $model->findActive(1)['name'] ?? null);
        $this->assertNotSame($model->findActive(1)['name'] ?? null, $model->findActive(2)['name'] ?? null);
    }

    // ------------------------------------------------------------------
    // add
    // ------------------------------------------------------------------

    public function testAddInsertsTheCustomerAndGivesItsNumber(): void
    {
        $before = $this->countRows('SELECT COUNT(*) FROM customers');

        $id = $this->model()->add(['name' => 'Librairie Test', 'phone' => '034 11 222 33', 'email' => null, 'address' => 'Antsirabe']);

        $this->assertSame($before + 1, $this->countRows('SELECT COUNT(*) FROM customers'));
        $this->assertGreaterThan(5, $id);
        $row = $this->row($id);
        $this->assertSame('Librairie Test', $row['name']);
        $this->assertSame('034 11 222 33', $row['phone']);
        $this->assertNull($row['email'], 'une valeur vide est enregistrée comme « rien », pas comme du texte vide');
        $this->assertSame('Antsirabe', $row['address']);
        $this->assertNull($row['deleted_at']);
        $this->assertMatchesRegularExpression(self::ISO_DATE, (string) $row['created_at'], 'la date de création vient de la base, en UTC');
    }

    public function testAddIgnoresTheColumnsAFormMayNotWrite(): void
    {
        $id = $this->model()->add(['name' => 'Pirate', 'id' => 1, 'created_at' => '1999-01-01T00:00:00Z', 'deleted_at' => '2000-01-01T00:00:00Z']);

        $this->assertNotSame(1, $id, 'le numéro est choisi par la base');
        $row = $this->row($id);
        $this->assertNull($row['deleted_at']);
        $this->assertNotSame('1999-01-01T00:00:00Z', $row['created_at']);
        $this->assertSame('École Les Lys', $this->row(1)['name'], 'le client n° 1 n\'est pas touché');
    }

    public function testAddKeepsTextWithQuotesAsPlainText(): void
    {
        $name = "x'); DROP TABLE customers; --";
        $before = $this->countRows('SELECT COUNT(*) FROM customers');

        $id = $this->model()->add(['name' => $name]);

        $this->assertSame($name, $this->row($id)['name']);
        $this->assertSame($before + 1, $this->countRows('SELECT COUNT(*) FROM customers'), 'la table existe toujours');
    }

    public function testAddWithoutAnyAllowedColumnIsRefused(): void
    {
        $before = $this->countRows('SELECT COUNT(*) FROM customers');

        try {
            $this->model()->add(['id' => 50, 'deleted_at' => 'x']);
            $this->fail('add() doit refuser des données sans colonne permise');
        } catch (InvalidArgumentException $e) {
            $this->assertSame($before, $this->countRows('SELECT COUNT(*) FROM customers'));
        }
    }

    // ------------------------------------------------------------------
    // change
    // ------------------------------------------------------------------

    public function testChangeUpdatesTheGivenColumnsOfOneCustomer(): void
    {
        $before = $this->row(2);

        $changed = $this->model()->change(2, ['name' => 'Nouveau nom', 'phone' => null]);

        $this->assertSame(1, $changed);
        $after = $this->row(2);
        $this->assertSame('Nouveau nom', $after['name']);
        $this->assertNull($after['phone']);
        $this->assertSame($before['email'], $after['email'], 'une colonne non donnée ne change pas');
        $this->assertSame($before['created_at'], $after['created_at']);
        $this->assertSame('École Les Lys', $this->row(1)['name'], 'les autres clients ne changent pas');
    }

    public function testChangeIgnoresTheColumnsAFormMayNotWrite(): void
    {
        $before = $this->row(2);

        $this->model()->change(2, ['name' => 'Ok', 'id' => 99, 'created_at' => '1999-01-01T00:00:00Z', 'deleted_at' => '2000-01-01T00:00:00Z']);

        $after = $this->row(2);
        $this->assertSame('Ok', $after['name']);
        $this->assertSame($before['id'], $after['id']);
        $this->assertSame($before['created_at'], $after['created_at']);
        $this->assertNull($after['deleted_at'], 'on ne supprime pas un client en le modifiant');
    }

    public function testChangeOfAnUnknownOrDeletedCustomerChangesNothing(): void
    {
        $this->model()->softDelete(3);
        $deletedBefore = $this->row(3);

        $this->assertSame(0, $this->model()->change(9999, ['name' => 'X']));
        $this->assertSame(0, $this->model()->change(3, ['name' => 'X']));
        $this->assertSame($deletedBefore, $this->row(3));
    }

    public function testChangeWithoutAnyAllowedColumnDoesNothing(): void
    {
        $before = $this->row(2);

        $this->assertSame(0, $this->model()->change(2, []));
        $this->assertSame(0, $this->model()->change(2, ['id' => 99, 'deleted_at' => 'x']));
        $this->assertSame($before, $this->row(2));
    }

    // ------------------------------------------------------------------
    // softDelete
    // ------------------------------------------------------------------

    public function testSoftDeleteFillsDeletedAtAndKeepsTheRow(): void
    {
        $total = $this->countRows('SELECT COUNT(*) FROM customers');

        $deleted = $this->model()->softDelete(1);

        $this->assertSame(1, $deleted);
        $this->assertSame($total, $this->countRows('SELECT COUNT(*) FROM customers'), 'la ligne reste en base');
        $row = $this->row(1);
        $this->assertMatchesRegularExpression(self::ISO_DATE, (string) $row['deleted_at']);
        $this->assertSame('École Les Lys', $row['name'], 'seule la date de suppression change');
    }

    public function testSoftDeleteKeepsTheOrdersOfTheCustomer(): void
    {
        $orders = $this->countRows('SELECT COUNT(*) FROM orders WHERE customer_id = 1');
        $this->assertGreaterThan(0, $orders, 'les données de démonstration donnent des commandes au client n° 1');

        $this->model()->softDelete(1);

        $this->assertSame($orders, $this->countRows('SELECT COUNT(*) FROM orders WHERE customer_id = 1'));
    }

    public function testSoftDeleteTouchesOnlyTheGivenCustomer(): void
    {
        $this->model()->softDelete(1);

        $this->assertSame(3, $this->countRows('SELECT COUNT(*) FROM customers WHERE deleted_at IS NULL'));
        $this->assertNull($this->row(2)['deleted_at']);
    }

    public function testSoftDeleteOfAnUnknownOrAlreadyDeletedCustomerChangesNothing(): void
    {
        $this->assertSame(0, $this->model()->softDelete(9999));

        $this->assertSame(1, $this->model()->softDelete(1));
        $firstDate = $this->row(1)['deleted_at'];
        $this->assertSame(0, $this->model()->softDelete(1), 'la deuxième suppression ne change rien');
        $this->assertSame($firstDate, $this->row(1)['deleted_at']);
    }

    // ------------------------------------------------------------------
    // Transaction
    // ------------------------------------------------------------------

    public function testTheModelWorksInsideTheTransactionOfTheConnection(): void
    {
        try {
            $this->db->transaction(function (SimplePdo $db): void {
                $this->assertSame(1, (new Customer($db))->softDelete(1));
                $this->assertNull((new Customer($db))->findActive(1));
                throw new RuntimeException('échec après la suppression');
            });
            $this->fail('l\'exception aurait dû sortir de la transaction');
        } catch (RuntimeException $e) {
            // La transaction est annulée : le client n'est plus supprimé.
            $this->assertNotNull($this->model()->findActive(1));
            $this->assertNull($this->row(1)['deleted_at']);
        }
    }
}
