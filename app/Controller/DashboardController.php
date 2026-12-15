<?php

declare(strict_types=1);

namespace App\Controller;

use App\Utils\ChartBuilder;
use App\Utils\Format;
use App\Utils\OrderStatus;
use DateTimeImmutable;
use DateTimeZone;
use flight\database\SimplePdo;
use flight\Engine;

/**
 * Tableau de bord (gestionnaire et administrateur) : chiffre d'affaires, commandes, clients, produits les plus vendus.
 *
 * Tous les chiffres sont calculés par des requêtes SQL (SUM, COUNT, GROUP BY) sur la période choisie.
 * Une commande annulée n'entre ni dans le chiffre d'affaires ni dans les ventes, mais elle compte dans le nombre de commandes.
 *
 * Deux tuiles ne suivent pas la période : « Commandes du jour » (créées aujourd'hui) et « Commandes en attente »
 * (statut « En cours », toutes dates), car ce sont les chiffres du moment.
 */
class DashboardController
{
    /** Période la plus longue acceptée (en jours), pour que la courbe reste lisible. */
    private const MAX_DAYS = 366;

    /** Nombre de produits dans le classement. */
    private const TOP_PRODUCTS = 5;

    /** @var Engine */
    private $app;

    /** @var SimplePdo */
    private $db;

    public function __construct(Engine $app, SimplePdo $db)
    {
        $this->app = $app;
        $this->db = $db;
    }

    public function index(): void
    {
        $today = $this->today();
        $query = $this->app->request()->query->getData();
        [$from, $to, $error] = $this->period($query, $today);

        // Période invalide : les chiffres montrent la période par défaut, mais les champs du formulaire
        // gardent ce qui a été saisi, pour qu'on voie quoi corriger (le message d'erreur s'affiche juste dessous).
        $inputFrom = $error !== null ? $this->rawDate($query['from'] ?? null) : $from;
        $inputTo = $error !== null ? $this->rawDate($query['to'] ?? null) : $to;

        // Bornes de la période sur le texte ISO 8601 des dates (« 2026-12-07T09:15:00Z »).
        $start = $from . 'T00:00:00Z';
        $end = $to . 'T23:59:59Z';

        $statuses = array_fill_keys(OrderStatus::all(), 0);
        $ordersTotal = 0;
        foreach ($this->db->fetchAll(
            'SELECT status, COUNT(*) AS n FROM orders WHERE created_at BETWEEN ? AND ? GROUP BY status',
            [$start, $end]
        ) as $row) {
            $status = (string) $row['status'];
            if (isset($statuses[$status])) {
                $statuses[$status] = (int) $row['n'];
            }
            $ordersTotal += (int) $row['n'];
        }

        $revenue = (int) $this->db->fetchField(
            "SELECT COALESCE(SUM(l.quantity * l.unit_price), 0)
             FROM order_lines l
             JOIN orders o ON o.id = l.order_id
             WHERE o.status <> 'annulee' AND o.created_at BETWEEN ? AND ?",
            [$start, $end]
        );

        $customersTotal = (int) $this->db->fetchField('SELECT COUNT(*) FROM customers WHERE deleted_at IS NULL');

        // Les deux chiffres du moment, qui ne dépendent pas de la période choisie.
        [$dayStart, $dayEnd] = $this->todayBounds($today);
        $ordersToday = (int) $this->db->fetchField(
            'SELECT COUNT(*) FROM orders WHERE created_at >= ? AND created_at < ?',
            [$dayStart, $dayEnd]
        );
        $ordersPending = (int) $this->db->fetchField(
            'SELECT COUNT(*) FROM orders WHERE status = ?',
            [OrderStatus::IN_PROGRESS]
        );

        $days = $this->days($from, $to, $start, $end);

        $bars = null;
        $line = null;
        if ($revenue > 0) {
            $bars = ChartBuilder::bars($this->topProducts($start, $end));
            $line = ChartBuilder::line($days);
        }

        $this->app->render('dashboard/index', [
            'from' => $from,
            'to' => $to,
            'inputFrom' => $inputFrom,
            'inputTo' => $inputTo,
            'today' => $today,
            'error' => $error,
            'revenue' => $revenue,
            'orders_total' => $ordersTotal,
            'statuses' => $statuses,
            'customers_total' => $customersTotal,
            'orders_today' => $ordersToday,
            'orders_pending' => $ordersPending,
            'bars' => $bars,
            'line' => $line,
            'days' => $days,
        ]);
    }

    /**
     * Date du jour (AAAA-MM-JJ). Méthode à part pour pouvoir fixer la date dans les tests.
     */
    protected function today(): string
    {
        return date('Y-m-d');
    }

