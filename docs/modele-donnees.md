# Modèle de données de la papeterie

Proposition de départ, à valider par le binôme. Base : SQLite.

## Schéma

```mermaid
erDiagram
    CATEGORIES ||--o{ PRODUCTS : "contient"
    CUSTOMERS ||--o{ ORDERS : "passe"
    USERS ||--o{ ORDERS : "saisit"
    ORDERS ||--|{ ORDER_LINES : "contient"
    PRODUCTS ||--o{ ORDER_LINES : "apparait dans"
    ORDERS ||--|{ ORDER_STATUS_HISTORY : "garde la trace de ses statuts"
    USERS ||--o{ ORDER_STATUS_HISTORY : "change le statut"
    USERS ||--o{ AUDIT_LOG : "agit"
    USERS ||--o{ PASSWORD_RESETS : "demande un nouveau mot de passe"
    USERS ||--o{ EMAIL_VERIFICATIONS : "prouve son adresse e-mail"

    USERS {
        integer id PK
        text name
        text email UK
        text password_hash
        text role
        text created_at
        text email_verified_at
    }
    CUSTOMERS {
        integer id PK
        text name
        text phone
        text email
        text address
        text created_at
        text deleted_at
    }
    CATEGORIES {
        integer id PK
        text name UK
    }
    PRODUCTS {
        integer id PK
        integer category_id FK
        text name
        integer price
        integer stock
        text created_at
        text deleted_at
    }
    ORDERS {
        integer id PK
        integer customer_id FK
        integer user_id FK
        text status
        text created_at
    }
    ORDER_LINES {
        integer id PK
        integer order_id FK
        integer product_id FK
        integer quantity
        integer unit_price
    }
    ORDER_STATUS_HISTORY {
        integer id PK
        integer order_id FK
        text from_status
        text to_status
        integer user_id FK
        text changed_at
    }
    AUDIT_LOG {
        integer id PK
        integer user_id FK
        text action
        text target_type
        integer target_id
        text detail
        text created_at
    }
    PASSWORD_RESETS {
        integer id PK
        integer user_id FK
        text token_hash UK
        text expires_at
        text used_at
        text created_at
    }
    EMAIL_VERIFICATIONS {
        integer id PK
        integer user_id FK
        text email
        text token_hash UK
        text expires_at
        text used_at
        text created_at
    }
```

Ce schéma s'affiche automatiquement sur GitHub.

## Tables, colonnes et contraintes

### users (utilisateurs)

| Colonne | Type | Contraintes |
|---|---|---|
| id | INTEGER | clé primaire |
| name | TEXT | obligatoire |
| email | TEXT | obligatoire, unique |
| password_hash | TEXT | obligatoire (hash de `password_hash()`) |
| role | TEXT | obligatoire, valeur parmi `utilisateur`, `gestionnaire`, `administrateur`, défaut `utilisateur` |
| created_at | TEXT | obligatoire, date au format ISO 8601 |
| email_verified_at | TEXT | facultatif, date au format ISO 8601 (heure UTC) où l'adresse a été vérifiée ; vide tant qu'elle ne l'est pas |

Le rôle « visiteur » n'est pas stocké : un visiteur n'est pas connecté.

### customers (clients)

| Colonne | Type | Contraintes |
|---|---|---|
| id | INTEGER | clé primaire |
| name | TEXT | obligatoire |
| phone | TEXT | facultatif |
| email | TEXT | facultatif |
| address | TEXT | facultatif |
| created_at | TEXT | obligatoire |
| deleted_at | TEXT | vide tant que le client n'est pas supprimé (suppression logique) |

### categories (catégories)

| Colonne | Type | Contraintes |
|---|---|---|
| id | INTEGER | clé primaire |
| name | TEXT | obligatoire, unique |

### products (produits)

| Colonne | Type | Contraintes |
|---|---|---|
| id | INTEGER | clé primaire |
| category_id | INTEGER | obligatoire, clé étrangère vers categories |
| name | TEXT | obligatoire |
| price | INTEGER | obligatoire, supérieur ou égal à 0 |
| stock | INTEGER | obligatoire, défaut 0, supérieur ou égal à 0 |
| created_at | TEXT | obligatoire |
| deleted_at | TEXT | vide tant que le produit n'est pas supprimé (suppression logique) |

### orders (commandes)

| Colonne | Type | Contraintes |
|---|---|---|
| id | INTEGER | clé primaire |
| customer_id | INTEGER | obligatoire, clé étrangère vers customers, `RESTRICT` |
| user_id | INTEGER | obligatoire, clé étrangère vers users (qui a saisi la commande) |
| status | TEXT | obligatoire, défaut `en_cours`, trois valeurs permises : `en_cours`, `livree`, `annulee` (`CHECK`) |
| created_at | TEXT | obligatoire |

