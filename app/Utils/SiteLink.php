<?php

declare(strict_types=1);

namespace App\Utils;

use flight\Engine;

/**
 * Fabrique l'adresse complète d'une page du site, pour un lien écrit dans un e-mail (« https://site/reset-password/... »).
 *
 * L'adresse du site vient du réglage APP_URL. S'il est vide (poste de travail), on prend celle de la requête en cours.
 * Attention : l'adresse de la requête vient du navigateur, donc d'un visiteur qui peut la falsifier (en-tête Host) : sur un vrai
 * serveur, APP_URL doit être réglé.
 */
final class SiteLink
{
    /**
     * @param string $path chemin à la suite de la racine de l'application, sans « / » au début (« reset-password/abc »)
     */
    public static function to(Engine $app, Config $config, string $path): string
    {
        $site = $config->appUrl();
        if ($site === '') {
            $request = $app->request();
            $site = $request->scheme . '://' . $request->host;
        }

        return $site . rtrim($config->baseUrl(), '/') . '/' . ltrim($path, '/');
    }
}
