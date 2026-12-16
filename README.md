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

Réglage facultatif : `APP_URL` (dans `.env`) est l'adresse publique du site, par exemple `https://papeterie.exemple`. Les liens envoyés par e-mail (mot de passe oublié) commencent par cette adresse. Laissé vide, l'application prend celle de la requête, ce qui convient sur un poste de travail mais pas sur un vrai serveur (l'adresse de la requête vient du navigateur, donc d'un visiteur qui peut la falsifier).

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

## Envoi des e-mails

Le projet n'a pas de serveur de courrier : **aucun e-mail ne part vraiment**. Chaque message est écrit dans le fichier `app/log/mail.log` (classe `App\Utils\Mailer`). Ce fichier est créé au premier message ; il est ignoré par Git, car il contient les liens en clair : il ne doit jamais être publié.

Trois messages sont écrits ainsi :

| Message | Quand | Validité du lien |
|---|---|---|
| Lien « Mot de passe oublié » | demande sur `/forgot-password` | 1 heure |
| Lien de vérification de l'adresse | inscription (ou « Renvoyer le lien ») | 24 heures |
| Lien de confirmation d'une nouvelle adresse | changement d'adresse dans « Mon profil » | 24 heures |

Pour ouvrir un lien « reçu par e-mail » :

1. Faire l'action dans le navigateur (par exemple demander un nouveau mot de passe sur `/forgot-password`).
2. Ouvrir `app/log/mail.log` : le dernier message est à la fin du fichier. Copier le lien dans le navigateur. Sous Windows, `findstr "http" app\log\mail.log` affiche tous les liens.

Les liens commencent par `APP_URL` (voir l'étape 3 de l'installation) ; laissé vide, c'est l'adresse de la requête qui est utilisée. Pour envoyer de vrais e-mails plus tard, il suffit de remplacer le contenu de `send()` dans `app/Utils/Mailer.php` : le reste de l'application ne change pas.

## Mettre à jour une base existante

Une base créée avec une ancienne version du projet n'a pas toutes les tables. Chaque script de `database/` ci-dessous ajoute ce qui manque **sans perdre de données**, après une copie de sécurité dans `app/log/`. S'il n'y a rien à ajouter, il ne change rien. (`php database/init.php` repart de zéro et efface les données.)

Les lancer dans cet ordre, depuis la racine du projet :

