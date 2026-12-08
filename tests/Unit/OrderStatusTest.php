<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Utils\OrderStatus;
use PHPUnit\Framework\TestCase;

class OrderStatusTest extends TestCase
{
    public function testAllStatusesFollowTheLifeOfAnOrder(): void
    {
        $this->assertSame(['brouillon', 'validee', 'livree', 'annulee'], OrderStatus::all());
    }

    /**
     * @return array<string, array{mixed, string}>
     */
    public function labelProvider(): array
    {
        return [
            'brouillon' => ['brouillon', 'Brouillon'],
            'validée' => ['validee', 'Validée'],
            'livrée' => ['livree', 'Livrée'],
            'annulée' => ['annulee', 'Annulée'],
            'ancien nom' => ['en_cours', ''],
            'inconnu' => ['autre', ''],
            'vide' => ['', ''],
            'null' => [null, ''],
            'nombre' => [3, ''],
        ];
    }

    /**
     * @dataProvider labelProvider
     *
     * @param mixed $status
     */
    public function testLabel($status, string $expected): void
    {
        $this->assertSame($expected, OrderStatus::label($status));
        $this->assertSame($expected !== '', OrderStatus::isKnown($status));
    }

    /**
     * @return array<string, array{mixed, bool}>
     */
    public function editableProvider(): array
    {
        return [
            'brouillon' => ['brouillon', true],
            'validée' => ['validee', false],
            'livrée' => ['livree', false],
            'annulée' => ['annulee', false],
            'inconnu' => ['autre', false],
            'null' => [null, false],
        ];
    }

    /**
     * @dataProvider editableProvider
     *
     * @param mixed $status
     */
    public function testOnlyADraftIsEditable($status, bool $expected): void
    {
        $this->assertSame($expected, OrderStatus::isEditable($status));
    }

    /**
     * @return array<string, array{mixed, list<string>}>
     */
    public function nextProvider(): array
    {
        return [
            'brouillon' => ['brouillon', ['validee', 'annulee']],
            'validée' => ['validee', ['livree', 'annulee']],
            'livrée' => ['livree', []],
            'annulée' => ['annulee', []],
            'inconnu' => ['autre', []],
            'null' => [null, []],
        ];
    }

    /**
     * @dataProvider nextProvider
     *
     * @param mixed        $from
     * @param list<string> $expected
     */
    public function testNextStatuses($from, array $expected): void
    {
        $this->assertSame($expected, OrderStatus::next($from));
    }

    public function testEveryAllowedChangeIsAcceptedAndNothingElse(): void
    {
        foreach (OrderStatus::all() as $from) {
            foreach (OrderStatus::all() as $to) {
                $this->assertSame(
                    in_array($to, OrderStatus::next($from), true),
                    OrderStatus::canChange($from, $to),
                    $from . ' vers ' . $to
                );
            }
        }
    }

    /**
     * @return array<string, array{mixed, mixed, bool}>
     */
    public function changeProvider(): array
    {
        return [
            'valider' => ['brouillon', 'validee', true],
            'livrer' => ['validee', 'livree', true],
            'annuler un brouillon' => ['brouillon', 'annulee', true],
            'annuler une commande validée' => ['validee', 'annulee', true],
            'sauter la validation' => ['brouillon', 'livree', false],
            'revenir en arrière' => ['validee', 'brouillon', false],
            'annuler une commande livrée' => ['livree', 'annulee', false],
            'rouvrir une commande annulée' => ['annulee', 'brouillon', false],
            'même statut' => ['brouillon', 'brouillon', false],
            'statut de départ inconnu' => ['autre', 'validee', false],
            'statut d\'arrivée inconnu' => ['brouillon', 'autre', false],
            'ancien nom' => ['brouillon', 'en_cours', false],
            'null' => ['brouillon', null, false],
        ];
    }

    /**
     * @dataProvider changeProvider
     *
     * @param mixed $from
     * @param mixed $to
     */
    public function testCanChange($from, $to, bool $expected): void
    {
        $this->assertSame($expected, OrderStatus::canChange($from, $to));
    }

    public function testActionLabels(): void
    {
        $this->assertSame('Valider la commande', OrderStatus::actionLabel('validee'));
        $this->assertSame('Marquer comme livrée', OrderStatus::actionLabel('livree'));
        $this->assertSame('Annuler la commande', OrderStatus::actionLabel('annulee'));
        $this->assertSame('', OrderStatus::actionLabel('brouillon'));
        $this->assertSame('', OrderStatus::actionLabel(null));
    }

    public function testEveryReachableStatusHasAButton(): void
    {
        foreach (OrderStatus::all() as $from) {
            foreach (OrderStatus::next($from) as $to) {
                $this->assertNotSame('', OrderStatus::actionLabel($to), $from . ' vers ' . $to);
            }
        }
    }
}
