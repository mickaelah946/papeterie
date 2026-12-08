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

    USERS {
        integer id PK
        text name
        text email UK
        text password_hash
        text role
        text created_at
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

## Choix importants

- **Noms de tables au pluriel** (`orders`, pas `order`), car `ORDER` est un mot réservé du SQL.
- **Dates en TEXT au format ISO 8601** : SQLite n'a pas de type date.
- **Prix en nombres entiers** (INTEGER), pour éviter les arrondis des nombres décimaux.
- **Stock en nombre entier, jamais négatif** (`CHECK (stock >= 0)`) : la base refuse un stock négatif, même si le formulaire est contourné. Les valeurs de stock de `seed.sql` sont inventées, pour les tests. Point ouvert : le stock ne diminue pas automatiquement quand une commande est créée ; à confirmer avec l'enseignant. Attention : SQLite refuse un stock négatif mais accepte du texte (`abc`) dans une colonne `INTEGER` ; le formulaire doit donc vérifier que le stock (et le prix) est bien un nombre entier.
- **Statuts d'une commande** : trois statuts. Une commande est créée `en_cours`, puis le gestionnaire ou l'administrateur la passe à `livree` ou à `annulee` (seuls changements permis). `livree` et `annulee` sont finaux. La base refuse une valeur inconnue (`CHECK`) ; les changements permis sont vérifiés par le code (`App\Utils\OrderStatus`), avec un `UPDATE ... WHERE status = ancien statut` pour qu'une commande déjà changée par quelqu'un d'autre ne soit pas écrasée. Seule une commande `en_cours` se modifie. Une base créée avec l'ancienne version à quatre statuts se met à jour avec `php database/migrer-statuts.php`. Le stock ne change pas avec le statut (point ouvert, voir plus haut).
- **Prix copié dans la ligne de commande** (`unit_price`) : si le prix du produit change plus tard, les anciennes commandes gardent leur montant.
- **Suppression logique** pour les clients et les produits (colonne `deleted_at`), pour garder l'historique des commandes.
- **`CASCADE`** seulement pour les lignes d'une commande ; `RESTRICT` ailleurs.
- **Clés étrangères** : à activer avec `PRAGMA foreign_keys = ON;` à chaque connexion.