    /**
     * Début du jour et début du lendemain, en heure UTC comme les dates stockées (« 2026-12-07T09:15:00Z »).
     * Le jour est celui du fuseau de l'application : une commande passée à 01 h 00 à Madagascar (UTC+3)
     * est de ce jour-là, même si elle est enregistrée à 22 h 00 UTC la veille.
     *
     * @return array{0: string, 1: string} début (inclus), fin (exclue)
     */
    private function todayBounds(string $today): array
    {
        $start = new DateTimeImmutable($today . ' 00:00:00', new DateTimeZone(date_default_timezone_get()));
        $end = $start->modify('+1 day');
        $utc = new DateTimeZone('UTC');

        return [$start->setTimezone($utc)->format('Y-m-d\TH:i:s\Z'), $end->setTimezone($utc)->format('Y-m-d\TH:i:s\Z')];
    }

    /**
     * Période demandée (?from=2026-12-01&to=2026-12-07). Sans paramètre : du 1er du mois à aujourd'hui.
     * Une période invalide (date impossible, début après la fin, plus de 366 jours) est refusée avec un message,
     * et la période par défaut est affichée.
     *
     * @param array<string, mixed> $query
     *
     * @return array{0: string, 1: string, 2: string|null} début, fin, message d'erreur
     */
    private function period(array $query, string $today): array
    {
        $defaultFrom = substr($today, 0, 8) . '01';
        $fromRaw = isset($query['from']) && is_string($query['from']) ? trim($query['from']) : '';
        $toRaw = isset($query['to']) && is_string($query['to']) ? trim($query['to']) : '';

        if ($fromRaw === '' && $toRaw === '' && !isset($query['from']) && !isset($query['to'])) {
            return [$defaultFrom, $today, null];
        }

        $from = $this->parseDate($fromRaw);
        $to = $this->parseDate($toRaw);

        if ($from === null || $to === null) {
            return [$defaultFrom, $today, 'Les deux dates doivent être des dates valides.'];
        }
        if ($from > $to) {
            return [$defaultFrom, $today, 'La date de début doit être avant la date de fin.'];
        }
        if ($from->diff($to)->days >= self::MAX_DAYS) {
            return [$defaultFrom, $today, 'La période ne peut pas dépasser ' . self::MAX_DAYS . ' jours.'];
        }

        return [$from->format('Y-m-d'), $to->format('Y-m-d'), null];
    }

    /**
     * Valeur saisie telle quelle (texte seulement, limitée à 30 caractères), pour la remettre dans le champ.
     *
     * @param mixed $value
     */
    private function rawDate($value): string
    {
        return is_string($value) ? mb_substr(trim($value), 0, 30) : '';
    }

    private function parseDate(string $value): ?DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        // Refuse aussi les dates impossibles que PHP « corrige » (2026-02-31 devient 2026-03-03).
        return $date !== false && $date->format('Y-m-d') === $value ? $date : null;
    }

    /**
     * Chiffre d'affaires de chaque jour de la période (0 pour un jour sans vente), pour la courbe et son tableau.
     *
     * @return list<array{label: string, title: string, value: int, orders: int, detail: string}>
     */
    private function days(string $from, string $to, string $start, string $end): array
    {
        $perDay = [];
        foreach ($this->db->fetchAll(
            "SELECT substr(o.created_at, 1, 10) AS day,
                    SUM(l.quantity * l.unit_price) AS revenue,
                    COUNT(DISTINCT o.id) AS orders
             FROM orders o
             JOIN order_lines l ON l.order_id = o.id
             WHERE o.status <> 'annulee' AND o.created_at BETWEEN ? AND ?
             GROUP BY day",
            [$start, $end]
        ) as $row) {
            $perDay[(string) $row['day']] = ['revenue' => (int) $row['revenue'], 'orders' => (int) $row['orders']];
        }

        $days = [];
        $date = new DateTimeImmutable($from);
        $last = new DateTimeImmutable($to);
        while ($date <= $last) {
            $key = $date->format('Y-m-d');
            $revenue = $perDay[$key]['revenue'] ?? 0;
            $orders = $perDay[$key]['orders'] ?? 0;
            $days[] = [
                'label' => $date->format('d/m'),
                'title' => Format::dateFr($key),
                'value' => $revenue,
                'orders' => $orders,
                'detail' => $orders === 0 ? 'Aucune commande' : ($orders === 1 ? '1 commande' : $orders . ' commandes'),
            ];
            $date = $date->modify('+1 day');
        }

        return $days;
    }

    /**
     * Les produits les plus vendus (en quantité), commandes annulées exclues.
     *
     * @return list<array{label: string, value: int}>
     */
    private function topProducts(string $start, string $end): array
    {
        $items = [];
        foreach ($this->db->fetchAll(
            "SELECT p.name, SUM(l.quantity) AS quantity
             FROM order_lines l
             JOIN orders o ON o.id = l.order_id
             JOIN products p ON p.id = l.product_id
             WHERE o.status <> 'annulee' AND o.created_at BETWEEN ? AND ?
             GROUP BY p.id, p.name
             ORDER BY quantity DESC, p.name
             LIMIT " . self::TOP_PRODUCTS,
            [$start, $end]
        ) as $row) {
            $items[] = ['label' => (string) $row['name'], 'value' => (int) $row['quantity']];
        }

        return $items;
    }
}
