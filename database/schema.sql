-- schema.sql : structure de la base SQLite de la papeterie.
-- ATTENTION : ce script supprime puis recrée toutes les tables (les données sont perdues).

PRAGMA foreign_keys = ON;

-- On supprime d'abord les tables qui dépendent des autres.
DROP TABLE IF EXISTS audit_log;
DROP TABLE IF EXISTS password_resets;
DROP TABLE IF EXISTS email_verifications;
DROP TABLE IF EXISTS order_status_history;
DROP TABLE IF EXISTS order_lines;
DROP TABLE IF EXISTS orders;
DROP TABLE IF EXISTS products;
DROP TABLE IF EXISTS categories;
DROP TABLE IF EXISTS customers;
DROP TABLE IF EXISTS users;

-- Comptes de l'application. Le rôle "visiteur" n'est pas stocké (non connecté).
CREATE TABLE users (
    id            INTEGER PRIMARY KEY,
    name          TEXT NOT NULL,
    email         TEXT NOT NULL UNIQUE,
    password_hash TEXT NOT NULL,
    role          TEXT NOT NULL DEFAULT 'utilisateur'
                  CHECK (role IN ('utilisateur', 'gestionnaire', 'administrateur')),
    created_at    TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ', 'now')),
    -- Date à laquelle l'adresse e-mail du compte a été vérifiée (lien reçu par e-mail). Vide : adresse pas encore vérifiée.
    email_verified_at TEXT
);

