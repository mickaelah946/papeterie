<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Utils\OrderStatus;
use PHPUnit\Framework\TestCase;

class OrderStatusTest extends TestCase
{
    public function testThereAreExactlyThreeStatuses(): void
    {
        $this->assertSame(['en_cours', 'livree', 'annulee'], OrderStatus::all());
        $this->assertCount(3, OrderStatus::all());
    }

    /**
     * @return array<string, array{mixed, string}>
     */
    public function labelProvider(): array
    {
        return [
            'en cours' => ['en_cours', 'En cours'],
            'livrée' => ['livree', 'Livrée'],
            'annulée' => ['annulee', 'Annulée'],
            'brouillon supprimé' => ['brouillon', ''],
            'validée supprimée' => ['validee', ''],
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
            'en cours' => ['en_cours', true],
            'livrée' => ['livree', false],
            'annulée' => ['annulee', false],
            'brouillon supprimé' => ['brouillon', false],
            'inconnu' => ['autre', false],
            'null' => [null, false],
        ];
    }

    /**
     * @dataProvider editableProvider
     *
     * @param mixed $status
     */
    public function testOnlyAnOrderInProgressIsEditable($status, bool $expected): void
    {
        $this->assertSame($expected, OrderStatus::isEditable($status));
    }

    /**
     * @return array<string, array{mixed, list<string>}>
     */
    public function nextProvider(): array
    {
        return [
            'en cours' => ['en_cours', ['livree', 'annulee']],
            'livrée' => ['livree', []],
            'annulée' => ['annulee', []],
            'brouillon supprimé' => ['brouillon', []],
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
            'livrer' => ['en_cours', 'livree', true],
            'annuler une commande en cours' => ['en_cours', 'annulee', true],
            'annuler une commande livrée' => ['livree', 'annulee', false],
            'rouvrir une commande livrée' => ['livree', 'en_cours', false],
            'rouvrir une commande annulée' => ['annulee', 'en_cours', false],
            'livrer une commande annulée' => ['annulee', 'livree', false],
            'même statut' => ['en_cours', 'en_cours', false],
            'statut de départ inconnu' => ['autre', 'livree', false],
            'statut d\'arrivée inconnu' => ['en_cours', 'autre', false],
            'ancien statut brouillon' => ['en_cours', 'brouillon', false],
            'ancien statut validée' => ['en_cours', 'validee', false],
            'null' => ['en_cours', null, false],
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
        $this->assertSame('Marquer comme livrée', OrderStatus::actionLabel('livree'));
        $this->assertSame('Annuler la commande', OrderStatus::actionLabel('annulee'));
        $this->assertSame('', OrderStatus::actionLabel('en_cours'));
        $this->assertSame('', OrderStatus::actionLabel('validee'));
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

    /**
     * La règle de la base (CHECK de schema.sql) et celle du code doivent proposer les mêmes trois statuts.
     */
    public function testTheDatabaseConstraintAllowsTheSameStatuses(): void
    {
        $schema = file_get_contents(dirname(__DIR__, 2) . '/database/schema.sql');
        $this->assertIsString($schema);

        if (preg_match("/status\\s+TEXT NOT NULL DEFAULT '([a-z_]+)'\\s+CHECK \\(status IN \\(([^)]*)\\)\\)/", $schema, $found) !== 1) {
            $this->fail('La règle CHECK du statut est introuvable dans schema.sql');
        }
        /** @var array<int, string> $match */
        $match = $found;
        $allowed = array_map(static function (string $value): string {
            return trim($value, " '");
        }, explode(',', $match[2]));

        $this->assertSame(OrderStatus::all(), $allowed);
        $this->assertSame(OrderStatus::IN_PROGRESS, $match[1], 'une nouvelle commande est « en cours » par défaut');
    }
}
