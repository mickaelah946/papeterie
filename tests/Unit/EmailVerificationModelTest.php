<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Model\EmailVerification;
use App\Model\OneTimeToken;
use App\Utils\SecureToken;
use flight\database\SimplePdo;
use flight\util\Collection;
use InvalidArgumentException;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

/**
 * Le modèle des liens de vérification d'adresse (App\Model\EmailVerification) sur une vraie base SQLite en mémoire,
 * créée à partir de database/schema.sql et database/seed.sql.
 * Les règles communes (un seul usage, expiration, annulation) sont les mêmes que pour « mot de passe oublié » :
 * elles sont détaillées dans PasswordResetModelTest. Ici on vérifie que cette table-ci les applique aussi, et ce qui lui est propre.
 */
class EmailVerificationModelTest extends TestCase
{
    /** @var SimplePdo */
    private $db;

    protected function setUp(): void
    {
        $this->db = new SimplePdo('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->exec($this->read('database/schema.sql'));
        $this->db->exec($this->read('database/seed.sql'));
    }

    private function read(string $relativePath): string
    {
        $content = file_get_contents(dirname(__DIR__, 2) . '/' . $relativePath);
        $this->assertIsString($content, $relativePath . ' est introuvable');

        return $content;
    }

    private function model(): EmailVerification
    {
        return new EmailVerification($this->db);
    }

    private function countRows(): int
    {
        return (int) $this->db->fetchField('SELECT COUNT(*) FROM email_verifications');
    }

    /**
     * Un lien pour ce compte et cette adresse ; rend le jeton en clair.
     */
    private function addLink(int $userId, string $email = 'employe@papeterie.test', string $expiresAt = '2026-12-17T14:00:00Z'): string
    {
        $token = SecureToken::generate();
        $this->model()->add(['user_id' => $userId, 'email' => $email, 'token_hash' => SecureToken::hash($token), 'expires_at' => $expiresAt]);

        return $token;
    }

    private function usedAt(string $token): ?string
    {
        $value = $this->db->fetchField('SELECT used_at FROM email_verifications WHERE token_hash = ?', [SecureToken::hash($token)]);

        return $value === null ? null : (string) $value;
    }

    public function testTheRulesAreThoseOfTheEmailVerification(): void
    {
        $this->assertSame(86400, EmailVerification::LIFETIME_SECONDS, 'un lien vaut 24 heures');
        $this->assertSame(3600, EmailVerification::WINDOW_SECONDS, 'les demandes sont comptées sur 1 heure');
        $this->assertSame(3, EmailVerification::MAX_REQUESTS);
        $this->assertInstanceOf(OneTimeToken::class, $this->model());
    }

    public function testTheTableStartsEmptyAndTheDemoAccountsAreAlreadyVerified(): void
    {
        $this->assertSame(0, $this->countRows());
        $this->assertSame(3, (int) $this->db->fetchField('SELECT COUNT(*) FROM users WHERE email_verified_at IS NOT NULL'));
    }

    public function testAddStoresTheAddressToVerifyTheHashAndTheEndDate(): void
    {
        $hash = SecureToken::hash(SecureToken::generate());

        $id = $this->model()->add(['user_id' => 3, 'email' => 'nouvelle@exemple.mg', 'token_hash' => $hash, 'expires_at' => '2026-12-17T14:00:00Z']);

        $rows = $this->db->fetchAll('SELECT * FROM email_verifications WHERE id = ?', [$id]);
        $this->assertCount(1, $rows);
        // SimplePdo rend chaque ligne sous la forme d'un objet Collection.
        $row = $rows[0] instanceof Collection ? $rows[0]->getData() : $rows[0];
        $this->assertSame(3, (int) $row['user_id']);
        $this->assertSame('nouvelle@exemple.mg', $row['email']);
        $this->assertSame($hash, $row['token_hash']);
        $this->assertSame('2026-12-17T14:00:00Z', $row['expires_at']);
        $this->assertNull($row['used_at']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', (string) $row['created_at']);
    }

    public function testAddIgnoresTheColumnsThatAreNotInTheAllowList(): void
    {
        $id = $this->model()->add([
            'id' => 999,
            'user_id' => 2,
            'email' => 'gestion@papeterie.test',
            'token_hash' => 'abc',
            'expires_at' => '2026-12-17T14:00:00Z',
            'used_at' => '2020-01-01T00:00:00Z',
        ]);

        $this->assertNotSame(999, $id);
        $this->assertNull($this->db->fetchField('SELECT used_at FROM email_verifications WHERE id = ?', [$id]));
    }

    public function testAddWithoutAnyAllowedColumnIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->model()->add(['used_at' => '2020-01-01T00:00:00Z']);
    }

    public function testTheAddressToVerifyIsMandatory(): void
    {
        $this->expectException(PDOException::class);

        $this->model()->add(['user_id' => 3, 'token_hash' => 'abc', 'expires_at' => '2026-12-17T14:00:00Z']);
    }

    public function testTheSameHashCannotBeStoredTwice(): void
    {
        $this->model()->add(['user_id' => 3, 'email' => 'a@b.mg', 'token_hash' => 'meme', 'expires_at' => '2026-12-17T14:00:00Z']);

        $this->expectException(PDOException::class);

        $this->model()->add(['user_id' => 2, 'email' => 'c@d.mg', 'token_hash' => 'meme', 'expires_at' => '2026-12-17T14:00:00Z']);
    }

    public function testALinkForAnUnknownAccountIsRefusedByTheDatabase(): void
    {
        $this->expectException(PDOException::class);

        $this->model()->add(['user_id' => 9999, 'email' => 'a@b.mg', 'token_hash' => 'abc', 'expires_at' => '2026-12-17T14:00:00Z']);
    }

    public function testAnAccountThatHasLinksCannotBeDeletedBehindTheirBack(): void
    {
        $userId = (int) $this->db->insert('users', ['name' => 'Compte Neuf', 'email' => 'neuf@papeterie.test', 'password_hash' => 'x', 'role' => 'utilisateur']);
        $this->addLink($userId, 'neuf@papeterie.test');

        try {
            $this->db->exec('DELETE FROM users WHERE id = ' . $userId);
            $this->fail('La suppression du compte aurait dû être refusée par la clé étrangère.');
        } catch (PDOException $e) {
            $this->assertSame(1, $this->countRows());
        }
    }

    public function testFindByTokenReturnsTheRowWithItsAddress(): void
    {
        $this->addLink(2, 'gestion@papeterie.test');
        $token = $this->addLink(3, 'employe@papeterie.test');

        $row = $this->model()->findByToken($token);

        $this->assertNotNull($row);
        $this->assertSame(3, (int) $row['user_id']);
        $this->assertSame('employe@papeterie.test', $row['email']);
        $this->assertNull($this->model()->findByToken(SecureToken::generate()));
    }

    public function testAMadeUpOrStoredHashIsNotAWorkingLink(): void
    {
        $token = $this->addLink(3);

        $this->assertNull($this->model()->findByToken(SecureToken::hash($token)));
        $this->assertNull($this->model()->findByToken(''));
        $this->assertNull($this->model()->findByToken("' OR '1'='1"));
    }

    public function testCountSinceCountsTheLinksOfThatAccountInTheWindow(): void
    {
        $this->db->insert('email_verifications', ['user_id' => 3, 'email' => 'a@b.mg', 'token_hash' => 'h1', 'expires_at' => '2026-12-31T00:00:00Z', 'created_at' => '2026-12-16T12:59:59Z']);
        $this->db->insert('email_verifications', ['user_id' => 3, 'email' => 'a@b.mg', 'token_hash' => 'h2', 'expires_at' => '2026-12-31T00:00:00Z', 'created_at' => '2026-12-16T13:00:00Z']);
        $this->db->insert('email_verifications', ['user_id' => 2, 'email' => 'c@d.mg', 'token_hash' => 'h3', 'expires_at' => '2026-12-31T00:00:00Z', 'created_at' => '2026-12-16T13:30:00Z']);

        $this->assertSame(1, $this->model()->countSince(3, '2026-12-16T13:00:00Z'));
        $this->assertSame(2, $this->model()->countSince(3, '2026-12-16T12:00:00Z'));
        $this->assertSame(1, $this->model()->countSince(2, '2026-12-16T13:00:00Z'));
    }

    public function testALinkServesOnceAndOnlyBeforeItsEndDate(): void
    {
        $token = $this->addLink(3, 'employe@papeterie.test', '2026-12-17T14:00:00Z');
        $row = $this->model()->findByToken($token);
        $this->assertNotNull($row);
        $id = (int) $row['id'];

        $this->assertSame(0, $this->model()->consume($id, '2026-12-17T14:00:00Z'), 'expiré à la seconde exacte');
        $this->assertSame(1, $this->model()->consume($id, '2026-12-17T13:59:59Z'));
        $this->assertSame(0, $this->model()->consume($id, '2026-12-17T13:59:59Z'), 'un seul usage');
        $this->assertSame('2026-12-17T13:59:59Z', $this->usedAt($token));
    }

    public function testStateOfUsesTheSameStatesAsThePasswordReset(): void
    {
        $this->assertSame(EmailVerification::STATE_UNKNOWN, EmailVerification::stateOf(null, '2026-12-16T14:00:00Z'));
        $this->assertSame(EmailVerification::STATE_USABLE, EmailVerification::stateOf(['used_at' => null, 'expires_at' => '2026-12-17T14:00:00Z'], '2026-12-16T14:00:00Z'));
        $this->assertSame(EmailVerification::STATE_EXPIRED, EmailVerification::stateOf(['used_at' => null, 'expires_at' => '2026-12-17T14:00:00Z'], '2026-12-17T14:00:00Z'));
        $this->assertSame(EmailVerification::STATE_USED, EmailVerification::stateOf(['used_at' => '2026-12-16T15:00:00Z', 'expires_at' => '2026-12-17T14:00:00Z'], '2026-12-16T16:00:00Z'));
    }

    public function testInvalidateUnusedOfCancelsTheOtherLinksOfTheAccountOnly(): void
    {
        $mine1 = $this->addLink(3);
        $mine2 = $this->addLink(3);
        $other = $this->addLink(2, 'gestion@papeterie.test');

        $this->assertSame(2, $this->model()->invalidateUnusedOf(3, '2026-12-16T14:00:00Z'));

        $this->assertSame('2026-12-16T14:00:00Z', $this->usedAt($mine1));
        $this->assertSame('2026-12-16T14:00:00Z', $this->usedAt($mine2));
        $this->assertNull($this->usedAt($other));
    }

    // ------------------------------------------------------------------
    // Changement d'adresse : l'adresse en attente
    // ------------------------------------------------------------------

    public function testPendingAddressIsTheMostRecentOtherAddressStillUsable(): void
    {
        $this->addLink(3, 'employe@papeterie.test');
        $this->addLink(3, 'premiere@exemple.mg');
        $this->addLink(3, 'seconde@exemple.mg');

        $this->assertSame('seconde@exemple.mg', $this->model()->pendingAddress(3, 'employe@papeterie.test', '2026-12-16T14:00:00Z'));
    }

    public function testPendingAddressIgnoresTheAddressOfTheAccountItselfWhateverTheCase(): void
    {
        $this->addLink(3, 'employe@papeterie.test');

        $this->assertNull($this->model()->pendingAddress(3, 'employe@papeterie.test', '2026-12-16T14:00:00Z'));
        $this->assertNull($this->model()->pendingAddress(3, 'EMPLOYE@Papeterie.test', '2026-12-16T14:00:00Z'));
    }

    public function testPendingAddressIgnoresExpiredUsedAndOtherAccountsLinks(): void
    {
        $this->addLink(3, 'expiree@exemple.mg', '2026-12-16T14:00:00Z');
        $this->addLink(3, 'utilisee@exemple.mg');
        $this->addLink(2, 'autre@exemple.mg');
        $id = (int) $this->db->fetchField("SELECT id FROM email_verifications WHERE email = 'utilisee@exemple.mg'");
        $this->db->update('email_verifications', ['used_at' => '2026-12-16T13:00:00Z'], 'id = ?', [$id]);

        // Le lien expiré expire exactement à 14:00:00 : à cette seconde, il n'est plus « en attente ».
        $this->assertNull($this->model()->pendingAddress(3, 'employe@papeterie.test', '2026-12-16T14:00:00Z'));
    }

    public function testInvalidateUnusedForCancelsOnlyTheLinksOfThatAddress(): void
    {
        $this->addLink(3, 'employe@papeterie.test');
        $this->addLink(3, 'employe@papeterie.test');
        $this->addLink(3, 'nouvelle@exemple.mg');
        $this->addLink(2, 'employe@papeterie.test');

        $cancelled = $this->model()->invalidateUnusedFor(3, 'EMPLOYE@papeterie.test', '2026-12-16T14:00:00Z');

        $this->assertSame(2, $cancelled);
        $this->assertSame(2, (int) $this->db->fetchField('SELECT COUNT(*) FROM email_verifications WHERE used_at IS NULL'));
        $this->assertSame('nouvelle@exemple.mg', $this->model()->pendingAddress(3, 'employe@papeterie.test', '2026-12-16T14:00:00Z'));
    }
}
