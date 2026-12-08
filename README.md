# Papeterie

Application de gestion (clients, produits, commandes) avec Flight PHP et SQLite.

## Prérequis

| Outil | Version testée | Remarque |
|---|---|---|
| PHP | 8.2.12 | L'extension `pdo_sqlite` doit être active |
| Composer | 2.9 | Pour installer les dépendances |
| Git | récent | Pour récupérer le projet |

Vérifier PHP et l'extension SQLite :

```
php -v
php -m
```

Dans la liste de `php -m`, on doit voir `pdo_sqlite`. Avec XAMPP, PHP est dans `C:\xampp\php`.

## Installation

À faire une seule fois, dans un terminal.

**1. Récupérer le projet**

```
git clone https://github.com/mickaelah946/papeterie.git
cd papeterie
```

**2. Installer les dépendances** (crée le dossier `vendor/`, internet nécessaire)

```
composer install
```

**3. Créer les fichiers de configuration locaux**

Ces fichiers ne sont pas dans Git (ils sont ignorés), il faut les créer à partir des modèles.

Sous Windows :

```
copy app\config\config_sample.php app\config\config.php
copy .env.example .env
```

Sous Linux ou macOS :

```
cp app/config/config_sample.php app/config/config.php
cp .env.example .env
```

Les valeurs par défaut conviennent : base SQLite, fichier `database.sqlite` à la racine du projet.

**4. Créer la base de données**

```
php database/init.php
```

Ce script lit `database/schema.sql` (les tables) puis `database/seed.sql` (les données de démonstration) et crée le fichier `database.sqlite`. Il doit afficher :

```
OK : schema.sql exécuté
OK : seed.sql exécuté
Base créée : ...
```

**5. Vérifier la connexion à la base** (facultatif)

```
php database/verifier-connexion.php
```

On doit lire `Nombre d'utilisateurs  : 3` et `Clés étrangères         : 1 (1 = activées)`.

## Lancement

Depuis la racine du projet :

```
php -S localhost:8000 -t public
```

Puis ouvrir http://localhost:8000 dans le navigateur : la page d'accueil s'affiche.

Pour arrêter le serveur : `Ctrl+C` dans le terminal.

**Si le port 8000 est déjà utilisé** par une autre application, prendre un autre port, par exemple 8001 :

```
php -S localhost:8001 -t public
```

et ouvrir http://localhost:8001.

## Réinitialiser la base

```
php database/init.php
```

**Attention : toutes les tables sont supprimées puis recréées, les données ajoutées à la main sont perdues.** On retrouve la base de démonstration d'origine.

## Comptes de démonstration

