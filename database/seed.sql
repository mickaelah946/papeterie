-- seed.sql : données de démonstration (à exécuter après schema.sql).
-- Comptes de démonstration (NE PAS utiliser en production) :
--   admin@papeterie.test     mot de passe : Admin2026!
--   gestion@papeterie.test   mot de passe : Gestion2026!
--   employe@papeterie.test   mot de passe : Employe2026!

PRAGMA foreign_keys = ON;

-- Les trois comptes de démonstration ont déjà leur adresse vérifiée (email_verified_at) : on peut s'en servir tout de suite.
INSERT INTO users (id, name, email, password_hash, role, created_at, email_verified_at) VALUES
 (1, 'Admin Papeterie',   'admin@papeterie.test',   '$2y$10$lVJ4QF70S5MXWYAqMCgu5u1ODCipiW.P51ZkUU9Y.jUqqJ8qjwR5S', 'administrateur', '2026-12-01T08:00:00Z', '2026-12-01T08:00:00Z'),
 (2, 'Gestionnaire Test', 'gestion@papeterie.test', '$2y$10$hvAJWly1bp3T.ea0cd4n5uN2IVakulFM57.L5wx/Nz4YMnwYYb64u', 'gestionnaire',   '2026-12-01T08:05:00Z', '2026-12-01T08:05:00Z'),
 (3, 'Employe Test',      'employe@papeterie.test', '$2y$10$rdy/jjEzmgxlJ6vrDeYoLusFfGOCok2tYocwqrPHJ1GSkXDoV0Af.', 'utilisateur',    '2026-12-01T08:10:00Z', '2026-12-01T08:10:00Z');

INSERT INTO categories (id, name) VALUES
 (1, 'Cahiers'),
 (2, 'Stylos et crayons'),
 (3, 'Papier'),
 (4, 'Fournitures de bureau');

INSERT INTO products (id, category_id, name, price, stock, created_at, deleted_at) VALUES
 (1, 1, 'Cahier 96 pages',        1500, 120,  '2026-12-01T09:00:00Z', NULL),
 (2, 1, 'Cahier 200 pages',       3000,  80,  '2026-12-01T09:00:00Z', NULL),
 (3, 2, 'Stylo bleu',              500, 300,  '2026-12-01T09:00:00Z', NULL),
 (4, 2, 'Stylo noir',              500, 250,  '2026-12-01T09:00:00Z', NULL),
 (5, 2, 'Crayon HB',               300, 200,  '2026-12-01T09:00:00Z', NULL),
 (6, 3, 'Ramette papier A4',     18000,  40,  '2026-12-01T09:00:00Z', NULL),
 (7, 4, 'Agrafeuse',              8000,  12,  '2026-12-01T09:00:00Z', NULL),
 (8, 4, 'Classeur à levier',      3500,   0,  '2026-12-01T09:00:00Z', '2026-12-05T10:00:00Z');

INSERT INTO customers (id, name, phone, email, address, created_at, deleted_at) VALUES
 (1, 'École Les Lys',        '034 00 000 01', 'contact@leslys.test',   'Analakely, Antananarivo',  '2026-12-01T09:30:00Z', NULL),
 (2, 'Cabinet Rakoto',       '034 00 000 02', 'rakoto@cabinet.test',   'Antanimena, Antananarivo', '2026-12-01T09:35:00Z', NULL),
 (3, 'Rasoa Marie',          '034 00 000 03', NULL,                    'Ambohijatovo',             '2026-12-02T10:00:00Z', NULL),
 (4, 'Association Fihavanana','034 00 000 04','fihavanana@asso.test',  'Isotry',                   '2026-12-02T11:00:00Z', NULL),
 (5, 'Ancien client',        NULL,            NULL,                    NULL,                       '2026-12-01T09:40:00Z', '2026-12-06T09:00:00Z');

INSERT INTO orders (id, customer_id, user_id, status, created_at) VALUES
 (1, 1, 3, 'livree',   '2026-12-02T09:00:00Z'),
 (2, 2, 3, 'livree',   '2026-12-03T14:00:00Z'),
 (3, 1, 3, 'en_cours', '2026-12-05T08:30:00Z'),
 (4, 3, 2, 'en_cours', '2026-12-05T16:00:00Z'),
 (5, 4, 3, 'annulee',  '2026-12-06T10:00:00Z'),
 (6, 2, 3, 'en_cours', '2026-12-07T09:15:00Z');

-- Historique des statuts : la création de chaque commande, puis le changement des commandes livrées ou annulée.
INSERT INTO order_status_history (id, order_id, from_status, to_status, user_id, changed_at) VALUES
 (1, 1, NULL,       'en_cours', 3, '2026-12-02T09:00:00Z'),
 (2, 1, 'en_cours', 'livree',   2, '2026-12-02T15:00:00Z'),
 (3, 2, NULL,       'en_cours', 3, '2026-12-03T14:00:00Z'),
 (4, 2, 'en_cours', 'livree',   2, '2026-12-04T09:30:00Z'),
 (5, 3, NULL,       'en_cours', 3, '2026-12-05T08:30:00Z'),
 (6, 4, NULL,       'en_cours', 2, '2026-12-05T16:00:00Z'),
 (7, 5, NULL,       'en_cours', 3, '2026-12-06T10:00:00Z'),
 (8, 5, 'en_cours', 'annulee',  2, '2026-12-06T11:00:00Z'),
 (9, 6, NULL,       'en_cours', 3, '2026-12-07T09:15:00Z');

-- Journal des actions sensibles : un changement de rôle, deux connexions échouées, et les suppressions logiques ci-dessus.
INSERT INTO audit_log (id, user_id, action, target_type, target_id, detail, created_at) VALUES
 (1, 1,    'role_changed', 'user',     2,    'Compte « Gestionnaire Test » : de « utilisateur » à « gestionnaire »', '2026-12-01T08:06:00Z'),
 (2, NULL, 'login_failed', 'user',     3,    'E-mail saisi : employe@papeterie.test',                              '2026-12-03T07:50:00Z'),
 (3, NULL, 'login_failed', NULL,       NULL, 'E-mail saisi : inconnu@exemple.test',                                '2026-12-03T07:52:00Z'),
 (4, 2,    'delete_soft',  'product',  8,    'Produit « Classeur à levier »',                                      '2026-12-05T10:00:00Z'),
 (5, 2,    'delete_soft',  'customer', 5,    'Client « Ancien client »',                                           '2026-12-06T09:00:00Z');

INSERT INTO order_lines (id, order_id, product_id, quantity, unit_price) VALUES
 (1,  1, 1, 20, 1500),
 (2,  1, 3, 20,  500),
 (3,  2, 6,  2, 18000),
 (4,  2, 7,  1,  8000),
 (5,  3, 2, 10,  3000),
 (6,  3, 4, 10,  500),
 (7,  4, 5,  5,   300),
 (8,  4, 1,  2,  1500),
 (9,  5, 6,  1, 18000),
 (10, 6, 3,  6,   500),
 (11, 6, 1,  3,  1500);