### order_lines (lignes de commande)

| Colonne | Type | Contraintes |
|---|---|---|
| id | INTEGER | clé primaire |
| order_id | INTEGER | obligatoire, clé étrangère vers orders, `CASCADE` |
| product_id | INTEGER | obligatoire, clé étrangère vers products, `RESTRICT` |
| quantity | INTEGER | obligatoire, supérieur à 0 |
| unit_price | INTEGER | obligatoire, supérieur ou égal à 0 (prix au moment de la commande) |

### order_status_history (historique des statuts d'une commande)

| Colonne | Type | Contraintes |
|---|---|---|
| id | INTEGER | clé primaire |
| order_id | INTEGER | obligatoire, clé étrangère vers orders, `CASCADE` |
| from_status | TEXT | vide pour la création de la commande, sinon un des trois statuts (`CHECK`) |
| to_status | TEXT | obligatoire, un des trois statuts (`CHECK`) |
| user_id | INTEGER | obligatoire, clé étrangère vers users, `RESTRICT` (la personne qui a fait le changement) |
| changed_at | TEXT | obligatoire, date au format ISO 8601 (heure UTC) |

### audit_log (journal des actions sensibles)

| Colonne | Type | Contraintes |
|---|---|---|
| id | INTEGER | clé primaire |
| user_id | INTEGER | facultatif, clé étrangère vers users, `RESTRICT` (la personne connectée qui a agi ; vide pour une connexion échouée) |
| action | TEXT | obligatoire, valeur parmi `login_failed`, `role_changed`, `delete_soft`, `delete_hard` (`CHECK`) |
| target_type | TEXT | facultatif, valeur parmi `user`, `customer`, `product`, `order` (`CHECK`) |
| target_id | INTEGER | facultatif, numéro de l'élément touché (pas de clé étrangère, voir plus bas) |
| detail | TEXT | facultatif, courte phrase écrite par l'application (200 caractères au plus) |
| created_at | TEXT | obligatoire, date au format ISO 8601 (heure UTC) |

### password_resets (demandes de réinitialisation du mot de passe)

| Colonne | Type | Contraintes |
|---|---|---|
| id | INTEGER | clé primaire |
| user_id | INTEGER | obligatoire, clé étrangère vers users, `RESTRICT` (le compte qui a demandé le lien) |
| token_hash | TEXT | obligatoire, unique : l'empreinte SHA-256 du jeton, jamais le jeton lui-même |
| expires_at | TEXT | obligatoire, date au format ISO 8601 (heure UTC) : 1 heure après la demande |
| used_at | TEXT | facultatif, date d'utilisation du lien (vide tant qu'il n'a pas servi) ; aussi remplie quand un changement de mot de passe annule les autres liens du compte |
| created_at | TEXT | obligatoire, date au format ISO 8601 (heure UTC) |

Un index sur (`user_id`, `created_at`) sert à compter les demandes récentes d'un compte.

### email_verifications (liens de vérification de l'adresse e-mail)

| Colonne | Type | Contraintes |
|---|---|---|
| id | INTEGER | clé primaire |
| user_id | INTEGER | obligatoire, clé étrangère vers users, `RESTRICT` (le compte dont l'adresse est à vérifier) |
| email | TEXT | obligatoire, l'adresse qui a reçu le lien (elle sert aussi à refuser un lien si l'adresse du compte a changé depuis) |
| token_hash | TEXT | obligatoire, unique : l'empreinte SHA-256 du jeton, jamais le jeton lui-même |
| expires_at | TEXT | obligatoire, date au format ISO 8601 (heure UTC) : 24 heures après la demande |
| used_at | TEXT | facultatif, date d'utilisation du lien (vide tant qu'il n'a pas servi) ; aussi remplie quand un autre lien du compte a servi |
| created_at | TEXT | obligatoire, date au format ISO 8601 (heure UTC) |

Un index sur (`user_id`, `created_at`) sert à compter les demandes de la dernière heure.

## Choix importants

