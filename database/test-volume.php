<?php
// test-volume.php : mesure la vitesse de la liste des commandes avec beaucoup de données.
// Utilisation (depuis la racine du projet) : php database/test-volume.php [nombre de commandes]
// Exemple : php database/test-volume.php 100000
//
// - Une base à part est créée (app/log/test-volume.sqlite, ignorée par Git) : database.sqlite n'est jamais touchée.
// - Elle reçoit le schéma et les produits de seed.sql, puis N commandes (1 à 5 lignes chacune) et N/50 clients.
// - Le script chronomètre ensuite les requêtes de la page /orders : compter les résultats, puis lire une page de 10 commandes,
//   avec différents tris, filtres et recherches. Chaque mesure est faite 5 fois et on garde la plus courte durée.
// - Tout est mesuré deux fois : avec les index du schéma, puis avec deux index en plus (statut et date), pour voir s'ils servent.
//
// Les requêtes de ce fichier doivent rester les mêmes que celles de OrderController::index (mêmes jointures, mêmes conditions).

declare(strict_types=1);

use App\Utils\OrderFilter;

require_once __DIR__ . '/../app/Utils/OrderStatus.php';
require_once __DIR__ . '/../app/Utils/OrderFilter.php';

const PAR_PAGE = 10;
const REPETITIONS = 5;

$nbCommandes = isset($argv[1]) ? (int) $argv[1] : 100000;
if ($nbCommandes < 100 || $nbCommandes > 2000000) {
    fwrite(STDERR, "Nombre de commandes : entre 100 et 2 000 000 (exemple : php database/test-volume.php 100000)\n");
    exit(1);
}
$nbClients = max(20, intdiv($nbCommandes, 50));

// ------------------------------------------------------------------
// 1. Base à part, avec le schéma et les produits du seed
// ------------------------------------------------------------------
$dossier = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'log';
if (!is_dir($dossier)) {
    mkdir($dossier, 0775, true);
}
$fichier = $dossier . DIRECTORY_SEPARATOR . 'test-volume.sqlite';
if (is_file($fichier)) {
    unlink($fichier);
}

$pdo = new PDO('sqlite:' . $fichier);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('PRAGMA foreign_keys = ON');
// Base jetable : on privilégie la vitesse de remplissage.
$pdo->exec('PRAGMA journal_mode = OFF');
$pdo->exec('PRAGMA synchronous = OFF');

foreach (['schema.sql', 'seed.sql'] as $nom) {
    $sql = file_get_contents(__DIR__ . DIRECTORY_SEPARATOR . $nom);
    if ($sql === false) {
        fwrite(STDERR, "Impossible de lire $nom\n");
        exit(1);
    }
    $pdo->exec($sql);
}
// On garde les comptes, les catégories et les produits ; les clients et les commandes du seed sont remplacés.
$pdo->exec('DELETE FROM order_lines');
$pdo->exec('DELETE FROM orders');
$pdo->exec('DELETE FROM customers');

// ------------------------------------------------------------------
// 2. Remplissage (toujours les mêmes données : le générateur est fixé)
// ------------------------------------------------------------------
mt_srand(42);
$debut = hrtime(true);

$produits = [];
foreach ($pdo->query('SELECT id, price FROM products WHERE deleted_at IS NULL') as $ligne) {
    $produits[(int) $ligne['id']] = (int) $ligne['price'];
}
$idsProduits = array_keys($produits);

$types = ['École', 'Cabinet', 'Association', 'Boutique', 'Société', 'Atelier'];
$noms = ['Rakoto', 'Rasoa', 'Randria', 'Rabe', 'Andry', 'Hery', 'Naivo', 'Voahangy', 'Fenitra', 'Tiana'];

$pdo->beginTransaction();
$client = $pdo->prepare('INSERT INTO customers (id, name, created_at) VALUES (?, ?, ?)');
for ($i = 1; $i <= $nbClients; $i++) {
    $nom = $types[mt_rand(0, count($types) - 1)] . ' ' . $noms[mt_rand(0, count($noms) - 1)] . ' ' . $i;
    $client->execute([$i, $nom, '2025-01-01T08:00:00Z']);
}

