<?php
// verifier-connexion.php : vérifie que l'application se connecte bien à la base SQLite.
// Utilisation (depuis la racine du projet) : php database/verifier-connexion.php

declare(strict_types=1);

use App\Utils\Config;
use App\Utils\DatabaseFactory;

require __DIR__ . '/../vendor/autoload.php';

// On construit la configuration comme le fait l'application (sans le fichier .env).
$fichierConfig = require __DIR__ . '/../app/config/config.php';
$config = new Config(Config::mergeEnv($fichierConfig, []));

$db = DatabaseFactory::create($config);

echo 'Fichier de base utilisé : ' . $config->get('database.file_path') . PHP_EOL;
echo 'Nombre d\'utilisateurs  : ' . $db->fetchField('SELECT COUNT(*) FROM users') . PHP_EOL;
echo 'Clés étrangères         : ' . $db->query('PRAGMA foreign_keys')->fetchColumn() . ' (1 = activées)' . PHP_EOL;