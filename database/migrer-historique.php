<?php
// migrer-historique.php : ajoute à une base existante la table order_status_history (l'historique des statuts des commandes),
// sans perdre aucune donnée. À utiliser quand on récupère cette version du projet avec une base déjà créée.
// Utilisation (depuis la racine du projet) : php database/migrer-historique.php
//
// - La table et ses index sont lus dans schema.sql : une seule source de vérité.
// - Chaque commande déjà présente reçoit une première ligne « créée » (ancien statut vide, nouveau statut « en_cours »,
//   la personne et la date de création de la commande). Pour une commande déjà livrée ou annulée, la date du changement
//   n'a jamais été notée : le script ne l'invente pas, l'historique de cette commande commence donc à sa création.
// - Une copie de la base est faite dans app/log/ avant toute modification (dossier ignoré par Git).
// - Si la table existe déjà, le script ne change rien.
// - Les commandes doivent déjà avoir les trois statuts : sinon lancer d'abord php database/migrer-statuts.php.
// (Pour repartir de zéro à la place, il reste php database/init.php : attention, il efface les données.)

$racine = dirname(__DIR__);
$fichierBase = $racine . DIRECTORY_SEPARATOR . 'database.sqlite';
$schema = file_get_contents(__DIR__ . DIRECTORY_SEPARATOR . 'schema.sql');

if (!is_file($fichierBase)) {
    fwrite(STDERR, "Base introuvable : $fichierBase (la créer avec php database/init.php)\n");
    exit(1);
}
if ($schema === false) {
    fwrite(STDERR, "Impossible de lire schema.sql\n");
    exit(1);
}

// La définition voulue de la table et de ses index, lue dans schema.sql.
if (preg_match('/CREATE TABLE order_status_history \(.*?\n\);/s', $schema, $definition) !== 1) {
    fwrite(STDERR, "Table order_status_history introuvable dans schema.sql\n");
    exit(1);
}
preg_match_all('/CREATE INDEX\s+\w+\s+ON order_status_history\([^)]*\);/', $schema, $indexes);

$pdo = new PDO('sqlite:' . $fichierBase);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$tables = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);
if (!in_array('orders', $tables, true)) {
    fwrite(STDERR, "La base n'a pas de table orders : lancer php database/init.php\n");
    exit(1);
}
if (in_array('order_status_history', $tables, true)) {
    $lignes = (int) $pdo->query('SELECT COUNT(*) FROM order_status_history')->fetchColumn();
    echo "Rien à faire : la table order_status_history existe déjà ($lignes ligne(s)).\n";
    exit(0);
}

// Les statuts de la table orders doivent être les trois statuts actuels.
$inconnus = $pdo->query("SELECT COUNT(*) FROM orders WHERE status NOT IN ('en_cours', 'livree', 'annulee')")->fetchColumn();
if ((int) $inconnus > 0) {
    fwrite(STDERR, "Des commandes ont un ancien statut (brouillon ou validee) : lancer d'abord php database/migrer-statuts.php\n");
    exit(1);
}

// Copie de sécurité, avant toute modification.
$copie = $racine . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'log' . DIRECTORY_SEPARATOR . 'database.avant-historique.sqlite';
if (!is_dir(dirname($copie))) {
    mkdir(dirname($copie), 0775, true);
}
if (!copy($fichierBase, $copie)) {
    fwrite(STDERR, "Impossible de faire la copie de sécurité : rien n'a été modifié.\n");
    exit(1);
}
echo "Copie de sécurité : $copie\n";

$commandes = (int) $pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn();
$dejaChangees = (int) $pdo->query("SELECT COUNT(*) FROM orders WHERE status <> 'en_cours'")->fetchColumn();

try {
    $pdo->beginTransaction();
    $pdo->exec($definition[0]);
    foreach ($indexes[0] as $index) {
        $pdo->exec($index);
    }
    // Une ligne « créée » par commande : la personne et la date viennent de la commande elle-même.
    $pdo->exec(
        "INSERT INTO order_status_history (order_id, from_status, to_status, user_id, changed_at)
         SELECT id, NULL, 'en_cours', user_id, created_at FROM orders ORDER BY id"
    );

    $anomalies = $pdo->query('PRAGMA foreign_key_check')->fetchAll();
    if ($anomalies !== []) {
        throw new RuntimeException(count($anomalies) . ' anomalie(s) de clés étrangères après la création de la table');
    }
    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'Échec, la base est inchangée : ' . $e->getMessage() . "\n");
    exit(1);
}

$lignes = (int) $pdo->query('SELECT COUNT(*) FROM order_status_history')->fetchColumn();
echo "Commandes : $commandes ; lignes d'historique ajoutées : $lignes (une « création » par commande)\n";
if ($dejaChangees > 0) {
    echo "$dejaChangees commande(s) déjà livrée(s) ou annulée(s) : la date de leur changement n'est pas connue, elle n'est pas inventée.\n";
}
echo "OK : la table order_status_history est prête.\n";
