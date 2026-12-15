<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Utils\AuditLog;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

/**
 * Le journal (table audit_log) doit rester d'accord avec le schéma, les données de démonstration et la classe AuditLog.
 *
 * Les tests créent une base SQLite en mémoire à partir de database/schema.sql et database/seed.sql.
 */
class AuditLogSchemaTest extends TestCase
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
     * Les valeurs permises par la contrainte CHECK d'une colonne de audit_log, lues dans le schéma.
     *
     * @return list<string>
     */
    private function allowedValues(string $column): array
    {
        $rows = $this->rows("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'audit_log'");
        $this->assertCount(1, $rows, 'la table audit_log doit exister');

        $sql = (string) $rows[0]['sql'];
        $found = preg_match('/CHECK \((?:' . $column . ' IS NULL OR )?' . $column . " IN \(([^)]*)\)\)/", $sql, $match);
        $this->assertSame(1, $found, 'contrainte CHECK introuvable pour ' . $column);

        preg_match_all("/'([^']+)'/", $match[1], $values);

        return $values[1];
    }

    public function testTheListOfActionsOfTheTableIsTheOneOfTheClass(): void
    {
        $this->assertSame(array_keys(AuditLog::ACTIONS), $this->allowedValues('action'));
    }

    public function testTheListOfTargetsOfTheTableIsTheOneOfTheClass(): void
    {
        $this->assertSame(array_keys(AuditLog::TARGETS), $this->allowedValues('target_type'));
    }

    public function testEveryActionOfTheClassIsAcceptedByTheTable(): void
    {
        foreach (array_keys(AuditLog::ACTIONS) as $action) {
            $this->pdo->prepare('INSERT INTO audit_log (user_id, action) VALUES (NULL, ?)')->execute([$action]);
        }

        $this->assertCount(5 + count(AuditLog::ACTIONS), $this->rows('SELECT id FROM audit_log'));
    }

    public function testAnUnknownActionIsRefusedByTheTable(): void
    {
        $this->expectException(PDOException::class);

        $this->pdo->exec("INSERT INTO audit_log (user_id, action) VALUES (1, 'mot_de_passe_change')");
    }

    public function testAnUnknownTargetIsRefusedByTheTable(): void
    {
        $this->expectException(PDOException::class);

        $this->pdo->exec("INSERT INTO audit_log (user_id, action, target_type) VALUES (1, 'delete_hard', 'table_secrete')");
    }

    public function testAFailedLoginMayHaveNoPersonAndNoTarget(): void
    {
        $this->pdo->exec("INSERT INTO audit_log (user_id, action, detail) VALUES (NULL, 'login_failed', 'E-mail saisi : x@exemple.test')");

        $rows = $this->rows("SELECT user_id, target_type, target_id FROM audit_log WHERE detail = 'E-mail saisi : x@exemple.test'");
        $this->assertCount(1, $rows);
        $this->assertNull($rows[0]['user_id']);
        $this->assertNull($rows[0]['target_type']);
        $this->assertNull($rows[0]['target_id']);
    }

    public function testTheDateIsFilledByTheDatabaseInTheSameFormatAsTheOtherTables(): void
    {
        $this->pdo->exec("INSERT INTO audit_log (user_id, action) VALUES (NULL, 'login_failed')");

        $rows = $this->rows('SELECT created_at FROM audit_log ORDER BY id DESC LIMIT 1');
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', (string) $rows[0]['created_at']);
    }

    public function testAPersonWhoHasLogLinesCannotBeDeleted(): void
    {
        $this->pdo->exec("INSERT INTO users (id, name, email, password_hash, role) VALUES (9, 'Test', 'test@exemple.test', 'x', 'utilisateur')");
        $this->pdo->exec("INSERT INTO audit_log (user_id, action) VALUES (9, 'role_changed')");

        try {
            $this->pdo->exec('DELETE FROM users WHERE id = 9');
            $this->fail('La suppression du compte aurait dû être refusée (le journal garde qui a agi).');
        } catch (PDOException $e) {
            $this->assertCount(1, $this->rows('SELECT id FROM users WHERE id = 9'));
        }
    }

    public function testALogLineStaysWhenItsTargetDisappears(): void
    {
        // Pas de clé étrangère sur la cible : la ligne du journal doit survivre à une suppression définitive.
        $this->pdo->exec("INSERT INTO customers (id, name) VALUES (9, 'Client de passage')");
        $this->pdo->exec("INSERT INTO audit_log (user_id, action, target_type, target_id) VALUES (1, 'delete_hard', 'customer', 9)");
        $this->pdo->exec('DELETE FROM customers WHERE id = 9');

        $this->assertCount(1, $this->rows("SELECT id FROM audit_log WHERE action = 'delete_hard' AND target_id = 9"));
    }

    public function testTheDemoDataHasNoBrokenLink(): void
    {
        $this->assertSame([], $this->rows('PRAGMA foreign_key_check'));
    }

    public function testEverySoftDeletedItemOfTheDemoDataHasItsLineInTheJournal(): void
    {
        $deleted = array_merge(
            array_map(static function (array $row): array {
                return ['customer', $row['id'], $row['deleted_at']];
            }, $this->rows('SELECT id, deleted_at FROM customers WHERE deleted_at IS NOT NULL')),
            array_map(static function (array $row): array {
                return ['product', $row['id'], $row['deleted_at']];
            }, $this->rows('SELECT id, deleted_at FROM products WHERE deleted_at IS NOT NULL'))
        );
        $this->assertNotEmpty($deleted);

        foreach ($deleted as [$type, $id, $date]) {
            $lines = $this->rows(
                "SELECT created_at FROM audit_log WHERE action = 'delete_soft' AND target_type = '" . $type . "' AND target_id = " . (int) $id
            );
            $this->assertCount(1, $lines, 'ligne de journal pour ' . $type . ' n°' . $id);
            $this->assertSame($date, $lines[0]['created_at']);
        }
    }

    public function testEveryTargetOfTheDemoJournalExists(): void
    {
        $tables = ['user' => 'users', 'customer' => 'customers', 'product' => 'products', 'order' => 'orders'];

        foreach ($this->rows('SELECT id, target_type, target_id FROM audit_log WHERE target_id IS NOT NULL') as $line) {
            $table = $tables[(string) $line['target_type']] ?? null;
            if ($table === null) {
                $this->fail('cible sans type connu, ligne n°' . $line['id']);
            }
            $this->assertCount(1, $this->rows('SELECT id FROM ' . $table . ' WHERE id = ' . (int) $line['target_id']), 'ligne n°' . $line['id']);
        }
    }

    public function testTheDemoJournalContainsNoPasswordNoHashAndNoToken(): void
    {
        foreach ($this->rows('SELECT id, detail FROM audit_log') as $line) {
            $this->assertDoesNotMatchRegularExpression(
                '/mot de passe|password|\$2y\$|token|jeton/i',
                (string) $line['detail'],
                'ligne n°' . $line['id']
            );
        }
    }

    public function testTheJournalOfTheDemoDataIsInChronologicalOrderOfItsNumbers(): void
    {
        $dates = array_column($this->rows('SELECT created_at FROM audit_log ORDER BY id'), 'created_at');
        $sorted = $dates;
        sort($sorted);

        $this->assertSame($sorted, $dates);
    }
}
