<?php

declare(strict_types=1);

namespace App\Controller;

use flight\database\SimplePdo;
use flight\Engine;

/**
 * Clients : liste avec pagination et détail (étape 6).
 */
class CustomerController
{
    /** Nombre de clients affichés par page. */
    private const PER_PAGE = 3;

    /** @var Engine<object> */
    private $app;

    /** @var SimplePdo */
    private $db;

    /**
     * @param Engine<object> $app
     */
    public function __construct(Engine $app, SimplePdo $db)
    {
        $this->app = $app;
        $this->db = $db;
    }

    public function index(): void
    {
        // Numéro de page demandé (?page=2). Absent ou invalide : page 1.
        $page = filter_var($this->app->request()->query->page, FILTER_VALIDATE_INT);
        if ($page === false || $page < 1) {
            $page = 1;
        }

        // Les clients supprimés (deleted_at rempli) ne sont pas comptés.
        $total = (int) $this->db->fetchField(
            'SELECT COUNT(*) FROM customers WHERE deleted_at IS NULL'
        );
        $totalPages = max(1, (int) ceil($total / self::PER_PAGE));

        // Page trop grande : on affiche la dernière page.
        if ($page > $totalPages) {
            $page = $totalPages;
        }
        $offset = ($page - 1) * self::PER_PAGE;

        $customers = $this->db->fetchAll(
            'SELECT id, name, phone, email, created_at
             FROM customers
             WHERE deleted_at IS NULL
             ORDER BY id
             LIMIT ? OFFSET ?',
            [self::PER_PAGE, $offset]
        );

        $this->app->render('customers/index', [
            'customers' => $customers,
            'page' => $page,
            'totalPages' => $totalPages,
            'total' => $total,
        ]);
    }

    /**
     * Détail d'un client (adresse /customers/1).
     *
     * @param string|int $id
     */
    public function show($id): void
    {
        // Un client supprimé (deleted_at rempli) est traité comme introuvable.
        $rows = $this->db->fetchAll(
            'SELECT id, name, phone, email, address, created_at
             FROM customers
             WHERE id = ? AND deleted_at IS NULL',
            [(int) $id]
        );

        // Aucune ligne : l'identifiant n'existe pas. Page 404 améliorée au prochain morceau.
        if (count($rows) === 0) {
            $this->app->halt(404, 'Client introuvable');
            return;
        }

        $this->app->render('customers/show', [
            'customer' => $rows[0],
        ]);
    }
}