-- Demandes de réinitialisation de mot de passe (« mot de passe oublié »).
-- On ne garde JAMAIS le jeton lui-même : seulement son empreinte SHA-256 (token_hash). Le jeton en clair n'existe que dans le lien
-- envoyé par e-mail. expires_at : 1 heure après la demande. used_at : rempli quand le lien est utilisé (il ne sert qu'une fois).
CREATE TABLE password_resets (
    id         INTEGER PRIMARY KEY,
    user_id    INTEGER NOT NULL REFERENCES users(id) ON DELETE RESTRICT,
    token_hash TEXT NOT NULL UNIQUE,
    expires_at TEXT NOT NULL,
    used_at    TEXT,
    created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ', 'now'))
);
CREATE INDEX idx_pwreset_user ON password_resets(user_id, created_at);

-- Vérification de l'adresse e-mail. Même principe que password_resets : seulement l'empreinte SHA-256 du jeton, jamais le jeton.
-- email : l'adresse que ce lien permet de vérifier. À l'inscription, c'est celle du compte ; lors d'un changement d'adresse,
-- c'est la NOUVELLE adresse (l'ancienne reste dans users.email jusqu'à la confirmation).
-- expires_at : 24 heures après la demande. used_at : rempli quand le lien est utilisé (il ne sert qu'une fois).
CREATE TABLE email_verifications (
    id         INTEGER PRIMARY KEY,
    user_id    INTEGER NOT NULL REFERENCES users(id) ON DELETE RESTRICT,
    email      TEXT NOT NULL,
    token_hash TEXT NOT NULL UNIQUE,
    expires_at TEXT NOT NULL,
    used_at    TEXT,
    created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ', 'now'))
);
CREATE INDEX idx_emailver_user ON email_verifications(user_id, created_at);

-- Clients. deleted_at reste NULL tant que le client n'est pas supprimé (suppression logique).
CREATE TABLE customers (
    id         INTEGER PRIMARY KEY,
    name       TEXT NOT NULL,
    phone      TEXT,
    email      TEXT,
    address    TEXT,
    created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ', 'now')),
    deleted_at TEXT
);

CREATE TABLE categories (
    id   INTEGER PRIMARY KEY,
    name TEXT NOT NULL UNIQUE
);

-- Produits. Le prix est un nombre entier (pas de décimales).
-- Le stock est un nombre entier, jamais négatif (0 = rupture de stock).
CREATE TABLE products (
    id          INTEGER PRIMARY KEY,
    category_id INTEGER NOT NULL REFERENCES categories(id) ON DELETE RESTRICT,
    name        TEXT NOT NULL,
    price       INTEGER NOT NULL CHECK (price >= 0),
    stock       INTEGER NOT NULL DEFAULT 0 CHECK (stock >= 0),
    created_at  TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ', 'now')),
    deleted_at  TEXT
);

-- Commandes. user_id = l'employé qui a saisi la commande.
-- Trois statuts : en_cours (la commande se modifie), puis livree ou annulee (statuts finaux).
-- Les changements permis sont dans App\Utils\OrderStatus (la base refuse seulement les valeurs inconnues).
CREATE TABLE orders (
    id          INTEGER PRIMARY KEY,
    customer_id INTEGER NOT NULL REFERENCES customers(id) ON DELETE RESTRICT,
    user_id     INTEGER NOT NULL REFERENCES users(id) ON DELETE RESTRICT,
    status      TEXT NOT NULL DEFAULT 'en_cours'
                CHECK (status IN ('en_cours', 'livree', 'annulee')),
    created_at  TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ', 'now'))
);

-- Lignes de commande. unit_price = prix du produit au moment de la commande.
-- CASCADE : si une commande est supprimée, ses lignes le sont aussi.
CREATE TABLE order_lines (
    id         INTEGER PRIMARY KEY,
    order_id   INTEGER NOT NULL REFERENCES orders(id) ON DELETE CASCADE,
    product_id INTEGER NOT NULL REFERENCES products(id) ON DELETE RESTRICT,
    quantity   INTEGER NOT NULL CHECK (quantity > 0),
    unit_price INTEGER NOT NULL CHECK (unit_price >= 0)
);

-- Historique des statuts d'une commande : une ligne à la création (from_status vide), puis une ligne à chaque changement.
-- user_id = la personne qui a fait le changement, changed_at = quand (heure UTC, comme created_at).
-- Rien n'est jamais modifié dans cette table ; ses lignes ne disparaissent qu'avec la commande (CASCADE).
CREATE TABLE order_status_history (
    id          INTEGER PRIMARY KEY,
    order_id    INTEGER NOT NULL REFERENCES orders(id) ON DELETE CASCADE,
    from_status TEXT CHECK (from_status IS NULL OR from_status IN ('en_cours', 'livree', 'annulee')),
    to_status   TEXT NOT NULL CHECK (to_status IN ('en_cours', 'livree', 'annulee')),
    user_id     INTEGER NOT NULL REFERENCES users(id) ON DELETE RESTRICT,
    changed_at  TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ', 'now'))
);
CREATE INDEX idx_history_order ON order_status_history(order_id);
CREATE INDEX idx_history_user  ON order_status_history(user_id);

-- Journal des actions sensibles (audit) : qui a fait quoi, sur quoi, et quand. Les lignes ne sont jamais modifiées.
-- user_id = la personne connectée qui a agi ; il reste vide pour une connexion échouée (personne n'est connecté).
-- target_type et target_id = l'élément touché (un compte, un client...). Pas de clé étrangère : la ligne du journal
-- doit rester même si l'élément est un jour supprimé pour de bon.
-- detail = une courte phrase écrite par l'application. Jamais de mot de passe, de jeton ni de contenu de formulaire.
-- Les listes d'actions et de cibles sont celles de App\Utils\AuditLog.
CREATE TABLE audit_log (
    id          INTEGER PRIMARY KEY,
    user_id     INTEGER REFERENCES users(id) ON DELETE RESTRICT,
    action      TEXT NOT NULL
                CHECK (action IN ('login_failed', 'role_changed', 'delete_soft', 'delete_hard')),
    target_type TEXT CHECK (target_type IS NULL OR target_type IN ('user', 'customer', 'product', 'order')),
    target_id   INTEGER,
    detail      TEXT,
    created_at  TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ', 'now'))
);
CREATE INDEX idx_audit_created ON audit_log(created_at);
CREATE INDEX idx_audit_action  ON audit_log(action);
CREATE INDEX idx_audit_user    ON audit_log(user_id);

-- Index sur les clés étrangères, pour accélérer les jointures.
CREATE INDEX idx_products_category ON products(category_id);
CREATE INDEX idx_orders_customer   ON orders(customer_id);
CREATE INDEX idx_orders_user       ON orders(user_id);
CREATE INDEX idx_lines_order       ON order_lines(order_id);
CREATE INDEX idx_lines_product     ON order_lines(product_id);