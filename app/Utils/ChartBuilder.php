<?php

declare(strict_types=1);

namespace App\Utils;

/**
 * Calcule la géométrie des deux graphiques du tableau de bord (barres horizontales et courbe).
 * Le gabarit Twig n'a plus qu'à écrire les chiffres obtenus dans un SVG : aucun calcul dans la vue.
 *
 * Conventions (voir docs/maquettes/tableau-de-bord.html) : une seule couleur, barres de 16 px à bout arrondi (4 px),
 * trait de 2 px, quadrillage fin, valeurs écrites seulement aux points importants.
 */
final class ChartBuilder
{
    // Barres : zone de tracé de x = 140 à x = 520, une rangée tous les 40 px.
    private const BAR_X0 = 140.0;
    private const BAR_WIDTH = 380.0;
    private const BAR_ROW = 40.0;
    private const BAR_THICKNESS = 16.0;
    private const BAR_TOP = 8.0;

    // Courbe : zone de tracé de x = 56 à x = 612 et de y = 20 (haut) à y = 224 (bas).
    private const LINE_X0 = 56.0;
    private const LINE_X1 = 612.0;
    private const LINE_Y_TOP = 20.0;
    private const LINE_Y_BOTTOM = 224.0;

    /**
     * Échelle « ronde » : le plus grand multiple d'un pas simple (1, 2 ou 5 × 10^n) qui couvre la valeur maximale,
     * avec environ 5 graduations. Exemples : 26 donne 30 (pas 10), 44 000 donne 50 000 (pas 10 000).
     *
     * @return array{max: int, step: int}
     */
    public static function niceScale(int $maxValue): array
    {
        if ($maxValue <= 0) {
            return ['max' => 5, 'step' => 1];
        }

        $raw = $maxValue / 5;
        $magnitude = 10 ** floor(log10($raw));
        $step = $magnitude;
        foreach ([1, 2, 5, 10] as $factor) {
            $step = $factor * $magnitude;
            if ($step >= $raw) {
                break;
            }
        }
        $step = max(1, (int) round($step));

        return ['max' => (int) (ceil($maxValue / $step) * $step), 'step' => $step];
    }

    /**
     * Graduation de l'axe : complète sous 10 000 (0, 5 000), abrégée au-delà (10K, 12,5K).
     */
    public static function tickLabel(int $value): string
    {
        if ($value < 10000) {
            return (string) $value;
        }

        $thousands = $value / 1000;

        return ($thousands == (int) $thousands ? (string) (int) $thousands : str_replace('.', ',', (string) $thousands)) . 'K';
    }

    /**
     * Barres horizontales classées (la première valeur en haut).
     *
     * @param list<array{label: string, value: int}> $items
     *
     * @return array{
     *     width: int, height: float, grid: string, tick_y: float,
     *     rows: list<array{label: string, value: int, path: string, name_y: string, value_x: string, value_y: string}>,
     *     ticks: list<array{label: string, x: string}>,
     *     description: string
     * }
     */
    public static function bars(array $items): array
    {
        $max = 0;
        foreach ($items as $item) {
            $max = max($max, $item['value']);
        }
        $scale = self::niceScale($max);

        $count = count($items);
        $bottom = self::BAR_TOP + $count * self::BAR_ROW - 2;
        $xOf = static function (int $value) use ($scale): float {
            return self::BAR_X0 + $value / $scale['max'] * self::BAR_WIDTH;
        };

        $rows = [];
        $parts = [];
        foreach ($items as $i => $item) {
            $center = 24.0 + $i * self::BAR_ROW;
            $top = $center - self::BAR_THICKNESS / 2;
            $end = $xOf($item['value']);
            if ($item['value'] > 0 && $end - self::BAR_X0 < 8) {
                $end = self::BAR_X0 + 8; // une valeur petite reste visible
            }

            $path = '';
            if ($item['value'] > 0) {
                // Bout arrondi (4 px) du côté de la valeur, bord droit contre l'axe.
                $path = 'M' . self::n(self::BAR_X0) . ' ' . self::n($top)
                    . 'H' . self::n($end - 4)
                    . 'A4 4 0 0 1 ' . self::n($end) . ' ' . self::n($top + 4)
                    . 'V' . self::n($top + 12)
                    . 'A4 4 0 0 1 ' . self::n($end - 4) . ' ' . self::n($top + 16)
                    . 'H' . self::n(self::BAR_X0) . 'Z';
            }

            $rows[] = [
                'label' => $item['label'],
                'value' => $item['value'],
                'path' => $path,
                'name_y' => self::n($center + 5),
                'value_x' => self::n($end + 8),
                'value_y' => self::n($center + 5),
            ];
            $parts[] = $item['label'] . ' ' . $item['value'];
        }

        $ticks = [];
        $grid = '';
        for ($v = 0; $v <= $scale['max']; $v += $scale['step']) {
            $x = $xOf($v);
            $ticks[] = ['label' => self::tickLabel($v), 'x' => self::n($x)];
            $grid .= 'M' . self::n($x) . ' ' . self::n(self::BAR_TOP) . 'V' . self::n($bottom);
        }

        return [
            'width' => 560,
            'height' => $bottom + 30,
            'grid' => $grid,
            'tick_y' => $bottom + 20,
            'rows' => $rows,
            'ticks' => $ticks,
            'description' => implode(', ', $parts),
        ];
    }