| Commande | Ce qu'elle ajoute | À lancer si… |
|---|---|---|
| `php database/migrer-statuts.php` | passage à trois statuts (« Brouillon » et « Validée » deviennent « En cours ») | des commandes sont « Brouillon » ou « Validée » |
| `php database/migrer-historique.php` | la table `order_status_history` | cette table n'existe pas |
| `php database/migrer-journal.php` | la table `audit_log` | cette table n'existe pas |
| `php database/migrer-reinitialisation.php` | la table `password_resets` | cette table n'existe pas |
| `php database/migrer-verification.php` | la colonne `users.email_verified_at` et la table `email_verifications` ; les comptes déjà présents sont marqués vérifiés | cette colonne n'existe pas |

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
| Mot de passe oublié : demander le lien par e-mail | `/forgot-password` | ✔ | | | |
| Nouveau mot de passe (page ouverte avec le lien reçu par e-mail) | `/reset-password/<jeton>` | ✔ | | | |
| Mon adresse e-mail : état de la vérification et nouveau lien | `/verify-email` | | ✔ | ✔ | ✔ |
| Confirmation de l'adresse (page ouverte avec le lien reçu par e-mail) | `/verify-email/<jeton>` | ✔ | ✔ | ✔ | ✔ |
| Mon profil : nom, e-mail, mot de passe (jamais le rôle) | `/profile` | | ✔ | ✔ | ✔ |
| Clients : liste (recherche, tri, pagination) et fiche | `/customers`, `/customers/N` | | ✔ | ✔ | ✔ |
| Clients : créer, modifier, supprimer | `/customers/new`, `/customers/N/edit` | | | ✔ | ✔ |
| Commandes : voir | `/orders`, `/orders/N` | | les siennes | toutes | toutes |
| Commandes : créer (adresse e-mail vérifiée) | `/orders/new` | | ✔ | ✔ | ✔ |
| Commandes : modifier les lignes (seulement si elle est « En cours » ; adresse e-mail vérifiée) | `/orders/N/edit` | | les siennes | toutes | toutes |
| Commandes : changer le statut (marquer livrée, annuler ; adresse e-mail vérifiée) | boutons de `/orders/N` | | | ✔ | ✔ |
| Tableau de bord (commandes du jour et en attente, chiffre d'affaires, ventes) | `/dashboard` | | | ✔ | ✔ |
| Comptes et rôles | `/accounts` | | | | ✔ |
| Journal des actions sensibles (lecture seule) | `/admin/journal` | | | | ✔ |

Un visiteur qui ouvre une page protégée est renvoyé vers la connexion ; une personne connectée sans le droit voit la page « Accès refusé ». Le nouveau rôle d'un compte s'applique à sa prochaine connexion.

**Modifier une commande.** On peut changer les produits et les quantités, jamais le client. Seule une commande « En cours » se modifie : une commande livrée ou annulée est figée (page « Modification impossible »). Le total n'est pas stocké : il est recalculé à partir des lignes, à l'écran pendant la saisie et sur le serveur à l'enregistrement. Les prix ne viennent jamais du formulaire : un produit déjà dans la commande garde le prix de la commande (même si le catalogue a changé depuis), un produit ajouté prend le prix du jour.

**Statuts d'une commande.** Une commande a trois statuts : « En cours », « Livrée » et « Annulée ». Elle est créée « En cours ». Le gestionnaire ou l'administrateur la passe à « Livrée » ou à « Annulée » avec les boutons de la fiche. « Livrée » et « Annulée » sont définitifs. Le serveur refuse tout autre changement (message d'erreur, code 422), et une commande déjà changée par quelqu'un d'autre n'est pas écrasée (code 409). Un utilisateur ne voit pas ces boutons, et le serveur lui répond « Accès refusé » s'il envoie la demande quand même.

| Statut | Passage possible vers |
|---|---|
| En cours | Livrée, Annulée |
| Livrée | aucun |
| Annulée | aucun |

**Historique des statuts.** Chaque commande garde la trace de ses statuts dans la table `order_status_history` : une ligne à la création (« Commande créée par … »), puis une ligne à chaque changement (ancien statut, nouveau statut, personne, date et heure). Le changement de statut et sa ligne d'historique s'écrivent dans la même transaction : si l'un échoue, l'autre n'est pas écrit non plus. La fiche de la commande affiche l'historique, du plus ancien au plus récent. La base garde l'heure UTC ; la page l'affiche dans le fuseau de l'application (`APP_TIMEZONE` dans `.env`, UTC par défaut). Une ligne d'historique n'est jamais modifiée : elle disparaît seulement avec sa commande.

**Base créée avant l'historique.** Si votre base n'a pas la table `order_status_history`, lancez `php database/migrer-historique.php` : le script ajoute la table et une ligne « créée » pour chaque commande déjà présente, sans perdre de données, après une copie de sécurité dans `app/log/`. Pour une commande déjà livrée ou annulée, la date du changement n'a jamais été notée : elle n'est pas inventée, l'historique de cette commande commence à sa création. Si la table existe déjà, le script ne change rien. Si des commandes ont encore les anciens statuts, lancez d'abord `php database/migrer-statuts.php`.

**Journal des actions sensibles.** La table `audit_log` note qui a fait quoi, sur quoi, et quand, pour : une connexion échouée (personne n'est connecté ; le compte visé est noté s'il existe), un changement de rôle, une suppression logique (`delete_soft`) et une suppression définitive (`delete_hard`), d'un client ou d'un produit. Le changement ou la suppression et sa ligne de journal s'écrivent dans la même transaction : si l'un échoue, l'autre n'est pas écrit non plus. Le journal ne contient jamais de mot de passe, de jeton ni de contenu de formulaire : l'adresse e-mail tapée à la connexion est notée seulement si elle a la forme d'une adresse, et le mot de passe n'est jamais noté. Une ligne du journal n'est jamais modifiée.

**Écran du journal.** L'administrateur lit le journal sur `/admin/journal` (lien « Journal » du menu) : la ligne la plus récente en premier, 15 lignes par page, avec la date et l'heure dans le fuseau de l'application. On peut filtrer par action, par personne et par date (du… au…) ; les filtres se combinent et restent dans les liens de la pagination. Une date fausse ou un début après la fin donne un message, et la liste s'affiche sans filtre de date. Les autres profils voient la page « Accès refusé » (403), un visiteur est renvoyé vers la connexion. Cet écran est en lecture seule : on ne peut ni modifier ni effacer une ligne depuis le site.

**Base créée avant le journal.** Si votre base n'a pas la table `audit_log`, lancez `php database/migrer-journal.php` : le script ajoute la table (vide : ce qui s'est passé avant n'a pas été noté) après une copie de sécurité dans `app/log/`. Si la table existe déjà, le script ne change rien.

**Mot de passe oublié (demande du lien).** Sur `/login`, le lien « Mot de passe oublié ? » ouvre `/forgot-password`. La personne tape son adresse e-mail ; la page répond toujours la même chose (« Si un compte existe avec cette adresse… »), que le compte existe ou non, pour ne pas révéler quelles adresses ont un compte. Si le compte existe, l'application crée un jeton aléatoire de 64 caractères, valable 1 heure, et l'écrit dans le lien envoyé par e-mail. La table `password_resets` ne garde que l'empreinte SHA-256 du jeton, jamais le jeton. Un compte peut faire 3 demandes par heure ; les suivantes ne créent rien. Il n'y a pas de vrai serveur de courrier : les e-mails sont **écrits** dans `app/log/mail.log` (fichier ignoré par Git), où l'on copie le lien pour l'ouvrir. Une personne déjà connectée est renvoyée vers l'application.

**Nouveau mot de passe.** Le lien de l'e-mail ouvre `/reset-password/<jeton>`. Le serveur calcule l'empreinte du jeton reçu et la cherche dans `password_resets` : si le lien est inconnu, expiré (plus d'une heure) ou déjà utilisé, la page « Lien invalide » s'affiche (code 410) avec la raison. Sinon la personne choisit un mot de passe (mêmes règles que l'inscription : 8 caractères au moins, 72 octets au plus, différent de l'adresse e-mail, confirmation identique). Tant qu'une erreur reste à corriger, le lien n'est pas consommé. Quand le formulaire est valide, une seule transaction marque le lien « utilisé » (un `UPDATE` conditionnel : si le formulaire est envoyé deux fois en même temps, un seul envoi réussit), change le mot de passe et annule les autres liens non utilisés du compte. La personne n'est pas connectée automatiquement : elle est renvoyée vers `/login`. Les pages qui contiennent le jeton sont envoyées avec `Cache-Control: no-store` et `Referrer-Policy: no-referrer`. Limites connues : les sessions déjà ouvertes avec l'ancien mot de passe ne sont pas fermées (l'application ne garde pas la liste des sessions), et ces actions ne sont pas dans le journal des actions sensibles (la table `audit_log` n'accepte que quatre actions).

**Base créée avant le mot de passe oublié.** Si votre base n'a pas la table `password_resets`, lancez `php database/migrer-reinitialisation.php` : le script ajoute la table (vide) après une copie de sécurité dans `app/log/`. Si la table existe déjà, le script ne change rien.

**Vérification de l'adresse e-mail.** À l'inscription, l'application envoie (en réalité : écrit dans `app/log/mail.log`) un lien `/verify-email/<jeton>` valable **24 heures** ; le compte est créé et connecté même si l'e-mail n'a pas pu être écrit. Le jeton est aléatoire (64 caractères) et la table `email_verifications` ne garde que son empreinte SHA-256. **Ouvrir le lien n'écrit rien** : la page demande de cliquer sur « Confirmer mon adresse », pour qu'un antivirus ou un aperçu d'e-mail qui ouvre les liens à l'avance ne vérifie pas l'adresse à la place de la personne. À la confirmation, une seule transaction marque le lien « utilisé » (un `UPDATE` conditionnel : deux envois en même temps, un seul réussit), écrit `users.email_verified_at` pour l'adresse qui a reçu le lien, puis annule les autres liens du compte. Un lien expiré, déjà utilisé ou inconnu donne la page « Lien invalide » (code 410). La page `/verify-email` (lien « Vérifier mon adresse e-mail » sous le champ e-mail de « Mon profil ») dit si l'adresse est vérifiée et permet de demander un nouveau lien : 3 par heure et par compte, l'e-mail de l'inscription compris (le quatrième reçoit le code 429). Les pages qui contiennent le jeton sont envoyées avec `Cache-Control: no-store` et `Referrer-Policy: no-referrer`. Les comptes de démonstration sont déjà vérifiés.

**Accès avant la vérification.** Une personne dont l'adresse n'est pas vérifiée peut se connecter, consulter les produits, les clients et les commandes, et gérer son profil. En revanche elle ne peut ni **créer** ni **modifier** une commande, ni changer son statut : le serveur renvoie la page « Adresse e-mail à vérifier » (code 403), même si la requête est envoyée à la main. Un bandeau « Vérifiez votre adresse e-mail », avec un bouton « Renvoyer le lien », s'affiche sur les pages tant que l'adresse n'est pas vérifiée. L'état est relu dans la base à chaque requête : dès que le lien est confirmé, les commandes sont débloquées, sans nouvelle connexion. La règle vaut pour tous les rôles. Pourquoi bloquer les commandes plutôt que la connexion : une faute de frappe dans l'adresse ne doit pas empêcher d'entrer, mais une commande saisie par un compte dont l'adresse n'est à personne ne pourrait pas être suivie ni confirmée.

**Changer d'adresse e-mail.** Dans « Mon profil », le nom change tout de suite, mais **pas l'adresse** : un lien de confirmation est envoyé à la **nouvelle** adresse et l'ancienne reste utilisée (connexion, e-mails) tant que le lien n'est pas ouvert. La page de confirmation dit à quel compte la nouvelle adresse serait liée (nom et adresse actuelle) : une personne qui reçoit un lien qu'elle n'a pas demandé le voit, et il lui suffit de l'ignorer. À la confirmation, la nouvelle adresse remplace l'ancienne et est marquée vérifiée, et les autres liens du compte sont annulés. Si, entre-temps, une autre personne a pris cette adresse, rien ne change (code 409). Les liens de changement comptent dans la limite de 3 liens par heure. Le lien non confirmé expire au bout de 24 heures : l'ancienne adresse reste alors en place.

**Base créée avant la vérification de l'adresse.** Si votre base n'a pas la colonne `users.email_verified_at`, lancez `php database/migrer-verification.php` : le script ajoute la colonne et la table `email_verifications` (vide) après une copie de sécurité dans `app/log/`, et marque les comptes déjà présents comme vérifiés pour ne bloquer personne. Si tout existe déjà, le script ne change rien.

**Base créée avec les anciens statuts.** Si votre base a des commandes « Brouillon » ou « Validée » (version à quatre statuts), lancez `php database/migrer-statuts.php` : la base passe à trois statuts sans perdre de données (ces commandes deviennent « En cours »), après une copie de sécurité dans `app/log/`. Si la base a déjà trois statuts, le script ne change rien. `php database/init.php` repart de zéro, mais efface les données.

**Tableau de bord.** Deux tuiles donnent les chiffres du moment et ne suivent pas la période choisie : « Commandes du jour » compte les commandes créées aujourd'hui (le jour est celui du fuseau de l'application, `APP_TIMEZONE`, pas celui de l'heure UTC de la base) et « Commandes en attente » compte les commandes au statut « En cours », quelle que soit leur date, avec un lien vers la liste filtrée (`/orders?status=en_cours`). Les autres tuiles (chiffre d'affaires, commandes, clients) et les graphiques suivent la période choisie.

**Modèles.** Un modèle est une classe qui représente une table et garde les règles d'accès à cette table : le contrôleur ne les réécrit pas. `App\Model\Customer` (table `customers`) cherche un client non supprimé (`findActive`), en ajoute un (`add`), le modifie (`change`) et le supprime logiquement (`softDelete`). `App\Model\Product` (table `products`) cherche un produit non supprimé (`findActive`, ou `findWithCategory` avec le nom de sa catégorie pour la page du produit), en ajoute un (`add`) et le modifie (`change`). `App\Model\Order` (table `orders`) cherche une commande avec le nom de son client et de la personne qui l'a saisie (`findWithDetails`), donne son statut (`statusOf`), ajoute une commande (`add`) et change son statut (`changeStatus`) en partant de l'ancien statut : si quelqu'un l'a changé entre-temps, rien n'est écrit. `lockStatus` fait la même vérification avant de modifier les lignes d'une commande. Les lignes de commande et l'historique des statuts sont encore écrits par `OrderController`, dans la même transaction que le modèle. Les modèles `Customer` et `Product` ignorent les lignes supprimées. Tous n'écrivent que les colonnes d'un formulaire (`name`, `phone`, `email`, `address` pour un client ; `category_id`, `name`, `price`, `stock` pour un produit ; `customer_id`, `user_id`, `status` pour une commande), jamais `id`, `created_at` ni `deleted_at`. Les listes (recherche, tri, filtres, pagination) restent des requêtes SQL du contrôleur. Les modèles se testent sur une vraie base SQLite en mémoire (`tests/Unit/CustomerModelTest.php`, `ProductModelTest.php` et `OrderModelTest.php`).

## Tri, recherche et paramètres de l'adresse

Le tri, la recherche et le filtre se choisissent dans l'adresse (`?clé=valeur`). On peut donc copier le lien, recharger la page ou revenir en arrière sans perdre son choix. Tout se fait sur le serveur, sur **l'ensemble** des lignes (pas seulement la page affichée).

| Page | Paramètres | Exemple |
|---|---|---|
| Clients | `sort` : `name`, `phone`, `email`, `created` ; `dir` : `asc` ou `desc` ; `q` : recherche ; `page` | `/customers?q=lys&sort=name&dir=desc&page=2` |
| Commandes | `sort` : `id`, `date`, `customer`, `status`, `total` ; `dir` ; `q` : nom du client ou numéro ; `status` : `en_cours`, `livree`, `annulee` ; `from`, `to` : dates AAAA-MM-JJ ; `page` | `/orders?status=en_cours&from=2026-12-01&to=2026-12-07&sort=total&dir=desc` |
| Produits | `sort` : `category`, `name`, `price` ; `dir` ; `category` : numéro de catégorie | `/products?category=2&sort=price&dir=asc` |

- Dans les tableaux, on clique sur l'en-tête d'une colonne : un premier clic trie par ordre croissant, un second inverse le sens. La flèche indique la colonne triée. Sur la page des produits, ce sont les boutons « Trier par ».
- Un changement de tri revient à la page 1, mais garde la recherche et le filtre. La pagination garde le tri et la recherche.
- Les valeurs inconnues sont **ignorées** (jamais d'erreur) et le tri par défaut s'applique. Une seule exception : une date fausse ou un début après la fin dans les filtres des commandes donne un message, et la liste s'affiche sans filtre de date. Seules les colonnes de la liste ci-dessus sont acceptées : le texte reçu n'entre jamais dans la requête SQL (`App\Utils\Sorting`).
- Tri par défaut : clients du plus ancien au plus récent, commandes de la plus récente à la plus ancienne, produits par catégorie puis par nom. Les téléphones et e-mails vides passent toujours en dernier.
- La recherche des clients et des commandes se lance toute seule : 400 ms après la dernière touche (`DELAI_RECHERCHE` dans `public/js/app.js`), pas à chaque lettre. Si une autre touche arrive avant la fin de l'attente, l'attente repart à zéro. Le curseur revient dans le champ après le rechargement. Sans JavaScript, le bouton « Rechercher » (ou « Filtrer ») et la touche Entrée font la même chose. Le statut et les dates ne se lancent pas tout seuls : une date à moitié saisie n'est pas une date.
- Quand rien ne correspond, la page l'écrit (« Aucun client ne correspond à … ») et propose de revenir à la liste complète.
- Le tri par nom ne tient pas compte des majuscules, mais SQLite classe les lettres accentuées après le Z (« École » vient après « Rasoa »).

## Test avec beaucoup de données

`php database/test-volume.php 100000` crée une base à part (`app/log/test-volume.sqlite`, ignorée par Git, `database.sqlite` n'est jamais touchée) avec 100 000 commandes, leurs lignes et 2 000 clients. Le script chronomètre ensuite la page `/orders` : compter les résultats, puis lire une page de 10 commandes, avec plusieurs tris, filtres et recherches (chaque mesure est répétée 5 fois, on garde la plus courte). Il mesure deux fois : avec les index du schéma, puis avec deux index de plus (`orders(status)` et `orders(created_at)`).

- Compter les résultats d'un filtre prenait de l'ordre de 85 ms avec 100 000 commandes, à cause de la jointure avec les clients. Elle n'est plus faite que pour la recherche par nom : le même calcul prend de l'ordre de 4 ms.
- Les tris par total, par client ou par date et la dernière page restent les cas les plus lents : tout le tableau doit être trié avant d'en afficher dix lignes. La durée augmente à peu près comme le nombre de commandes.
- Les deux index de plus accélèrent certains filtres (dates, statut) mais en ralentissent d'autres (statut avec dates et recherche) : ils ne sont pas dans `schema.sql`.
- Les durées dépendent de l'ordinateur : lancer le script sur le vôtre pour avoir vos chiffres.

## Structure du projet

| Dossier ou fichier | Rôle |
|---|---|
| `public/index.php` | Seul point d'entrée web : reçoit toutes les requêtes |
| `app/config/routes.php` | Liste des routes (adresse → contrôleur) |
| `app/Controller/` | Les contrôleurs : reçoivent la requête et préparent la réponse |
| `app/Model/` | Les modèles : une classe par table, avec les règles d'accès à cette table (`Customer` : clients ; `Product` : produits ; `Order` : commandes ; `PasswordReset` : demandes de réinitialisation du mot de passe ; `EmailVerification` : liens de vérification de l'adresse ; `OneTimeToken` : le fonctionnement commun de ces deux tables de jetons) |
| `app/Middleware/` | Les vérifications avant une route (en-têtes de sécurité, droits, adresse e-mail vérifiée pour les commandes : `VerifiedEmailMiddleware`) |
| `app/Utils/` | Classes d'aide : session et connexion (`Auth`), journal des actions sensibles (`AuditLog`), e-mails simulés écrits dans `app/log/mail.log` (`Mailer`), jetons aléatoires et leur empreinte (`SecureToken`), envoi du lien de vérification (`EmailVerifier`), adresse vérifiée ou non (`EmailStatus`), adresse du site dans les liens (`SiteLink`), validation des formulaires, graphiques (`ChartBuilder`), mise en forme (`Format`), tri des listes (`Sorting`) |
| `app/views/` | Les pages HTML (Twig) |
| `public/css/app.css`, `public/js/app.js`, `public/fonts/` | Feuille de style, comportements du navigateur (lignes de commande, bouton « Envoi en cours », recherche avec délai), polices hébergées ici |
| `database/` | `schema.sql`, `seed.sql`, `init.php` : création de la base ; `migrer-statuts.php`, `migrer-historique.php`, `migrer-journal.php`, `migrer-reinitialisation.php`, `migrer-verification.php` : mise à jour d'une base existante sans perdre de données |
| `docs/` | Modèle de données, règles de validation des formulaires, maquettes des écrans (`docs/maquettes/`), répartition du binôme, suivi d'avancement |
| `tests/` | Tests PHPUnit |

Le schéma de la base est expliqué dans [docs/modele-donnees.md](docs/modele-donnees.md). La règle de suppression et des données liées est dans [docs/regles-donnees-liees.md](docs/regles-donnees-liees.md). Les règles de validation de chaque formulaire (champs, limites, messages d'erreur) sont dans [docs/regles-validation.md](docs/regles-validation.md) ; un test automatique vérifie que ce document reste exact quand le code change.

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
| `no such table` | La base n'est pas créée : lancer `php database/init.php` |
| `no such table: password_resets`, `no such column: email_verified_at` (ou une autre table manquante) | Base créée avec une ancienne version : voir « Mettre à jour une base existante » |
| Le lien « reçu par e-mail » est introuvable | Il est dans `app/log/mail.log` (voir « Envoi des e-mails ») |
| Le bandeau « Vérifiez votre adresse e-mail » ou une page ne change pas après une mise à jour du code | Vider le dossier `app/cache/twig` (cache des vues), puis recharger la page |

## Règles de travail

- Une branche par fonctionnalité (exemple : feature/clients-liste).
- Messages de commit clairs (exemple : feat: ajoute la liste des clients).
- git pull avant de commencer à travailler.

## Équipe

Binôme : mickaelah946 (ETU003932) et Hanitra-R (ETU004378).