$statuts = ['livree', 'livree', 'livree', 'en_cours', 'en_cours', 'annulee']; // 50 % livrées, 33 % en cours, 17 % annulées
$premier = strtotime('2025-01-01T00:00:00Z');
$dernier = strtotime('2026-12-07T23:59:59Z');
$commande = $pdo->prepare('INSERT INTO orders (id, customer_id, user_id, status, created_at) VALUES (?, ?, ?, ?, ?)');
$ligneCommande = $pdo->prepare('INSERT INTO order_lines (order_id, product_id, quantity, unit_price) VALUES (?, ?, ?, ?)');
$nbLignes = 0;
for ($i = 1; $i <= $nbCommandes; $i++) {
    $commande->execute([
        $i,
        mt_rand(1, $nbClients),
        mt_rand(2, 3),
        $statuts[mt_rand(0, count($statuts) - 1)],
        gmdate('Y-m-d\TH:i:s\Z', mt_rand($premier, $dernier)),
    ]);
    $choisis = $idsProduits;
    shuffle($choisis);
    foreach (array_slice($choisis, 0, mt_rand(1, 5)) as $produit) {
        $ligneCommande->execute([$i, $produit, mt_rand(1, 50), $produits[$produit]]);
        $nbLignes++;
    }
}
$pdo->commit();
$pdo->exec('ANALYZE');

printf("Base de test : %s commandes, %s lignes de commande, %s clients (remplie en %.1f s, fichier de %.1f Mo)\n",
    number_format($nbCommandes, 0, ',', ' '), number_format($nbLignes, 0, ',', ' '), number_format($nbClients, 0, ',', ' '),
    (hrtime(true) - $debut) / 1e9, filesize($fichier) / 1048576);

// ------------------------------------------------------------------
// 3. Les requêtes de la page /orders (copie de OrderController::index)
// ------------------------------------------------------------------

/**
 * @param array<string, string> $query Paramètres de l'adresse (q, status, from, to)
 *
 * @return array{0: string, 1: list<string|int>, 2: string} le WHERE, ses valeurs et la jointure du client pour compter (vide sans recherche)
 */
function conditions(array $query): array
{
    $filtre = OrderFilter::resolve($query);
    $where = $filtre['where'] === [] ? '' : 'WHERE ' . implode(' AND ', $filtre['where']);
    $jointure = $filtre['q'] !== '' ? ' JOIN customers c ON c.id = o.customer_id' : '';

    return [$where, $filtre['bindings'], $jointure];
}

/**
 * Durée la plus courte (en millisecondes) de plusieurs exécutions, et nombre de lignes reçues.
 *
 * @param list<string|int> $valeurs
 *
 * @return array{0: float, 1: int}
 */
function chronometrer(PDO $pdo, string $sql, array $valeurs): array
{
    $meilleur = PHP_FLOAT_MAX;
    $nombre = 0;
    for ($i = 0; $i < REPETITIONS; $i++) {
        $debut = hrtime(true);
        $requete = $pdo->prepare($sql);
        $requete->execute($valeurs);
        $lignes = $requete->fetchAll(PDO::FETCH_ASSOC);
        $meilleur = min($meilleur, (hrtime(true) - $debut) / 1e6);
        $nombre = count($lignes);
    }

    return [$meilleur, $nombre];
}

/**
 * @return list<array{0: string, 1: array<string, string>, 2: string, 3: bool}> libellé, paramètres, ORDER BY, dernière page ?
 */
