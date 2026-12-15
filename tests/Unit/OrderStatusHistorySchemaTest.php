<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Utils\OrderStatus;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

/**
 * L'historique des statuts (table order_status_history) doit rester d'accord avec le schéma, les données de
 * démonstration et les règles de changement de statut (OrderStatus).
 *
 * Les tests créent une base SQLite en mémoire à partir de database/schema.sql et database/seed.sql.
 */
class OrderStatusHistorySchemaTest extends TestCase
{
    /** @var PDO */
    private $pdo;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        // schema.sql active lui-même les clés étrangères (PRAGMA foreign_keys = ON).
        $this->pdo->exec($this->read('database/schema.sql'));
        $this->pdo->exec($this->read('database/seed.sql'));
    }

    private function read(string $relativePath): string
    {
        $content = file_get_contents(dirname(__DIR__, 2) . '/' . $relativePath);
        $this->assertIsString($content, $relativePath . ' est introuvable');

        return $content;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(string $sql): array
    {
        $statement = $this->pdo->query($sql);
        if ($statement === false) {
            $this->fail('Requête impossible : ' . $sql);
        }

        return array_values($statement->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Les lignes d'historique de chaque commande, dans l'ordre où elles ont été écrites.
     *
     * @return array<int, list<array<string, mixed>>>
     */
    private function historyByOrder(): array
    {
        $byOrder = [];
        foreach ($this->rows('SELECT order_id, from_status, to_status, user_id, changed_at FROM order_status_history ORDER BY id') as $row) {
            $byOrder[(int) $row['order_id']][] = $row;
        }

        return $byOrder;
    }

    public function testEveryDemoOrderStartsWithACreationLineWrittenByItsAuthor(): void
    {
        $history = $this->historyByOrder();
        $orders = $this->rows('SELECT id, user_id, created_at FROM orders ORDER BY id');
        $this->assertNotEmpty($orders);

        foreach ($orders as $order) {
            $first = $history[(int) $order['id']][0] ?? null;
            if ($first === null) {
                $this->fail('La commande n°' . $order['id'] . ' n\'a pas d\'historique');
            }
            $this->assertNull($first['from_status'], 'La première ligne n\'a pas d\'ancien statut');
            $this->assertSame(OrderStatus::IN_PROGRESS, $first['to_status']);
            $this->assertSame($order['user_id'], $first['user_id']);
            $this->assertSame($order['created_at'], $first['changed_at']);
        }
    }

    public function testTheLastLineOfEachDemoOrderIsItsCurrentStatus(): void
    {
        $history = $this->historyByOrder();

        foreach ($this->rows('SELECT id, status FROM orders ORDER BY id') as $order) {
            $lines = $history[(int) $order['id']] ?? [];
            if ($lines === []) {
                $this->fail('La commande n°' . $order['id'] . ' n\'a pas d\'historique');
            }
            $last = $lines[count($lines) - 1];
            $this->assertSame($order['status'], $last['to_status'], 'Commande n°' . $order['id']);
        }
    }

    public function testEveryChangeInTheDemoDataFollowsTheStatusRules(): void
    {
        foreach ($this->historyByOrder() as $orderId => $lines) {
            $previous = null;
            foreach ($lines as $line) {
                if ($previous !== null) {
                    $this->assertSame($previous['to_status'], $line['from_status'], 'Commande n°' . $orderId . ' : la ligne ne part pas du statut d\'arrivée précédent');
                    $this->assertTrue(
                        OrderStatus::canChange($line['from_status'], $line['to_status']),
                        'Commande n°' . $orderId . ' : changement interdit par OrderStatus'
                    );
                    $this->assertGreaterThanOrEqual($previous['changed_at'], $line['changed_at'], 'Commande n°' . $orderId . ' : dates dans le désordre');
                }
                $previous = $line;
            }
        }
    }

    public function testNoForeignKeyIsBroken(): void
    {
        $this->assertSame([], $this->rows('PRAGMA foreign_key_check'));
    }

    public function testEveryStatusListInTheSchemaIsTheListOfOrderStatus(): void
    {
        $schema = $this->read('database/schema.sql');
        preg_match_all('/IN \(([^)]*)\)/', $schema, $found);

        $lists = [];
        foreach ($found[1] as $list) {
            if (strpos($list, 'en_cours') !== false) {
                preg_match_all("/'([a-z_]+)'/", $list, $words);
                $lists[] = $words[1];
            }
        }

        // La table orders (status) et la table d'historique (from_status et to_status) : trois listes, toutes les mêmes.
        $this->assertCount(3, $lists);
        $expected = OrderStatus::all();
        sort($expected);
        foreach ($lists as $list) {
            sort($list);
            $this->assertSame($expected, $list);
        }
    }

    public function testTheDatabaseRefusesAnUnknownStatusInTheHistory(): void
    {
        $this->expectException(PDOException::class);
        $this->pdo->exec("INSERT INTO order_status_history (order_id, from_status, to_status, user_id) VALUES (3, NULL, 'brouillon', 2)");
    }

    public function testADateIsWrittenByTheDatabaseWhenNoneIsGiven(): void
    {
        $this->pdo->exec("INSERT INTO order_status_history (order_id, from_status, to_status, user_id) VALUES (3, 'en_cours', 'livree', 2)");

        $rows = $this->rows('SELECT changed_at FROM order_status_history ORDER BY id DESC LIMIT 1');
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', (string) $rows[0]['changed_at']);
    }

    public function testDeletingAnOrderDeletesItsHistoryAndOnlyIt(): void
    {
        $before = $this->historyByOrder();
        $this->assertNotEmpty($before[1]);
        $this->assertNotEmpty($before[2]);

        $this->pdo->exec('DELETE FROM orders WHERE id = 1');

        $after = $this->historyByOrder();
        $this->assertArrayNotHasKey(1, $after);
        $this->assertSame($before[2], $after[2]);
    }

    public function testAnAccountThatAppearsInTheHistoryCannotBeDeleted(): void
    {
        $this->expectException(PDOException::class);
        $this->pdo->exec('DELETE FROM users WHERE id = 2');
    }
}
