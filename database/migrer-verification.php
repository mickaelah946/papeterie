<?php
// migrer-verification.php : met à jour une base existante pour la vérification de l'adresse e-mail, sans perdre aucune donnée :
//   1. ajoute la colonne users.email_verified_at ;
//   2. crée la table email_verifications (vide).
// À utiliser quand on récupère cette version du projet avec une base déjà créée.
// Utilisation (depuis la racine du projet) : php database/migrer-verification.php
//
// - Les comptes qui existent déjà sont considérés comme VÉRIFIÉS (la date du jour est écrite dans email_verified_at) :
//   ils ont été créés avant la règle, on ne bloque personne. Les comptes créés ensuite par l'inscription ne le sont pas.
// - La table et son index sont lus dans schema.sql : une seule source de vérité.
// - Une copie de la base est faite dans app/log/ avant toute modification (dossier ignoré par Git).
// - Si la colonne et la table existent déjà, le script ne change rien.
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
if (preg_match('/CREATE TABLE email_verifications \(.*?\n\);/s', $schema, $definition) !== 1) {
    fwrite(STDERR, "Table email_verifications introuvable dans schema.sql\n");
    exit(1);
}
preg_match_all('/CREATE INDEX\s+\w+\s+ON email_verifications\([^)]*\);/', $schema, $indexes);

$pdo = new PDO('sqlite:' . $fichierBase);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('PRAGMA foreign_keys = ON');

$tables = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);
if (!in_array('users', $tables, true)) {
    fwrite(STDERR, "La base n'a pas de table users : lancer php database/init.php\n");
    exit(1);
}

$colonnes = [];
foreach ($pdo->query('PRAGMA table_info(users)') as $colonne) {
    $colonnes[] = $colonne['name'];
}
$colonneAjoutee = !in_array('email_verified_at', $colonnes, true);
$tableCreee = !in_array('email_verifications', $tables, true);

if (!$colonneAjoutee && !$tableCreee) {
    $lignes = (int) $pdo->query('SELECT COUNT(*) FROM email_verifications')->fetchColumn();
    echo "Rien à faire : la colonne users.email_verified_at et la table email_verifications existent déjà ($lignes ligne(s)).\n";
    exit(0);
}

// Copie de sécurité, avant toute modification.
$copie = $racine . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'log' . DIRECTORY_SEPARATOR . 'database.avant-verification.sqlite';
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

    $comptes = 0;
    if ($colonneAjoutee) {
        $pdo->exec('ALTER TABLE users ADD COLUMN email_verified_at TEXT');
        // Les comptes déjà là sont considérés comme vérifiés.
        $comptes = $pdo->exec("UPDATE users SET email_verified_at = strftime('%Y-%m-%dT%H:%M:%SZ', 'now')");
    }
    if ($tableCreee) {
        $pdo->exec($definition[0]);
        foreach ($indexes[0] as $index) {
            $pdo->exec($index);
        }
    }

    $anomalies = $pdo->query('PRAGMA foreign_key_check')->fetchAll();
    if ($anomalies !== []) {
        throw new RuntimeException(count($anomalies) . ' anomalie(s) de clés étrangères après la mise à jour');
    }
    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'Échec, la base est inchangée : ' . $e->getMessage() . "\n");
    exit(1);
}

if ($colonneAjoutee) {
    echo "OK : colonne users.email_verified_at ajoutée ($comptes compte(s) existant(s) considéré(s) comme vérifié(s)).\n";
}
if ($tableCreee) {
    echo "OK : la table email_verifications est prête (vide).\n";
}
