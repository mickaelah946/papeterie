<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Model\Customer;
use App\Model\Order;
use flight\database\SimplePdo;
use flight\util\Collection;
use InvalidArgumentException;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Le modèle des commandes (App\Model\Order) est essayé sur une vraie base SQLite en mémoire,
 * créée à partir de database/schema.sql et database/seed.sql (6 commandes : la n° 3 est « en cours » pour
 * « École Les Lys », saisie par « Employe Test » ; la n° 1 est « livrée » ; la n° 4 est saisie par « Gestionnaire Test »).
 */
class OrderModelTest extends TestCase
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

    private function model(): Order
    {
        return new Order($this->db);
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
        $rows = $this->db->fetchAll('SELECT * FROM orders WHERE id = ?', [$id]);
        $this->assertCount(1, $rows, 'la commande n° ' . $id . ' doit être dans la table');

        // SimplePdo rend chaque ligne sous la forme d'un objet Collection.
        return $rows[0] instanceof Collection ? $rows[0]->getData() : $rows[0];
    }

    // ------------------------------------------------------------------
    // findWithDetails
    // ------------------------------------------------------------------

    public function testFindWithDetailsGivesTheOrderTheCustomerAndTheUser(): void
    {
        $order = $this->model()->findWithDetails(3);

        $this->assertIsArray($order);
        $this->assertSame(
            ['id', 'status', 'created_at', 'customer_id', 'user_id', 'customer_name', 'customer_deleted', 'user_name'],
            array_keys($order),
            'les mêmes colonnes que la fiche de la commande'
        );
        // Avant PHP 8.1, SQLite rend les nombres sous forme de texte : on compare les valeurs, pas leur type.
        $this->assertEquals(3, $order['id']);
        $this->assertSame('en_cours', $order['status']);
        $this->assertSame('2026-12-05T08:30:00Z', $order['created_at']);
        $this->assertEquals(1, $order['customer_id']);
        $this->assertEquals(3, $order['user_id']);
        $this->assertSame('École Les Lys', $order['customer_name']);
        $this->assertEquals(0, $order['customer_deleted']);
        $this->assertSame('Employe Test', $order['user_name']);
    }

    public function testFindWithDetailsGivesTheUserWhoEnteredTheOrder(): void
    {
        $order = $this->model()->findWithDetails(4);

        $this->assertIsArray($order);
        $this->assertSame('Gestionnaire Test', $order['user_name']);
        $this->assertEquals(2, $order['user_id']);
        $this->assertSame('Rasoa Marie', $order['customer_name'], 'la commande n° 4 est celle du client n° 3');
    }

    public function testFindWithDetailsOfAnUnknownOrderIsNull(): void
    {
        $this->assertNull($this->model()->findWithDetails(9999));
        $this->assertNull($this->model()->findWithDetails(0));
        $this->assertNull($this->model()->findWithDetails(-1));
    }

    public function testFindWithDetailsStillGivesTheOrderOfADeletedCustomer(): void
    {
        $this->assertSame(1, (new Customer($this->db))->softDelete(1));

        $order = $this->model()->findWithDetails(3);

        $this->assertIsArray($order);
        $this->assertSame('École Les Lys', $order['customer_name'], 'la commande garde le nom du client supprimé');
        $this->assertEquals(1, $order['customer_deleted']);
        $this->assertEquals(0, $this->model()->findWithDetails(4)['customer_deleted'] ?? null, 'les autres clients ne changent pas');
    }

    public function testFindWithDetailsFollowsTheNewNameOfTheCustomerAndTheUser(): void
    {
        $this->db->exec("UPDATE customers SET name = 'Nouveau nom' WHERE id = 1");
        $this->db->exec("UPDATE users SET name = 'Nouvel employe' WHERE id = 3");

        $order = $this->model()->findWithDetails(3);

        $this->assertIsArray($order);
        $this->assertSame('Nouveau nom', $order['customer_name']);
        $this->assertSame('Nouvel employe', $order['user_name']);
        $this->assertSame('en_cours', $order['status'], 'le statut n\'est pas confondu avec une autre colonne');
    }

    public function testTheSameModelObjectCanBeUsedForSeveralSearches(): void
    {
        $model = $this->model();

        $this->assertSame('livree', $model->findWithDetails(1)['status'] ?? null);
        $this->assertNull($model->findWithDetails(9999));
        $this->assertSame('livree', $model->findWithDetails(1)['status'] ?? null);
        $this->assertSame('en_cours', $model->findWithDetails(3)['status'] ?? null);
    }

    // ------------------------------------------------------------------
    // statusOf
    // ------------------------------------------------------------------

    public function testStatusOfGivesTheCurrentStatus(): void
    {
        $this->assertSame('livree', $this->model()->statusOf(1));
        $this->assertSame('en_cours', $this->model()->statusOf(3));
        $this->assertSame('annulee', $this->model()->statusOf(5));
    }

    public function testStatusOfAnUnknownOrderIsNull(): void
    {
        $this->assertNull($this->model()->statusOf(9999));
        $this->assertNull($this->model()->statusOf(0));
    }

    // ------------------------------------------------------------------
    // add
    // ------------------------------------------------------------------

    public function testAddInsertsTheOrderAndGivesItsNumber(): void
    {
        $before = $this->countRows('SELECT COUNT(*) FROM orders');

        $id = $this->model()->add(['customer_id' => 2, 'user_id' => 3, 'status' => 'en_cours']);

        $this->assertSame($before + 1, $this->countRows('SELECT COUNT(*) FROM orders'));
        $this->assertGreaterThan(6, $id);
        $row = $this->row($id);
        $this->assertEquals(2, $row['customer_id']);
        $this->assertEquals(3, $row['user_id']);
        $this->assertSame('en_cours', $row['status']);
        $this->assertMatchesRegularExpression(self::ISO_DATE, (string) $row['created_at'], 'la date de création vient de la base, en UTC');
    }

    public function testAddWithoutAStatusGivesAnOrderInProgress(): void
    {
        $id = $this->model()->add(['customer_id' => 2, 'user_id' => 3]);

        $this->assertSame('en_cours', $this->row($id)['status']);
    }

    public function testAddIgnoresTheColumnsAFormMayNotWrite(): void
    {
        $id = $this->model()->add(['customer_id' => 2, 'user_id' => 3, 'id' => 1, 'created_at' => '1999-01-01T00:00:00Z']);

        $this->assertNotSame(1, $id, 'le numéro est choisi par la base');
        $this->assertNotSame('1999-01-01T00:00:00Z', $this->row($id)['created_at']);
        $this->assertSame('livree', $this->row(1)['status'], 'la commande n° 1 n\'est pas touchée');
    }

    public function testAddWithoutAnyAllowedColumnIsRefused(): void
    {
        $before = $this->countRows('SELECT COUNT(*) FROM orders');

        try {
            $this->model()->add(['id' => 50, 'created_at' => 'x']);
            $this->fail('add() doit refuser des données sans colonne permise');
        } catch (InvalidArgumentException $e) {
            $this->assertSame($before, $this->countRows('SELECT COUNT(*) FROM orders'));
        }
    }

    public function testAddWithAnUnknownCustomerOrUserIsRefusedByTheDatabase(): void
    {
        $before = $this->countRows('SELECT COUNT(*) FROM orders');

        foreach ([['customer_id' => 99, 'user_id' => 3], ['customer_id' => 2, 'user_id' => 99]] as $data) {
            try {
                $this->model()->add($data);
                $this->fail('la base doit refuser une commande sans client ou sans utilisateur connu');
            } catch (PDOException $e) {
                $this->assertSame($before, $this->countRows('SELECT COUNT(*) FROM orders'));
            }
        }
    }

    public function testAddWithAnUnknownStatusIsRefusedByTheDatabase(): void
    {
        $before = $this->countRows('SELECT COUNT(*) FROM orders');

        try {
            $this->model()->add(['customer_id' => 2, 'user_id' => 3, 'status' => 'perdue']);
            $this->fail('la base doit refuser un statut inconnu');
        } catch (PDOException $e) {
            $this->assertSame($before, $this->countRows('SELECT COUNT(*) FROM orders'));
        }
    }

    // ------------------------------------------------------------------
    // changeStatus
    // ------------------------------------------------------------------

    public function testChangeStatusMovesTheOrderFromTheOldStatusToTheNewOne(): void
    {
        $before = $this->row(3);

        $changed = $this->model()->changeStatus(3, 'en_cours', 'livree');

        $this->assertSame(1, $changed);
        $after = $this->row(3);
        $this->assertSame('livree', $after['status']);
        $this->assertSame($before['customer_id'], $after['customer_id']);
        $this->assertSame($before['user_id'], $after['user_id']);
        $this->assertSame($before['created_at'], $after['created_at']);
    }

    public function testChangeStatusTouchesOnlyTheGivenOrder(): void
    {
        $this->model()->changeStatus(3, 'en_cours', 'annulee');

        $this->assertSame('en_cours', $this->row(4)['status'], 'la commande n° 4 est aussi « en cours » et ne change pas');
        $this->assertSame('en_cours', $this->row(6)['status']);
        $this->assertSame(2, $this->countRows("SELECT COUNT(*) FROM orders WHERE status = 'en_cours'"));
    }

    public function testChangeStatusWritesNothingIfTheOrderIsNotAtTheOldStatusAnymore(): void
    {
        $this->assertSame(1, $this->model()->changeStatus(3, 'en_cours', 'annulee'));

        // Quelqu'un d'autre vient d'annuler la commande : une deuxième personne qui la croit « en cours » ne l'écrase pas.
        $this->assertSame(0, $this->model()->changeStatus(3, 'en_cours', 'livree'));
        $this->assertSame('annulee', $this->row(3)['status']);
    }

    public function testChangeStatusOfAnUnknownOrderChangesNothing(): void
    {
        $total = $this->countRows("SELECT COUNT(*) FROM orders WHERE status = 'livree'");

        $this->assertSame(0, $this->model()->changeStatus(9999, 'en_cours', 'livree'));
        $this->assertSame($total, $this->countRows("SELECT COUNT(*) FROM orders WHERE status = 'livree'"));
    }

    public function testChangeStatusRefusesAStatusUnknownToTheDatabase(): void
    {
        try {
            $this->model()->changeStatus(3, 'en_cours', 'perdue');
            $this->fail('la base doit refuser un statut inconnu');
        } catch (PDOException $e) {
            $this->assertSame('en_cours', $this->row(3)['status']);
        }
    }

    public function testChangeStatusLeavesTheRulesOfOrderStatusToTheController(): void
    {
        // Quel changement est permis (OrderStatus::canChange) est vérifié par le contrôleur, avant d'appeler le modèle.
        $this->assertSame(1, $this->model()->changeStatus(1, 'livree', 'en_cours'));
    }

    public function testChangeStatusDoesNotWriteTheStatusHistory(): void
    {
        $history = $this->countRows('SELECT COUNT(*) FROM order_status_history');

        $this->model()->changeStatus(3, 'en_cours', 'livree');

        $this->assertSame($history, $this->countRows('SELECT COUNT(*) FROM order_status_history'), 'l\'historique est écrit par le contrôleur, dans la même transaction');
    }

    // ------------------------------------------------------------------
    // lockStatus
    // ------------------------------------------------------------------

    public function testLockStatusIsTrueWhileTheOrderHasThatStatusAndKeepsIt(): void
    {
        $before = $this->row(3);

        $this->assertTrue($this->model()->lockStatus(3, 'en_cours'));

        $this->assertSame($before, $this->row(3), 'le verrou ne change rien à la commande');
    }

    public function testLockStatusIsFalseIfTheStatusIsNotTheExpectedOne(): void
    {
        $this->assertFalse($this->model()->lockStatus(3, 'livree'));
        $this->assertFalse($this->model()->lockStatus(1, 'en_cours'));
        $this->assertSame('en_cours', $this->row(3)['status']);
        $this->assertSame('livree', $this->row(1)['status']);
    }

    public function testLockStatusIsFalseForAnUnknownOrder(): void
    {
        $this->assertFalse($this->model()->lockStatus(9999, 'en_cours'));
    }

    // ------------------------------------------------------------------
    // Transaction
    // ------------------------------------------------------------------

    public function testTheModelWorksInsideTheTransactionOfTheConnection(): void
    {
        $before = $this->row(3);
        $orders = $this->countRows('SELECT COUNT(*) FROM orders');

        try {
            $this->db->transaction(function (SimplePdo $db): void {
                $this->assertTrue((new Order($db))->lockStatus(3, 'en_cours'));
                $this->assertSame(1, (new Order($db))->changeStatus(3, 'en_cours', 'livree'));
                $this->assertSame('livree', (new Order($db))->statusOf(3));
                $newId = (new Order($db))->add(['customer_id' => 2, 'user_id' => 3]);
                $this->assertSame('en_cours', (new Order($db))->statusOf($newId));
                throw new RuntimeException('échec après les écritures');
            });
            $this->fail('l\'exception aurait dû sortir de la transaction');
        } catch (RuntimeException $e) {
            // La transaction est annulée : ni le changement de statut ni la nouvelle commande ne restent.
            $this->assertSame($before, $this->row(3));
            $this->assertSame($orders, $this->countRows('SELECT COUNT(*) FROM orders'));
        }
    }
}
