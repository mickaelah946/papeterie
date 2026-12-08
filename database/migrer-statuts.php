<?php
// migrer-statuts.php : met une base existante au régime des TROIS statuts de commande (en_cours, livree, annulee),
// sans perdre aucune donnée. À utiliser quand on récupère cette version du projet avec une base déjà créée.
// Utilisation (depuis la racine du projet) : php database/migrer-statuts.php
//
// - « brouillon » et « validee » (anciens statuts) deviennent « en_cours » ; « livree » et « annulee » ne changent pas.
// - La règle de la table orders est relue dans schema.sql : une seule source de vérité.
// - Une copie de la base est faite dans app/log/ avant toute modification (dossier ignoré par Git).
// - Si la base a déjà les trois statuts, le script ne change rien.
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

// La définition voulue de la table orders et de ses index, lue dans schema.sql.
if (preg_match('/CREATE TABLE orders \(.*?\n\);/s', $schema, $definition) !== 1) {
    fwrite(STDERR, "Table orders introuvable dans schema.sql\n");
    exit(1);
}
preg_match_all('/CREATE INDEX\s+\w+\s+ON orders\([^)]*\);/', $schema, $indexes);
$nouvelleTable = str_replace('CREATE TABLE orders (', 'CREATE TABLE orders_new (', $definition[0]);

$pdo = new PDO('sqlite:' . $fichierBase);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$actuelle = (string) $pdo->query("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'orders'")->fetchColumn();
if ($actuelle === '') {
    fwrite(STDERR, "La base n'a pas de table orders : lancer php database/init.php\n");
    exit(1);
}

$voulue = preg_match("/CHECK \(status IN \(([^)]*)\)\)/", $definition[0], $m) === 1 ? $m[1] : '';
$presente = preg_match("/CHECK \(status IN \(([^)]*)\)\)/", $actuelle, $m) === 1 ? $m[1] : '';
if ($voulue === '') {
    fwrite(STDERR, "Règle des statuts introuvable dans schema.sql\n");
    exit(1);
}
if (preg_replace('/\s+/', '', $presente) === preg_replace('/\s+/', '', $voulue)) {
    echo "Rien à faire : la base a déjà les trois statuts ($voulue).\n";
    exit(0);
}

// Copie de sécurité, avant toute modification.
$copie = $racine . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'log' . DIRECTORY_SEPARATOR . 'database.avant-statuts.sqlite';
if (!is_dir(dirname($copie))) {
    mkdir(dirname($copie), 0775, true);
}
if (!copy($fichierBase, $copie)) {
    fwrite(STDERR, "Impossible de faire la copie de sécurité : rien n'a été modifié.\n");
    exit(1);
}
echo "Copie de sécurité : $copie\n";

$avant = [];
foreach ($pdo->query('SELECT status, COUNT(*) FROM orders GROUP BY status ORDER BY status', PDO::FETCH_NUM) as $ligne) {
    $avant[$ligne[0]] = (int) $ligne[1];
}

// Reconstruction de la table (SQLite ne sait pas modifier une règle CHECK). Les clés étrangères sont coupées pendant
// l'opération : sinon supprimer orders effacerait aussi ses lignes (order_lines est en ON DELETE CASCADE).
$pdo->exec('PRAGMA foreign_keys = OFF');
try {
    $pdo->beginTransaction();
    $pdo->exec('DROP TABLE IF EXISTS orders_new');
    $pdo->exec($nouvelleTable);
    $pdo->exec(
        "INSERT INTO orders_new (id, customer_id, user_id, status, created_at)
         SELECT id, customer_id, user_id,
                CASE status WHEN 'brouillon' THEN 'en_cours' WHEN 'validee' THEN 'en_cours' ELSE status END,
                created_at
         FROM orders"
    );
    $pdo->exec('DROP TABLE orders');
    $pdo->exec('ALTER TABLE orders_new RENAME TO orders');
    foreach ($indexes[0] as $index) {
        $pdo->exec($index);
    }

    $anomalies = $pdo->query('PRAGMA foreign_key_check')->fetchAll();
    if ($anomalies !== []) {
        throw new RuntimeException(count($anomalies) . " anomalie(s) de clés étrangères après la reconstruction");
    }
    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $pdo->exec('PRAGMA foreign_keys = ON');
    fwrite(STDERR, 'Échec, la base est inchangée : ' . $e->getMessage() . "\n");
    exit(1);
}
$pdo->exec('PRAGMA foreign_keys = ON');

$apres = [];
foreach ($pdo->query('SELECT status, COUNT(*) FROM orders GROUP BY status ORDER BY status', PDO::FETCH_NUM) as $ligne) {
    $apres[$ligne[0]] = (int) $ligne[1];
}
$texte = static function (array $comptes): string {
    $morceaux = [];
    foreach ($comptes as $statut => $nombre) {
        $morceaux[] = "$statut : $nombre";
    }

    return $morceaux === [] ? '(aucune commande)' : implode(', ', $morceaux);
};
echo 'Avant : ' . $texte($avant) . "\n";
echo 'Après : ' . $texte($apres) . "\n";
echo 'Lignes de commande : ' . (int) $pdo->query('SELECT COUNT(*) FROM order_lines')->fetchColumn() . " (inchangées)\n";
echo "OK : la base a maintenant les trois statuts ($voulue).\n";