- **Noms de tables au pluriel** (`orders`, pas `order`), car `ORDER` est un mot réservé du SQL.
- **Dates en TEXT au format ISO 8601** : SQLite n'a pas de type date.
- **Prix en nombres entiers** (INTEGER), pour éviter les arrondis des nombres décimaux.
- **Stock en nombre entier, jamais négatif** (`CHECK (stock >= 0)`) : la base refuse un stock négatif, même si le formulaire est contourné. Les valeurs de stock de `seed.sql` sont inventées, pour les tests. Point ouvert : le stock ne diminue pas automatiquement quand une commande est créée ; à confirmer avec l'enseignant. Attention : SQLite refuse un stock négatif mais accepte du texte (`abc`) dans une colonne `INTEGER` ; le formulaire doit donc vérifier que le stock (et le prix) est bien un nombre entier.
- **Statuts d'une commande** : trois statuts. Une commande est créée `en_cours`, puis le gestionnaire ou l'administrateur la passe à `livree` ou à `annulee` (seuls changements permis). `livree` et `annulee` sont finaux. La base refuse une valeur inconnue (`CHECK`) ; les changements permis sont vérifiés par le code (`App\Utils\OrderStatus`), avec un `UPDATE ... WHERE status = ancien statut` pour qu'une commande déjà changée par quelqu'un d'autre ne soit pas écrasée. Seule une commande `en_cours` se modifie. Une base créée avec l'ancienne version à quatre statuts se met à jour avec `php database/migrer-statuts.php`. Le stock ne change pas avec le statut (point ouvert, voir plus haut).
- **Historique des statuts** (`order_status_history`) : une ligne à la création d'une commande, puis une ligne à chaque changement, écrite dans la même transaction que le changement. Une ligne n'est jamais modifiée. Ses lignes disparaissent avec la commande (`CASCADE`) : c'est la seule exception à la règle `CASCADE` donnée plus bas.
- **Journal des actions sensibles** (`audit_log`) : qui a fait quoi, sur quoi, et quand, pour les connexions échouées, les changements de rôle et les suppressions. Le journal ne contient jamais de mot de passe, de jeton ni de contenu de formulaire : le champ `detail` est une phrase écrite par le code. La cible (`target_type`, `target_id`) n'a pas de clé étrangère : la ligne du journal doit rester même si l'élément est un jour supprimé pour de bon. La personne (`user_id`) a une clé étrangère `RESTRICT` : un compte qui a des lignes dans le journal ne peut pas être supprimé. Une base créée avant le journal se met à jour avec `php database/migrer-journal.php`.
- **Mot de passe oublié** (`password_resets`) : le lien envoyé contient un jeton aléatoire de 64 caractères ; la base ne garde que son empreinte SHA-256 (`token_hash`), pour qu'une copie de la base ne donne aucun lien utilisable. Le jeton vaut 1 heure (`expires_at`) et ne sert qu'une fois : `used_at` est écrit par un seul `UPDATE ... WHERE used_at IS NULL AND expires_at > maintenant`, dans la même transaction que le nouveau mot de passe, donc deux envois simultanés ne peuvent pas réussir tous les deux. Un compte fait 3 demandes par heure au plus. Les e-mails sont simulés : ils sont écrits dans `app/log/mail.log`, pas envoyés. Comme pour le journal, la clé étrangère vers `users` est `RESTRICT` : un compte qui a des demandes ne peut pas être supprimé. Une base créée avant cette table se met à jour avec `php database/migrer-reinitialisation.php`.
- **Vérification de l'adresse e-mail** (`users.email_verified_at` et `email_verifications`) : la même méthode que le mot de passe oublié (jeton de 64 caractères, empreinte SHA-256 seule en base, un seul `UPDATE` conditionnel dans la même transaction que l'écriture, e-mails simulés dans `app/log/mail.log`), mais le lien vaut 24 heures, parce qu'une personne peut ouvrir ses e-mails le lendemain. La colonne `email_verified_at` est la seule source de vérité : vide = adresse non vérifiée. La table garde l'adresse qui a reçu le lien : si l'adresse du compte change avant la confirmation, le vieux lien ne vérifie rien. Les comptes de démonstration (`seed.sql`) sont déjà vérifiés ; les comptes existants d'une ancienne base sont marqués vérifiés par `php database/migrer-verification.php`, pour que la mise à jour ne bloque personne. Clé étrangère `RESTRICT`, comme pour le journal.
- **Changement d'adresse** : `users.email` ne change qu'à la confirmation du lien envoyé à la nouvelle adresse (`email_verifications.email` ≠ `users.email`). Tant que le lien n'est pas confirmé, l'ancienne adresse reste dans `users` ; la demande en attente est la ligne la plus récente de `email_verifications`, non utilisée, non expirée, dont l'adresse diffère de celle du compte. À la confirmation, `users.email` et `email_verified_at` sont écrits dans la même transaction que `used_at`. La contrainte `UNIQUE` de `users.email` arrête le cas où l'adresse a été prise entre-temps.
- **Prix copié dans la ligne de commande** (`unit_price`) : si le prix du produit change plus tard, les anciennes commandes gardent leur montant.
- **Suppression logique** pour les clients et les produits (colonne `deleted_at`), pour garder l'historique des commandes.
- **`CASCADE`** seulement pour les lignes d'une commande ; `RESTRICT` ailleurs.
- **Clés étrangères** : à activer avec `PRAGMA foreign_keys = ON;` à chaque connexion.