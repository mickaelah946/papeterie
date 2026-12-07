<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Utils\Auth;
use App\Utils\Flash;
use PHPUnit\Framework\TestCase;
use Tests\Support\ArraySession;

class AuthTest extends TestCase
{
    public function testNobodyIsLoggedInByDefaultAndTheProfileIsVisitor(): void
    {
        $auth = new Auth(new ArraySession());

        $this->assertFalse($auth->check());
        $this->assertNull($auth->user());
        $this->assertSame('visiteur', $auth->role());
    }

    /**
     * @return array<string, array{string}>
     */
    public function roleProvider(): array
    {
        return [
            'utilisateur' => ['utilisateur'],
            'gestionnaire' => ['gestionnaire'],
            'administrateur' => ['administrateur'],
        ];
    }

    /**
     * @dataProvider roleProvider
     */
    public function testLoginKeepsIdNameAndRole(string $role): void
    {
        $auth = new Auth(new ArraySession());

        $auth->login(7, 'Marie', $role);

        $this->assertTrue($auth->check());
        $this->assertSame(['id' => 7, 'name' => 'Marie', 'role' => $role], $auth->user());
        $this->assertSame($role, $auth->role());
    }

    public function testLoginChangesTheSessionId(): void
    {
        $session = new ArraySession();

        (new Auth($session))->login(1, 'Marie', 'utilisateur');

        $this->assertSame(1, $session->regenerations);
    }

    public function testLogoutForgetsEverythingAndChangesTheSessionId(): void
    {
        $session = new ArraySession();
        $auth = new Auth($session);
        $auth->login(1, 'Marie', 'administrateur');
        $session->set('csrf_token', 'abc');

        $auth->logout();

        $this->assertFalse($auth->check());
        $this->assertSame('visiteur', $auth->role());
        $this->assertSame([], $session->getAll());
        $this->assertSame(2, $session->regenerations);
    }

    /**
     * @return array<string, array{mixed}>
     */
    public function corruptedSessionProvider(): array
    {
        return [
            'pas un tableau' => ['administrateur'],
            'champ manquant' => [['id' => 1, 'name' => 'X']],
            'id en texte' => [['id' => '1', 'name' => 'X', 'role' => 'utilisateur']],
            'role inconnu' => [['id' => 1, 'name' => 'X', 'role' => 'superadmin']],
            'role visiteur stocke' => [['id' => 1, 'name' => 'X', 'role' => 'visiteur']],
            'nom en tableau' => [['id' => 1, 'name' => ['x'], 'role' => 'utilisateur']],
        ];
    }

    /**
     * Une session altérée ou incomplète ne doit jamais donner de droits.
     *
     * @dataProvider corruptedSessionProvider
     *
     * @param mixed $stored
     */
    public function testInvalidSessionContentMeansVisitor($stored): void
    {
        $session = new ArraySession();
        $session->set('user', $stored);
        $auth = new Auth($session);

        $this->assertFalse($auth->check());
        $this->assertSame('visiteur', $auth->role());
    }

    public function testFlashIsReadOnlyOnce(): void
    {
        $flash = new Flash(new ArraySession());

        $this->assertNull($flash->take());

        $flash->set('Bravo');

        $this->assertSame('Bravo', $flash->take());
        $this->assertNull($flash->take());
    }
}
