<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Utils\Auth;
use App\Utils\CsrfGuard;
use App\Utils\EmailStatus;
use App\Utils\Flash;
use flight\database\SimplePdo;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\ArraySession;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

/**
 * Le bandeau « Vérifiez votre adresse e-mail » (app/views/layout.twig) : affiché seulement à une personne connectée dont
 * l'adresse n'est pas vérifiée, et pas sur les pages de la vérification elle-même. Vrai Twig, vraie base en mémoire.
 */
class EmailBannerViewTest extends TestCase
{
    private const BANNER = 'Vérifiez votre adresse e-mail';

    /** @var SimplePdo */
    private $db;

    /** @var ArraySession */
    private $session;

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
        $this->db->update('users', ['email_verified_at' => null], 'id = ?', [3]);

        $this->session = new ArraySession();
        $this->auth = new Auth($this->session);
    }

    /**
     * La page « Accès refusé » (qui utilise le menu et le bandeau du modèle de page), affichée avec les globales de l'application.
     */
    private function page(string $path, bool $withStatus = true): string
    {
        $twig = new Environment(new FilesystemLoader(dirname(__DIR__, 2) . '/app/views'), ['cache' => false]);
        $twig->addGlobal('csp_nonce', 'nonce');
        $twig->addGlobal('app_env', 'test');
        $twig->addGlobal('base_url', '/');
        $twig->addGlobal('current_path', $path);
        $twig->addGlobal('auth', $this->auth);
        $twig->addGlobal('flash', new Flash($this->session));
        $twig->addGlobal('csrf', new CsrfGuard($this->session));
        if ($withStatus) {
            $twig->addGlobal('email_status', new EmailStatus($this->auth, $this->db));
        }

        return $twig->render('errors/403.twig');
    }

    public function testAnUnverifiedAccountSeesTheBannerWithAResendButton(): void
    {
        $this->auth->login(3, 'Employe Test', 'utilisateur');

        $html = $this->page('/customers');

        $this->assertStringContainsString(self::BANNER, $html);
        $this->assertStringContainsString('ni créer ni modifier de commande', $html);
        $this->assertStringContainsString('action="/verify-email"', $html);
        $this->assertStringContainsString('Renvoyer le lien', $html);
        $this->assertStringContainsString('name="csrf_token" value="' . (new CsrfGuard($this->session))->token() . '"', $html);
    }

    public function testAVerifiedAccountDoesNotSeeTheBanner(): void
    {
        $this->auth->login(2, 'Gestionnaire Test', 'gestionnaire');

        $this->assertStringNotContainsString(self::BANNER, $this->page('/customers'));
    }

    public function testAVisitorDoesNotSeeTheBanner(): void
    {
        $this->assertStringNotContainsString(self::BANNER, $this->page('/products'));
    }

    public function testTheBannerIsNotShownOnThePagesOfTheVerificationItself(): void
    {
        $this->auth->login(3, 'Employe Test', 'utilisateur');

        $this->assertStringNotContainsString(self::BANNER, $this->page('/verify-email'));
        $this->assertStringNotContainsString(self::BANNER, $this->page('/verify-email/' . str_repeat('a', 64)));
        // Et ailleurs, il est bien là.
        $this->assertStringContainsString(self::BANNER, $this->page('/orders'));
    }

    public function testThePagesStillWorkWhenTheStatusIsNotAvailable(): void
    {
        // Pas de base de données : le global n'existe pas, le bandeau n'apparaît pas et la page s'affiche quand même.
        $this->auth->login(3, 'Employe Test', 'utilisateur');

        $html = $this->page('/customers', false);

        $this->assertStringNotContainsString(self::BANNER, $html);
        $this->assertStringContainsString('Accès refusé', $html);
    }
}
