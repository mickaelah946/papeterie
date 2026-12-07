<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Utils\ChartBuilder;
use PHPUnit\Framework\TestCase;

class ChartBuilderTest extends TestCase
{
    /**
     * @return array<string, array{int, int, int}>
     */
    public function scaleProvider(): array
    {
        // valeur maximale, maximum de l'axe, pas
        return [
            'zero' => [0, 5, 1],
            'tres petit' => [3, 3, 1],
            'cinq' => [5, 5, 1],
            'vingt-six' => [26, 30, 10],
            'cent' => [100, 100, 20],
            'quarante-quatre mille' => [44000, 50000, 10000],
            'cent trente et un mille' => [131000, 150000, 50000],
        ];
    }

    /**
     * @dataProvider scaleProvider
     */
    public function testNiceScaleCoversTheMaximumWithRoundSteps(int $value, int $max, int $step): void
    {
        $scale = ChartBuilder::niceScale($value);

        $this->assertSame(['max' => $max, 'step' => $step], $scale);
        $this->assertGreaterThanOrEqual($value, $scale['max']);
        $this->assertSame(0, $scale['max'] % $scale['step']);
    }

    /**
     * @return array<string, array{int, string}>
     */
    public function tickProvider(): array
    {
        return [
            'zero' => [0, '0'],
            'sous dix mille' => [5000, '5000'],
            'dix mille' => [10000, '10K'],
            'quarante mille' => [40000, '40K'],
            'demi' => [12500, '12,5K'],
        ];
    }

    /**
     * @dataProvider tickProvider
     */
    public function testTickLabels(int $value, string $label): void
    {
        $this->assertSame($label, ChartBuilder::tickLabel($value));
    }

    public function testBarsGeometry(): void
    {
        $bars = ChartBuilder::bars([
            ['label' => 'Stylo bleu', 'value' => 26],
            ['label' => 'Cahier 96 pages', 'value' => 25],
            ['label' => 'Cahier 200 pages', 'value' => 10],
            ['label' => 'Stylo noir', 'value' => 10],
            ['label' => 'Crayon HB', 'value' => 5],
        ]);

        $this->assertSame(560, $bars['width']);
        $this->assertSame(236.0, $bars['height']);
        $this->assertSame('226', (string) $bars['tick_y']);
        $this->assertCount(5, $bars['rows']);

        // Échelle de 0 à 30, pas de 10 : quatre graduations.
        $this->assertSame(['0', '10', '20', '30'], array_column($bars['ticks'], 'label'));
        $this->assertSame(['140', '266.67', '393.33', '520'], array_column($bars['ticks'], 'x'));

        // La plus grande barre se termine à 140 + 26/30 × 380 = 469,33 et son bout est arrondi.
        $this->assertSame('M140 16H465.33A4 4 0 0 1 469.33 20V28A4 4 0 0 1 465.33 32H140Z', $bars['rows'][0]['path']);
        $this->assertSame('477.33', $bars['rows'][0]['value_x']);
        $this->assertSame('Stylo bleu 26, Cahier 96 pages 25, Cahier 200 pages 10, Stylo noir 10, Crayon HB 5', $bars['description']);
    }

    public function testBarsWithAZeroValueDrawNoBarButKeepTheRow(): void
    {
        $bars = ChartBuilder::bars([
            ['label' => 'A', 'value' => 4],
            ['label' => 'B', 'value' => 0],
        ]);

        $this->assertNotSame('', $bars['rows'][0]['path']);
        $this->assertSame('', $bars['rows'][1]['path']);
        $this->assertSame('B', $bars['rows'][1]['label']);
    }

    public function testVerySmallBarStaysVisible(): void
    {
        $bars = ChartBuilder::bars([
            ['label' => 'Grand', 'value' => 1000],
            ['label' => 'Petit', 'value' => 1],
        ]);

        // 1 sur 1000 ferait moins d'un pixel : la barre garde au moins 8 px.
        $this->assertStringContainsString('H144A4 4 0 0 1 148', $bars['rows'][1]['path']);
    }

    /**
     * @return list<array{label: string, title: string, value: int, detail: string}>
     */
    private function week(): array
    {
        $values = [0, 40000, 44000, 0, 39500, 0, 7500];
        $points = [];
        foreach ($values as $i => $value) {
            $day = str_pad((string) ($i + 1), 2, '0', STR_PAD_LEFT);
            $points[] = ['label' => $day . '/12', 'title' => $day . '/12/2026', 'value' => $value, 'detail' => $value > 0 ? '1 commande' : 'Aucune commande'];
        }

        return $points;
    }

    public function testLineGeometryMatchesTheMockup(): void
    {
        $line = ChartBuilder::line($this->week());

        $this->assertSame(640, $line['width']);
        $this->assertSame(262, $line['height']);
        $this->assertSame(
            'M56 224L148.67 60.8L241.33 44.48L334 224L426.67 62.84L519.33 224L612 193.4',
            $line['line']
        );
        $this->assertSame($line['line'] . 'L612 224L56 224Z', $line['area']);
        $this->assertSame('M56 224H612', $line['baseline']);
        $this->assertSame(['0', '10K', '20K', '30K', '40K', '50K'], array_column($line['y_ticks'], 'label'));
        $this->assertSame(['01/12', '02/12', '03/12', '04/12', '05/12', '06/12', '07/12'], array_column($line['x_labels'], 'label'));
    }

    public function testLinePeakAndLastPoint(): void
    {
        $line = ChartBuilder::line($this->week());

        // Le meilleur jour (03/12, 44 000) porte l'infobulle, placée à droite du point.
        $this->assertSame('241.33', $line['peak']['x']);
        $this->assertSame('44.48', $line['peak']['y']);
        $this->assertSame(44000, $line['peak']['value']);
        $this->assertSame('03/12/2026', $line['peak']['title']);
        $this->assertSame('272', $line['peak']['box_x']);

        // Le dernier jour (7 500) est écrit près de son point.
        $this->assertSame('612', $line['last']['x']);
        $this->assertSame(7500, $line['last']['value']);
        $this->assertTrue($line['last']['show_label']);
    }

    public function testTooltipMovesToTheLeftWhenThePeakIsAtTheRightEdge(): void
    {
        $line = ChartBuilder::line([
            ['label' => '01/12', 'title' => '01/12/2026', 'value' => 1, 'detail' => 'a'],
            ['label' => '02/12', 'title' => '02/12/2026', 'value' => 9, 'detail' => 'b'],
        ]);

        $this->assertLessThan((float) $line['peak']['x'], (float) $line['peak']['box_x']);
        $this->assertFalse($line['last']['show_label'], 'le dernier point est déjà le meilleur : pas de second chiffre');
    }

    public function testLineWithManyDaysShowsAtMostAboutTenLabels(): void
    {
        $points = [];
        for ($i = 0; $i < 60; $i++) {
            $points[] = ['label' => 'j' . $i, 'title' => 'jour ' . $i, 'value' => $i, 'detail' => ''];
        }

        $line = ChartBuilder::line($points);

        $this->assertLessThanOrEqual(11, count($line['x_labels']));
        $this->assertSame('j59', $line['x_labels'][count($line['x_labels']) - 1]['label'], 'le dernier jour est toujours indiqué');
    }

    public function testLineWithASingleDayIsCentered(): void
    {
        $line = ChartBuilder::line([['label' => '07/12', 'title' => '07/12/2026', 'value' => 5, 'detail' => '1 commande']]);

        $this->assertSame('334', $line['peak']['x']);
        $this->assertSame('M334 20', substr($line['line'], 0, 7));
    }
}
