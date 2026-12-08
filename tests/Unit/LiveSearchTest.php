<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * La recherche avec délai de déclenchement repose sur deux fichiers qui doivent rester d'accord :
 * les pages (le formulaire et le champ portent des attributs `data-live-…`) et `public/js/app.js` (qui les cherche).
 *
 * Ces tests ne lancent pas de navigateur : ils vérifient que les attributs sont toujours là, que le formulaire
 * marche encore sans JavaScript (méthode GET, bouton d'envoi) et que le texte qui prévient la personne est présent.
 */
class LiveSearchTest extends TestCase
{
    private function read(string $relativePath): string
    {
        $content = file_get_contents(dirname(__DIR__, 2) . '/' . $relativePath);
        $this->assertIsString($content, $relativePath . ' est introuvable');

        return $content;
    }

    /**
     * @return array<string, array{string}>
     */
    public static function searchViews(): array
    {
        return [
            'clients' => ['app/views/customers/index.twig'],
            'commandes' => ['app/views/orders/index.twig'],
        ];
    }

    /**
     * @dataProvider searchViews
     */
    public function testSearchFormIsMarkedForLiveSearch(string $view): void
    {
        $twig = $this->read($view);

        $this->assertMatchesRegularExpression('/<form[^>]*\bdata-live-search\b[^>]*>/', $twig, 'Le formulaire de recherche doit porter data-live-search');
        $this->assertMatchesRegularExpression('/<input[^>]*\bdata-live-input\b[^>]*\bname="q"/', $twig, 'Le champ q doit porter data-live-input');
    }

    /**
     * @dataProvider searchViews
     */
    public function testSearchFormStillWorksWithoutJavaScript(string $view): void
    {
        $twig = $this->read($view);

        $this->assertMatchesRegularExpression('/<form[^>]*method="get"[^>]*\bdata-live-search\b/', $twig, 'Une recherche directe doit rester un formulaire GET (adresse partageable)');
        $this->assertStringContainsString('<button type="submit"', $twig, 'Le bouton d\'envoi doit rester, pour ceux qui n\'ont pas JavaScript');
    }

    /**
     * La page se recharge toute seule : on le dit avant que la personne tape (accessibilité).
     *
     * @dataProvider searchViews
     */
    public function testSearchFieldWarnsThatTheListUpdatesWhileTyping(string $view): void
    {
        $this->assertStringContainsString('(se met à jour en tapant)', $this->read($view));
    }

    public function testScriptLooksForTheSameAttributesAsThePages(): void
    {
        $script = $this->read('public/js/app.js');

        $this->assertStringContainsString('form[data-live-search]', $script);
        $this->assertStringContainsString('[data-live-input]', $script);
    }

    public function testDelayIsNeitherTooShortNorTooLong(): void
    {
        $script = $this->read('public/js/app.js');

        if (preg_match('/var DELAI_RECHERCHE = (\d+);/', $script, $found) !== 1) {
            $this->fail('DELAI_RECHERCHE est introuvable dans public/js/app.js');
        }
        $delay = (int) $found[1];

        // Moins de 200 ms : une requête presque à chaque touche. Plus d'une seconde : la page semble ne rien faire.
        $this->assertGreaterThanOrEqual(200, $delay);
        $this->assertLessThanOrEqual(1000, $delay);
    }
}
