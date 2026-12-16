<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Model\PasswordReset;
use App\Utils\SecureToken;
use flight\database\SimplePdo;
use flight\util\Collection;
use InvalidArgumentException;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

/**
 * Le modèle des demandes de réinitialisation (App\Model\PasswordReset) est essayé sur une vraie base SQLite en mémoire,
 * créée à partir de database/schema.sql et database/seed.sql (comptes n° 1 administrateur, n° 2 gestionnaire, n° 3 employé).
 */
class PasswordResetModelTest extends TestCase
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

    private function model(): PasswordReset
    {
        return new PasswordReset($this->db);
    }

    /**
     * @return array<string, mixed>
     */
    private function row(int $id): array
    {
        $rows = $this->db->fetchAll('SELECT * FROM password_resets WHERE id = ?', [$id]);
        $this->assertCount(1, $rows, 'la demande n° ' . $id . ' doit être dans la table');

        // SimplePdo rend chaque ligne sous la forme d'un objet Collection.
        return $rows[0] instanceof Collection ? $rows[0]->getData() : $rows[0];
    }

    private function countRows(): int
    {
        return (int) $this->db->fetchField('SELECT COUNT(*) FROM password_resets');
    }

    /**
     * Une demande avec une date de création choisie (la base mettrait « maintenant »).
     */
    private function insertAt(int $userId, string $createdAt): void
    {
        $this->db->insert('password_resets', [
            'user_id' => $userId,
            'token_hash' => SecureToken::hash(SecureToken::generate()),
            'expires_at' => '2026-12-31T00:00:00Z',
            'created_at' => $createdAt,
        ]);
    }

    // ------------------------------------------------------------------
    // add
    // ------------------------------------------------------------------

    public function testTheTableStartsEmpty(): void
    {
        $this->assertSame(0, $this->countRows());
    }

    public function testAddStoresTheHashAndTheEndDateAndReturnsTheNewNumber(): void
    {
        $hash = SecureToken::hash(SecureToken::generate());

        $id = $this->model()->add(['user_id' => 3, 'token_hash' => $hash, 'expires_at' => '2026-12-16T09:00:00Z']);

        $row = $this->row($id);
        $this->assertSame(3, (int) $row['user_id']);
        $this->assertSame($hash, $row['token_hash']);
        $this->assertSame('2026-12-16T09:00:00Z', $row['expires_at']);
        $this->assertNull($row['used_at'], 'un lien neuf n\'a pas encore servi');
        $this->assertMatchesRegularExpression(self::ISO_DATE, (string) $row['created_at']);
    }

    public function testAddReturnsADifferentNumberEachTime(): void
    {
        $first = $this->model()->add(['user_id' => 3, 'token_hash' => 'a1', 'expires_at' => '2026-12-16T09:00:00Z']);
        $second = $this->model()->add(['user_id' => 3, 'token_hash' => 'b2', 'expires_at' => '2026-12-16T09:00:00Z']);

        $this->assertNotSame($first, $second);
        $this->assertSame(2, $this->countRows());
    }

    public function testAddIgnoresTheColumnsThatAreNotInTheAllowList(): void
    {
        $id = $this->model()->add([
            'id' => 999,
            'user_id' => 2,
            'token_hash' => 'abc',
            'expires_at' => '2026-12-16T09:00:00Z',
            'used_at' => '2020-01-01T00:00:00Z',
            'created_at' => '2020-01-01T00:00:00Z',
        ]);

        $row = $this->row($id);
        $this->assertNotSame(999, $id);
        $this->assertNull($row['used_at'], 'used_at ne s\'écrit jamais à la création');
        $this->assertNotSame('2020-01-01T00:00:00Z', $row['created_at'], 'created_at vient de la base');
    }

    public function testAddWithoutAnyAllowedColumnIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        try {
            $this->model()->add(['used_at' => '2020-01-01T00:00:00Z', 'foo' => 'bar']);
        } finally {
            $this->assertSame(0, $this->countRows());
        }
    }

    public function testTheSameHashCannotBeStoredTwice(): void
    {
        $this->model()->add(['user_id' => 3, 'token_hash' => 'meme-empreinte', 'expires_at' => '2026-12-16T09:00:00Z']);

        $this->expectException(PDOException::class);

        try {
            $this->model()->add(['user_id' => 2, 'token_hash' => 'meme-empreinte', 'expires_at' => '2026-12-16T09:00:00Z']);
        } finally {
            $this->assertSame(1, $this->countRows());
        }
    }

    public function testARequestForAnUnknownAccountIsRefusedByTheDatabase(): void
    {
        $this->expectException(PDOException::class);

        try {
            $this->model()->add(['user_id' => 9999, 'token_hash' => 'abc', 'expires_at' => '2026-12-16T09:00:00Z']);
        } finally {
            $this->assertSame(0, $this->countRows());
        }
    }

    public function testTheTokenAndTheEndDateAreMandatory(): void
    {
        $this->expectException(PDOException::class);

        $this->model()->add(['user_id' => 3, 'token_hash' => 'abc']);
    }

    // ------------------------------------------------------------------
    // countSince
    // ------------------------------------------------------------------

    public function testCountSinceCountsOnlyTheRequestsOfThatAccount(): void
    {
        $this->insertAt(3, '2026-12-16T08:30:00Z');
        $this->insertAt(3, '2026-12-16T08:40:00Z');
        $this->insertAt(2, '2026-12-16T08:45:00Z');

        $this->assertSame(2, $this->model()->countSince(3, '2026-12-16T08:00:00Z'));
        $this->assertSame(1, $this->model()->countSince(2, '2026-12-16T08:00:00Z'));
        $this->assertSame(0, $this->model()->countSince(1, '2026-12-16T08:00:00Z'));
    }

    public function testCountSinceIgnoresTheRequestsThatAreOlderThanTheWindow(): void
    {
        $this->insertAt(3, '2026-12-16T06:59:59Z');
        $this->insertAt(3, '2026-12-16T07:30:00Z');

        $this->assertSame(1, $this->model()->countSince(3, '2026-12-16T07:00:00Z'));
    }

    public function testCountSinceIncludesARequestMadeExactlyAtTheStartOfTheWindow(): void
    {
        $this->insertAt(3, '2026-12-16T07:00:00Z');

        $this->assertSame(1, $this->model()->countSince(3, '2026-12-16T07:00:00Z'));
        $this->assertSame(0, $this->model()->countSince(3, '2026-12-16T07:00:01Z'));
    }

    public function testCountSinceCountsTheRequestsThatAlreadyServed(): void
    {
        $this->insertAt(3, '2026-12-16T08:00:00Z');
        $this->db->update('password_resets', ['used_at' => '2026-12-16T08:05:00Z'], 'user_id = ?', [3]);

        $this->assertSame(1, $this->model()->countSince(3, '2026-12-16T07:00:00Z'));
    }

    public function testCountSinceWorksOnTheDateGivenByTheDatabaseItself(): void
    {
        $this->model()->add(['user_id' => 3, 'token_hash' => 'abc', 'expires_at' => '2099-01-01T00:00:00Z']);

        $this->assertSame(1, $this->model()->countSince(3, gmdate('Y-m-d\TH:i:s\Z', time() - 60)));
        $this->assertSame(0, $this->model()->countSince(3, gmdate('Y-m-d\TH:i:s\Z', time() + 3600)));
    }

    // ------------------------------------------------------------------
    // findByToken
    // ------------------------------------------------------------------

    /**
     * Une demande pour ce compte ; rend le jeton en clair (celui du lien).
     */
    private function addRequest(int $userId, string $expiresAt = '2026-12-16T15:00:00Z'): string
    {
        $token = SecureToken::generate();
        $this->model()->add(['user_id' => $userId, 'token_hash' => SecureToken::hash($token), 'expires_at' => $expiresAt]);

        return $token;
    }

    private function usedAt(string $token): ?string
    {
        $value = $this->db->fetchField('SELECT used_at FROM password_resets WHERE token_hash = ?', [SecureToken::hash($token)]);

        return $value === null ? null : (string) $value;
    }

    public function testFindByTokenRetrievesTheRequestFromTheTokenInTheLink(): void
    {
        $this->addRequest(2);
        $token = $this->addRequest(3, '2026-12-16T15:30:00Z');

        $row = $this->model()->findByToken($token);

        $this->assertNotNull($row);
        $this->assertSame(3, (int) $row['user_id']);
        $this->assertSame('2026-12-16T15:30:00Z', $row['expires_at']);
        $this->assertNull($row['used_at']);
    }

    public function testFindByTokenReturnsNullForAnUnknownToken(): void
    {
        $this->addRequest(3);

        $this->assertNull($this->model()->findByToken(SecureToken::generate()));
    }

    public function testFindByTokenDoesNotAcceptTheStoredHashAsAToken(): void
    {
        $token = $this->addRequest(3);

        // Quelqu'un qui lirait la base ne peut pas ouvrir le lien : l'empreinte ne vaut pas le jeton.
        $this->assertNull($this->model()->findByToken(SecureToken::hash($token)));
    }

    /**
     * @dataProvider notATokenProvider
     */
    public function testFindByTokenReturnsNullForTextThatCannotBeAToken(string $text): void
    {
        $this->addRequest(3);

        $this->assertNull($this->model()->findByToken($text));
    }

    /**
     * @return array<string, array{string}>
     */
    public function notATokenProvider(): array
    {
        return [
            'vide' => [''],
            'court' => ['abc'],
            'injection SQL' => ["' OR '1'='1"],
            'majuscules' => [str_repeat('A', 64)],
        ];
    }

    // ------------------------------------------------------------------
    // stateOf
    // ------------------------------------------------------------------

    public function testStateOfAnUnknownRequestIsUnknown(): void
    {
        $this->assertSame(PasswordReset::STATE_UNKNOWN, PasswordReset::stateOf(null, '2026-12-16T14:00:00Z'));
    }

    public function testStateOfARequestThatHasNotExpiredAndNotServedIsUsable(): void
    {
        $row = ['used_at' => null, 'expires_at' => '2026-12-16T14:00:01Z'];

        $this->assertSame(PasswordReset::STATE_USABLE, PasswordReset::stateOf($row, '2026-12-16T14:00:00Z'));
    }

    public function testStateOfARequestIsExpiredAtTheExactSecondOfItsEndDate(): void
    {
        $row = ['used_at' => null, 'expires_at' => '2026-12-16T14:00:00Z'];

        $this->assertSame(PasswordReset::STATE_EXPIRED, PasswordReset::stateOf($row, '2026-12-16T14:00:00Z'));
        $this->assertSame(PasswordReset::STATE_EXPIRED, PasswordReset::stateOf($row, '2026-12-16T14:00:01Z'));
        $this->assertSame(PasswordReset::STATE_USABLE, PasswordReset::stateOf($row, '2026-12-16T13:59:59Z'));
    }

    public function testStateOfARequestThatServedIsUsedEvenIfItAlsoExpired(): void
    {
        $row = ['used_at' => '2026-12-16T13:00:00Z', 'expires_at' => '2026-12-16T13:30:00Z'];

        $this->assertSame(PasswordReset::STATE_USED, PasswordReset::stateOf($row, '2026-12-16T14:00:00Z'));
        $this->assertSame(PasswordReset::STATE_USED, PasswordReset::stateOf($row, '2026-12-16T13:10:00Z'));
    }

    // ------------------------------------------------------------------
    // consume
    // ------------------------------------------------------------------

    public function testConsumeMarksTheLinkAsUsedAndReturnsOne(): void
    {
        $token = $this->addRequest(3);
        $row = $this->model()->findByToken($token);
        $this->assertNotNull($row);

        $this->assertSame(1, $this->model()->consume((int) $row['id'], '2026-12-16T14:00:00Z'));

        $this->assertSame('2026-12-16T14:00:00Z', $this->usedAt($token));
    }

    public function testAnotherSubmissionOfTheSameLinkGetsZeroAndChangesNothing(): void
    {
        $token = $this->addRequest(3);
        $row = $this->model()->findByToken($token);
        $this->assertNotNull($row);
        $id = (int) $row['id'];

        $this->assertSame(1, $this->model()->consume($id, '2026-12-16T14:00:00Z'));
        $this->assertSame(0, $this->model()->consume($id, '2026-12-16T14:05:00Z'), 'un lien ne sert qu\'une seule fois');

        $this->assertSame('2026-12-16T14:00:00Z', $this->usedAt($token), 'la date du premier usage ne change pas');
    }

    public function testConsumeRefusesAnExpiredLink(): void
    {
        $token = $this->addRequest(3, '2026-12-16T14:00:00Z');
        $row = $this->model()->findByToken($token);
        $this->assertNotNull($row);

        $this->assertSame(0, $this->model()->consume((int) $row['id'], '2026-12-16T14:00:00Z'));
        $this->assertSame(0, $this->model()->consume((int) $row['id'], '2026-12-16T15:00:00Z'));

        $this->assertNull($this->usedAt($token));
    }

    public function testConsumeOnlyTouchesTheGivenRequest(): void
    {
        $first = $this->addRequest(3);
        $second = $this->addRequest(3);
        $row = $this->model()->findByToken($first);
        $this->assertNotNull($row);

        $this->model()->consume((int) $row['id'], '2026-12-16T14:00:00Z');

        $this->assertNotNull($this->usedAt($first));
        $this->assertNull($this->usedAt($second));
    }

    public function testConsumeOfAnUnknownNumberReturnsZero(): void
    {
        $this->assertSame(0, $this->model()->consume(9999, '2026-12-16T14:00:00Z'));
    }

    // ------------------------------------------------------------------
    // invalidateUnusedOf
    // ------------------------------------------------------------------

    public function testInvalidateUnusedOfCancelsTheOtherLinksOfTheAccountOnly(): void
    {
        $mine1 = $this->addRequest(3);
        $mine2 = $this->addRequest(3);
        $other = $this->addRequest(2);

        $this->assertSame(2, $this->model()->invalidateUnusedOf(3, '2026-12-16T14:00:00Z'));

        $this->assertSame('2026-12-16T14:00:00Z', $this->usedAt($mine1));
        $this->assertSame('2026-12-16T14:00:00Z', $this->usedAt($mine2));
        $this->assertNull($this->usedAt($other), 'le lien d\'un autre compte reste utilisable');
    }

    public function testInvalidateUnusedOfKeepsTheDateOfTheLinksThatAlreadyServed(): void
    {
        $used = $this->addRequest(3);
        $row = $this->model()->findByToken($used);
        $this->assertNotNull($row);
        $this->model()->consume((int) $row['id'], '2026-12-16T13:00:00Z');
        $this->addRequest(3);

        $this->assertSame(1, $this->model()->invalidateUnusedOf(3, '2026-12-16T14:00:00Z'));

        $this->assertSame('2026-12-16T13:00:00Z', $this->usedAt($used));
    }

    public function testInvalidateUnusedOfAnAccountWithoutLinksReturnsZero(): void
    {
        $this->assertSame(0, $this->model()->invalidateUnusedOf(1, '2026-12-16T14:00:00Z'));
    }

    // ------------------------------------------------------------------
    // Règles de la table
    // ------------------------------------------------------------------

    public function testAnAccountThatHasRequestsCannotBeDeletedBehindTheirBack(): void
    {
        // Un compte tout neuf : aucune commande ni ligne de journal ne le retient, seule la demande l'empêche d'être supprimé.
        $userId = (int) $this->db->insert('users', [
            'name' => 'Compte Neuf',
            'email' => 'neuf@papeterie.test',
            'password_hash' => 'x',
            'role' => 'utilisateur',
        ]);
        $this->model()->add(['user_id' => $userId, 'token_hash' => 'abc', 'expires_at' => '2026-12-16T09:00:00Z']);

        try {
            $this->db->exec('DELETE FROM users WHERE id = ' . $userId);
            $this->fail('La suppression du compte aurait dû être refusée par la clé étrangère.');
        } catch (PDOException $e) {
            $this->assertSame(1, $this->countRows(), 'la demande est toujours là');
            $this->assertSame(1, (int) $this->db->fetchField('SELECT COUNT(*) FROM users WHERE id = ?', [$userId]));
        }
    }

    public function testAnAccountWithoutRequestsCanStillBeDeleted(): void
    {
        $userId = (int) $this->db->insert('users', [
            'name' => 'Compte Neuf',
            'email' => 'neuf@papeterie.test',
            'password_hash' => 'x',
            'role' => 'utilisateur',
        ]);

        $this->db->exec('DELETE FROM users WHERE id = ' . $userId);

        $this->assertSame(0, (int) $this->db->fetchField('SELECT COUNT(*) FROM users WHERE id = ?', [$userId]));
    }

    public function testTheLimitsAreThreeRequestsPerHour(): void
    {
        $this->assertSame(3, PasswordReset::MAX_REQUESTS);
        $this->assertSame(3600, PasswordReset::LIFETIME_SECONDS);
    }
}