Ces comptes sont dans `database/seed.sql`. Ils servent uniquement aux tests, **jamais en production**. Connectez-vous sur `/login` (par exemple http://localhost:8001/login).

| Rôle | E-mail | Mot de passe |
|---|---|---|
| Administrateur | admin@papeterie.test | Admin2026! |
| Gestionnaire | gestion@papeterie.test | Gestion2026! |
| Utilisateur | employe@papeterie.test | Employe2026! |

## Pages, profils et droits

L'application a 4 profils :

| Profil | Comment l'obtenir |
|---|---|
| Visiteur | Personne n'est connecté. |
| Utilisateur | S'inscrire sur `/register`. **Tout nouveau compte est « utilisateur »**, le formulaire ne permet pas de choisir autre chose. |
| Gestionnaire | Attribué par un administrateur, sur la page « Comptes ». |
| Administrateur | Attribué par un autre administrateur, sur la page « Comptes ». |

Le menu en haut de chaque page s'adapte au profil et indique le profil courant. Les droits sont vérifiés sur le serveur à chaque requête : cacher un lien ne protège rien.

| Page | Adresse | Visiteur | Utilisateur | Gestionnaire | Administrateur |
|---|---|:-:|:-:|:-:|:-:|
| Catalogue des produits (filtre par catégorie) et fiche d'un produit | `/products`, `/products/N` | ✔ | ✔ | ✔ | ✔ |
| Produits : créer, modifier | `/products/new`, `/products/N/edit` | | | ✔ | ✔ |
| Inscription, connexion | `/register`, `/login` | ✔ | | | |
| Mon profil : nom, e-mail, mot de passe (jamais le rôle) | `/profile` | | ✔ | ✔ | ✔ |
| Clients : liste (recherche, tri, pagination) et fiche | `/customers`, `/customers/N` | | ✔ | ✔ | ✔ |
| Clients : créer, modifier, supprimer | `/customers/new`, `/customers/N/edit` | | | ✔ | ✔ |
| Commandes : voir | `/orders`, `/orders/N` | | les siennes | toutes | toutes |
| Commandes : créer | `/orders/new` | | ✔ | ✔ | ✔ |
| Commandes : modifier les lignes (seulement si elle est « En cours ») | `/orders/N/edit` | | les siennes | toutes | toutes |
| Tableau de bord (chiffre d'affaires, ventes) | `/dashboard` | | | ✔ | ✔ |
| Comptes et rôles | `/accounts` | | | | ✔ |

Un visiteur qui ouvre une page protégée est renvoyé vers la connexion ; une personne connectée sans le droit voit la page « Accès refusé ». Le nouveau rôle d'un compte s'applique à sa prochaine connexion.

**Modifier une commande.** On peut changer les produits et les quantités, jamais le client. Une commande livrée ou annulée est figée (page « Modification impossible »). Le total n'est pas stocké : il est recalculé à partir des lignes, à l'écran pendant la saisie et sur le serveur à l'enregistrement. Les prix ne viennent jamais du formulaire : un produit déjà dans la commande garde le prix de la commande (même si le catalogue a changé depuis), un produit ajouté prend le prix du jour.

## Structure du projet

| Dossier ou fichier | Rôle |
|---|---|
| `public/index.php` | Seul point d'entrée web : reçoit toutes les requêtes |
| `app/config/routes.php` | Liste des routes (adresse → contrôleur) |
| `app/Controller/` | Les contrôleurs : reçoivent la requête et préparent la réponse |
| `app/Model/` | Les modèles : accès aux tables |
| `app/Middleware/` | Les vérifications avant une route (en-têtes de sécurité, droits) |
| `app/Utils/` | Classes d'aide : session et connexion (`Auth`), validation des formulaires, graphiques (`ChartBuilder`), mise en forme (`Format`) |
| `app/views/` | Les pages HTML (Twig) |
| `public/css/app.css`, `public/js/app.js`, `public/fonts/` | Feuille de style, comportements du navigateur (lignes de commande, bouton « Envoi en cours »), polices hébergées ici |
| `database/` | `schema.sql`, `seed.sql`, `init.php` : création de la base |
| `docs/` | Modèle de données, maquettes des écrans (`docs/maquettes/`), répartition du binôme, suivi d'avancement |
| `tests/` | Tests PHPUnit |

Le schéma de la base est expliqué dans [docs/modele-donnees.md](docs/modele-donnees.md).

## Tests et contrôle du code

```
composer test       # tests PHPUnit
composer analyse    # analyse statique PHPStan
composer check      # les deux à la suite
```

À lancer après chaque modification du code PHP, avant de pousser.

## Problèmes courants

| Problème | Solution |
|---|---|
| `composer` ou `php` : commande introuvable | Ajouter PHP (par exemple `C:\xampp\php`) et Composer au `PATH`, puis rouvrir le terminal |
| `could not find driver` | Activer `extension=pdo_sqlite` (et `extension=sqlite3`) dans `php.ini`, puis relancer |
| Erreur au chargement : fichier `config.php` introuvable | Refaire l'étape 3 de l'installation |
| `Failed to listen on localhost:8000` | Le port est pris : utiliser un autre port (voir Lancement) |
| La page `/posts` répond par une erreur 500 | C'est une page d'exemple du squelette Flight, hors projet. Elle a besoin de la table `posts` : `php runway migrate`. On peut l'ignorer. |
| `no such table` | La base n'est pas créée : lancer `php database/init.php` |

## Règles de travail

- Une branche par fonctionnalité (exemple : feature/clients-liste).
- Messages de commit clairs (exemple : feat: ajoute la liste des clients).
- git pull avant de commencer à travailler.

## Équipe

Binôme : mickaelah946 (ETU003932) et Hanitra-R (ETU004378).
