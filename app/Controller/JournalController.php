<?php

declare(strict_types=1);

namespace App\Controller;

use App\Utils\AuditFilter;
use App\Utils\AuditLog;
use App\Utils\Pagination;
use flight\database\SimplePdo;
use flight\Engine;

/**
 * Écran du journal des actions sensibles (/admin/journal) : liste paginée, la plus récente en premier,
 * avec des filtres par action, par personne et par date. Réservé à l'administrateur (voir routes.php).
 */
class JournalController
{
    /** Nombre de lignes de journal affichées par page. */
    private const PER_PAGE = 15;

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
        $query = $this->app->request()->query->getData();

        // Filtres (?action=&user=&from=&to=) : contrôlés dans AuditFilter, les valeurs sont des paramètres liés.
        $filter = AuditFilter::resolve($query);
        $where = $filter['where'] === [] ? '' : 'WHERE ' . implode(' AND ', $filter['where']);

        // Le nombre de lignes tient compte des filtres : la pagination et « n sur N » sont justes.
        $total = (int) $this->db->fetchField('SELECT COUNT(*) FROM audit_log a ' . $where, $filter['bindings']);
        $paging = Pagination::resolve($query['page'] ?? null, $total, self::PER_PAGE);

        // Une seule requête : la personne vient d'une jointure (vide pour une connexion échouée).
        $rows = $this->db->fetchAll(
            'SELECT a.id, a.action, a.target_type, a.target_id, a.detail, a.created_at, u.name AS user_name
             FROM audit_log a
             LEFT JOIN users u ON u.id = a.user_id
             ' . $where . '
             ORDER BY a.created_at DESC, a.id DESC
             LIMIT ? OFFSET ?',
            array_merge($filter['bindings'], [self::PER_PAGE, $paging['offset']])
        );

        $entries = [];
        foreach ($rows as $row) {
            $entries[] = $this->entry($row);
        }

        $actions = [];
        foreach (AuditLog::ACTIONS as $value => $label) {
            $actions[] = ['value' => $value, 'label' => $label];
        }

        $this->app->render('admin/journal', [
            'entries' => $entries,
            'page' => $paging['page'],
            'totalPages' => $paging['totalPages'],
            'total' => $total,
            'first' => $total === 0 ? 0 : $paging['offset'] + 1,
            'last' => $paging['offset'] + count($entries),
            'filter' => $filter,
            'actions' => $actions,
            'users' => $this->db->fetchAll('SELECT id, name FROM users ORDER BY name COLLATE NOCASE, id'),
            'params' => $filter['params'],
        ]);
    }

    /**
     * Une ligne du journal prête à afficher : textes d'action et de cible, personne (null si personne n'était connecté).
     *
     * @param mixed $row Une ligne de la requête de index()
     *
     * @return array{at: string, action: string, user_name: string|null, target: string, detail: string}
     */
    private function entry($row): array
    {
        $action = (string) $row['action'];
        $targetType = $row['target_type'] === null ? null : (string) $row['target_type'];

        // Cible : « Client n°6 ». Sans type, rien ; sans numéro, seulement le type.
        $target = '';
        if ($targetType !== null) {
            $target = AuditLog::TARGETS[$targetType] ?? $targetType;
            if ($row['target_id'] !== null) {
                $target .= ' n°' . (int) $row['target_id'];
            }
        }

        return [
            'at' => (string) $row['created_at'],
            'action' => AuditLog::ACTIONS[$action] ?? $action,
            'user_name' => $row['user_name'] === null ? null : (string) $row['user_name'],
            'target' => $target,
            'detail' => $row['detail'] === null ? '' : (string) $row['detail'],
        ];
    }
}
