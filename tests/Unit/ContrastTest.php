<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Contraste des couleurs de la feuille de style, calculé avec la formule WCAG 2.x (luminance relative).
 * Les couleurs sont lues dans les variables `:root` de `public/css/app.css` : si quelqu'un change une couleur,
 * le test recalcule et échoue si le texte devient trop pâle.
 *
 * Seuils : 4,5:1 pour du texte normal, 3:1 pour la bordure d'un champ (élément d'interface, WCAG 1.4.11).
 */
class ContrastTest extends TestCase
{
    /** @var array<string, string> */
    private static array $colors = [];

    public static function setUpBeforeClass(): void
    {
        $css = file_get_contents(dirname(__DIR__, 2) . '/public/css/app.css');
        self::assertIsString($css, 'public/css/app.css est introuvable');
        self::assertSame(1, preg_match('/:root\s*\{(.*?)\}/s', $css, $block), 'Bloc :root introuvable');
        preg_match_all('/--([a-z-]+)\s*:\s*(#[0-9A-Fa-f]{6})\s*;/', $block[1] ?? '', $found, PREG_SET_ORDER);
        foreach ($found as $match) {
            self::$colors[$match[1]] = $match[2];
        }
    }

    /**
     * @return array<string, array{string, string, float}>
     */
    public static function pairs(): array
    {
        return [
            'texte sur le fond' => ['text', 'bg', 4.5],
            'texte sur une carte' => ['text', 'panel', 4.5],
            'texte secondaire sur le fond' => ['muted', 'bg', 4.5],
            'texte secondaire sur une carte' => ['muted', 'panel', 4.5],
            'lien sur une carte' => ['accent', 'panel', 4.5],
            'lien sur le fond' => ['accent', 'bg', 4.5],
            'lien actif sur accent clair' => ['accent', 'accent-soft', 4.5],
            'bouton principal (texte blanc)' => ['panel', 'accent', 4.5],
            'bouton principal au survol' => ['panel', 'accent-dark', 4.5],
            'bouton danger (texte blanc)' => ['panel', 'danger', 4.5],
            'bouton danger en contour' => ['danger', 'panel', 4.5],
            'message de succès' => ['ok-text', 'ok-bg', 4.5],
            'message d\'erreur' => ['err-text', 'err-bg', 4.5],
            'avertissement' => ['warn-text', 'warn-bg', 4.5],
            'bordure d\'un champ' => ['field-border', 'panel', 3.0],
        ];
    }

    /**
     * @dataProvider pairs
     */
    public function testContrastReachesTheThreshold(string $foreground, string $background, float $minimum): void
    {
        $this->assertArrayHasKey($foreground, self::$colors, "Variable --$foreground introuvable");
        $this->assertArrayHasKey($background, self::$colors, "Variable --$background introuvable");

        $ratio = self::ratio(self::$colors[$foreground], self::$colors[$background]);

        $this->assertGreaterThanOrEqual(
            $minimum,
            $ratio,
            sprintf('%s sur %s : %.2f:1, minimum %.1f:1', self::$colors[$foreground], self::$colors[$background], $ratio, $minimum)
        );
    }

    public static function ratio(string $hexA, string $hexB): float
    {
        $a = self::luminance($hexA);
        $b = self::luminance($hexB);

        return (max($a, $b) + 0.05) / (min($a, $b) + 0.05);
    }

    private static function luminance(string $hex): float
    {
        $hex = ltrim($hex, '#');
        $channels = [];
        foreach ([0, 2, 4] as $start) {
            $value = hexdec(substr($hex, $start, 2)) / 255;
            $channels[] = $value <= 0.03928 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
        }

        return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
    }
}