function scenarios(): array
{
    $parDefaut = 'o.id DESC';

    return [
        ['Page 1, sans filtre', [], $parDefaut, false],
        ['Dernière page, sans filtre', [], $parDefaut, true],
        ['Tri par total décroissant', [], 'total DESC, o.id DESC', false],
        ['Tri par client', [], 'c.name COLLATE NOCASE ASC, o.id DESC', false],
        ['Tri par date', [], 'o.created_at ASC, o.id DESC', false],
        ['Statut « livrée »', ['status' => 'livree'], $parDefaut, false],
        ['Statut « en cours », tri par total', ['status' => 'en_cours'], 'total DESC, o.id DESC', false],
        ['Dates : un mois', ['from' => '2026-06-01', 'to' => '2026-06-30'], $parDefaut, false],
        ['Dates : un jour', ['from' => '2026-06-15', 'to' => '2026-06-15'], $parDefaut, false],
        ['Recherche client « Rakoto »', ['q' => 'Rakoto'], $parDefaut, false],
        ['Recherche par numéro « 4242 »', ['q' => '4242'], $parDefaut, false],
        ['Statut + dates + recherche', ['status' => 'en_cours', 'from' => '2026-01-01', 'to' => '2026-12-31', 'q' => 'Rakoto'], $parDefaut, false],
        ['Aucun résultat', ['q' => 'zzzzz'], $parDefaut, false],
    ];
}

/**
 * Mesure tous les scénarios et affiche le tableau.
 *
 * @return float la durée totale du scénario le plus lent (millisecondes)
 */
function mesurer(PDO $pdo, string $titre): float
{
    echo "\n$titre\n";
    printf("%-38s %10s %12s %12s %12s\n", 'Scénario', 'Résultats', 'Compter ms', 'Page de 10 ms', 'Total ms');
    echo str_repeat('-', 88) . "\n";

    $pire = 0.0;
    foreach (scenarios() as [$libelle, $query, $orderBy, $derniere]) {
        [$where, $valeurs, $jointure] = conditions($query);

        $sqlCompte = 'SELECT COUNT(*) FROM orders o' . $jointure . ' ' . $where;
        [$msCompte] = chronometrer($pdo, $sqlCompte, $valeurs);
        $requete = $pdo->prepare($sqlCompte);
        $requete->execute($valeurs);
        $total = (int) $requete->fetchColumn();

        $decalage = $derniere ? (max(1, (int) ceil($total / PAR_PAGE)) - 1) * PAR_PAGE : 0;
        $sqlListe = 'SELECT o.id, o.status, o.created_at, c.name AS customer_name,
                            COALESCE(SUM(l.quantity * l.unit_price), 0) AS total
                     FROM orders o
                     JOIN customers c ON c.id = o.customer_id
                     LEFT JOIN order_lines l ON l.order_id = o.id
                     ' . $where . '
                     GROUP BY o.id
                     ORDER BY ' . $orderBy . '
                     LIMIT ? OFFSET ?';
        [$msListe] = chronometrer($pdo, $sqlListe, array_merge($valeurs, [PAR_PAGE, $decalage]));

        $duree = $msCompte + $msListe;
        $pire = max($pire, $duree);
        printf("%-38s %10s %12.1f %12.1f %12.1f\n", $libelle, number_format($total, 0, ',', ' '), $msCompte, $msListe, $duree);
    }

    return $pire;
}

// ------------------------------------------------------------------
// 4. Mesures : index du schéma, puis index supplémentaires
// ------------------------------------------------------------------
$pireSans = mesurer($pdo, 'A. Avec les index du schéma (commandes : client, utilisateur)');

$pdo->exec('CREATE INDEX idx_test_orders_status ON orders(status)');
$pdo->exec('CREATE INDEX idx_test_orders_created ON orders(created_at)');
$pdo->exec('ANALYZE');
$pireAvec = mesurer($pdo, 'B. Avec deux index en plus : orders(status) et orders(created_at)');

printf("\nScénario le plus lent : %.0f ms sans index en plus, %.0f ms avec.\n", $pireSans, $pireAvec);
echo "Les durées dépendent de l'ordinateur : relancer le script sur le vôtre pour avoir vos chiffres.\n";
