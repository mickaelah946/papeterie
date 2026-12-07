<?php
// init.php : crée la base SQLite à partir de schema.sql puis seed.sql.
// Utilisation (depuis la racine du projet) : php database/init.php
// ATTENTION : toutes les tables sont supprimées puis recréées, les données sont perdues.

// Le fichier de base est à la racine du projet (database.sqlite), ignoré par Git.
$fichierBase = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'database.sqlite';

$pdo = new PDO('sqlite:' . $fichierBase);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
// SQLite n'applique pas les clés étrangères par défaut : on les active sur cette connexion.
$pdo->exec('PRAGMA foreign_keys = ON');

foreach (['schema.sql', 'seed.sql'] as $nom) {
    $sql = file_get_contents(__DIR__ . DIRECTORY_SEPARATOR . $nom);
    if ($sql === false) {
        fwrite(STDERR, "Impossible de lire $nom\n");
        exit(1);
    }
    $pdo->exec($sql);
    echo "OK : $nom exécuté\n";
}

echo "Base créée : $fichierBase\n";