    /**
     * Courbe d'une valeur par jour. La plus haute valeur est signalée par une infobulle fixe ; le dernier point par son chiffre.
     *
     * @param list<array{label: string, title: string, value: int, detail: string}> $points
     *        label : texte sous l'axe (« 03/12 ») ; title : date complète de l'infobulle (« 03/12/2026 ») ;
     *        detail : ligne d'explication de l'infobulle (« 1 commande »)
     *
     * @return array{
     *     width: int, height: int, baseline: string, grid: string, line: string, area: string,
     *     y_ticks: list<array{label: string, y: string}>,
     *     x_labels: list<array{label: string, x: string}>,
     *     peak: array{x: string, y: string, value: int, title: string, detail: string, box_x: string, box_y: string, text_x: string},
     *     last: array{x: string, y: string, value: int, label_x: string, label_y: string, show_label: bool},
     *     description: string
     * }
     */
    public static function line(array $points): array
    {
        $count = count($points);
        $max = 0;
        foreach ($points as $point) {
            $max = max($max, $point['value']);
        }
        $scale = self::niceScale($max);

        $height = self::LINE_Y_BOTTOM - self::LINE_Y_TOP;
        $xOf = static function (int $i) use ($count): float {
            return $count > 1
                ? self::LINE_X0 + $i * (self::LINE_X1 - self::LINE_X0) / ($count - 1)
                : (self::LINE_X0 + self::LINE_X1) / 2;
        };
        $yOf = static function (int $value) use ($scale, $height): float {
            return self::LINE_Y_BOTTOM - $height * $value / $scale['max'];
        };

        $coords = [];
        $peakIndex = 0;
        foreach ($points as $i => $point) {
            $coords[] = [$xOf($i), $yOf($point['value'])];
            if ($point['value'] > $points[$peakIndex]['value']) {
                $peakIndex = $i;
            }
        }

        $line = '';
        foreach ($coords as $i => $c) {
            $line .= ($i === 0 ? 'M' : 'L') . self::n($c[0]) . ' ' . self::n($c[1]);
        }
        $first = $coords[0];
        $last = $coords[$count - 1];
        $area = $line . 'L' . self::n($last[0]) . ' ' . self::n(self::LINE_Y_BOTTOM) . 'L' . self::n($first[0]) . ' ' . self::n(self::LINE_Y_BOTTOM) . 'Z';

        $yTicks = [];
        $grid = '';
        for ($v = 0; $v <= $scale['max']; $v += $scale['step']) {
            $y = $yOf($v);
            $yTicks[] = ['label' => self::tickLabel($v), 'y' => self::n($y + 4)];
            if ($v > 0) {
                $grid .= 'M' . self::n(self::LINE_X0) . ' ' . self::n($y) . 'H' . self::n(self::LINE_X1);
            }
        }

        // Au plus une dizaine d'étiquettes sous l'axe.
        $every = max(1, (int) ceil($count / 10));
        $xLabels = [];
        foreach ($points as $i => $point) {
            if ($i % $every === 0 || $i === $count - 1) {
                $xLabels[] = ['label' => $point['label'], 'x' => self::n($coords[$i][0])];
            }
        }

        $peak = $coords[$peakIndex];
        $boxWidth = 130.0;
        $boxX = $peak[0] + 30.67;
        if ($boxX + $boxWidth > 628) {
            $boxX = $peak[0] - 30.67 - $boxWidth; // pas la place à droite : l'infobulle passe à gauche
        }

        $parts = [];
        foreach ($points as $point) {
            $parts[] = $point['label'] . ' : ' . $point['value'];
        }

        return [
            'width' => 640,
            'height' => 262,
            'baseline' => 'M' . self::n(self::LINE_X0) . ' ' . self::n(self::LINE_Y_BOTTOM) . 'H' . self::n(self::LINE_X1),
            'grid' => $grid,
            'line' => $line,
            'area' => $area,
            'y_ticks' => $yTicks,
            'x_labels' => $xLabels,
            'peak' => [
                'x' => self::n($peak[0]),
                'y' => self::n($peak[1]),
                'value' => $points[$peakIndex]['value'],
                'title' => $points[$peakIndex]['title'],
                'detail' => $points[$peakIndex]['detail'],
                'box_x' => self::n($boxX),
                'box_y' => self::n(self::LINE_Y_TOP),
                'text_x' => self::n($boxX + 12),
            ],
            'last' => [
                'x' => self::n($last[0]),
                'y' => self::n($last[1]),
                'value' => $points[$count - 1]['value'],
                'label_x' => self::n($last[0] - 12),
                'label_y' => self::n($last[1] - 13),
                'show_label' => $peakIndex !== $count - 1,
            ],
            'description' => implode(', ', $parts),
        ];
    }

    /**
     * Nombre pour un attribut SVG : deux décimales au plus, sans zéros inutiles (« 60.8 », « 148.67 », « 56 »).
     */
    private static function n(float $value): string
    {
        $text = rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');

        return $text === '' || $text === '-0' ? '0' : $text;
    }
}
