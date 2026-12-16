<?php
// migrer-reinitialisation.php : ajoute à une base existante la table password_resets (« mot de passe oublié »),
// sans perdre aucune donnée. À utiliser quand on récupère cette version du projet avec une base déjà créée.
// Utilisation (depuis la racine du projet) : php database/migrer-reinitialisation.php
//
// - La table et son index sont lus dans schema.sql : une seule source de vérité.
// - La table commence vide : aucun lien de réinitialisation n'existe avant ce script.
// - Une copie de la base est faite dans app/log/ avant toute modification (dossier ignoré par Git).
// - Si la table existe déjà, le script ne change rien.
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
if (preg_match('/CREATE TABLE password_resets \(.*?\n\);/s', $schema, $definition) !== 1) {
    fwrite(STDERR, "Table password_resets introuvable dans schema.sql\n");
    exit(1);
}
preg_match_all('/CREATE INDEX\s+\w+\s+ON password_resets\([^)]*\);/', $schema, $indexes);

$pdo = new PDO('sqlite:' . $fichierBase);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('PRAGMA foreign_keys = ON');

$tables = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);
if (!in_array('users', $tables, true)) {
    fwrite(STDERR, "La base n'a pas de table users : lancer php database/init.php\n");
    exit(1);
}
if (in_array('password_resets', $tables, true)) {
    $lignes = (int) $pdo->query('SELECT COUNT(*) FROM password_resets')->fetchColumn();
    echo "Rien à faire : la table password_resets existe déjà ($lignes ligne(s)).\n";
    exit(0);
}

// Copie de sécurité, avant toute modification.
$copie = $racine . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'log' . DIRECTORY_SEPARATOR . 'database.avant-reinitialisation.sqlite';
if (!is_dir(dirname($copie))) {
    mkdir(dirname($copie), 0775, true);
}
if (!copy($fichierBase, $copie)) {
    fwrite(STDERR, "Impossible de faire la copie de sécurité : rien n'a été modifié.\n");
    exit(1);
}
echo "Copie de sécurité : $copie\n";

try {
    $pdo->beginTransaction();
    $pdo->exec($definition[0]);
    foreach ($indexes[0] as $index) {
        $pdo->exec($index);
    }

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

echo "OK : la table password_resets est prête (vide).\n";
