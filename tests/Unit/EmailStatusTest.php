<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Utils\Auth;
use App\Utils\EmailStatus;
use flight\database\SimplePdo;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\ArraySession;

/**
 * « L'adresse e-mail de la personne connectée est-elle vérifiée ? » : vraie base SQLite en mémoire (schema.sql + seed.sql).
 * La réponse est relue dans la base à chaque question.
 */
class EmailStatusTest extends TestCase
{
    /** @var SimplePdo */
    private $db;

    /** @var Auth */
    private $auth;

    protected function setUp(): void
    {
        $this->db = new SimplePdo('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        foreach (['database/schema.sql', 'database/seed.sql'] as $file) {
            $sql = file_get_contents(dirname(__DIR__, 2) . '/' . $file);
            $this->assertIsString($sql);
            $this->db->exec($sql);
        }
        $this->auth = new Auth(new ArraySession());
    }

    private function status(): EmailStatus
    {
        return new EmailStatus($this->auth, $this->db);
    }

    public function testAVisitorHasNothingToVerify(): void
    {
        $this->assertFalse($this->status()->isVerified());
        $this->assertFalse($this->status()->isPending(), 'pas de bandeau pour un visiteur');
    }

    public function testAVerifiedAccountIsVerifiedAndHasNoBanner(): void
    {
        $this->auth->login(2, 'Gestionnaire Test', 'gestionnaire');

        $this->assertTrue($this->status()->isVerified());
        $this->assertFalse($this->status()->isPending());
    }

    public function testAnUnverifiedAccountIsPending(): void
    {
        $this->db->update('users', ['email_verified_at' => null], 'id = ?', [3]);
        $this->auth->login(3, 'Employe Test', 'utilisateur');

        $this->assertFalse($this->status()->isVerified());
        $this->assertTrue($this->status()->isPending());
    }

    public function testTheAnswerFollowsTheDatabaseAtEveryQuestion(): void
    {
        $this->db->update('users', ['email_verified_at' => null], 'id = ?', [3]);
        $this->auth->login(3, 'Employe Test', 'utilisateur');
        $status = $this->status();
        $this->assertFalse($status->isVerified());

        // Le lien est confirmé : la réponse change tout de suite, sans nouvelle connexion.
        $this->db->update('users', ['email_verified_at' => '2026-12-16T14:00:00Z'], 'id = ?', [3]);
        $this->assertTrue($status->isVerified());

        // Et l'inverse : un compte dont la vérification est retirée est bloqué dès la requête suivante.
        $this->db->update('users', ['email_verified_at' => null], 'id = ?', [3]);
        $this->assertFalse($status->isVerified());
    }

    public function testAnAccountThatNoLongerExistsIsNotVerified(): void
    {
        $this->auth->login(99, 'Fantôme', 'administrateur');

        $this->assertFalse($this->status()->isVerified(), 'compte inconnu : on bloque');
    }

    public function testTheRoleOfTheSessionDoesNotMakeAnAccountVerified(): void
    {
        $this->db->update('users', ['email_verified_at' => null], 'id = ?', [1]);
        $this->auth->login(1, 'Admin Test', 'administrateur');

        $this->assertFalse($this->status()->isVerified(), 'même un administrateur doit vérifier son adresse');
    }
}
