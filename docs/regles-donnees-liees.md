# Suppression et données liées

Ce document décrit ce qui arrive quand on supprime un client ou un produit, et ce que deviennent les commandes qui s'y rapportent.

## Deux sortes de suppression

| | Suppression normale (logique) | Suppression définitive |
|---|---|---|
| Qui | Gestionnaire et administrateur | **Administrateur seulement** |
| Ce qui se passe | `deleted_at` reçoit la date (ISO 8601) ; la ligne reste en base | `DELETE` : la ligne est effacée pour toujours |
| Où | Page de confirmation `/customers/N/delete` ou `/products/N/delete` | Bouton « Supprimer définitivement » sur la même page de confirmation, visible seulement de l'administrateur |
| Routes | `POST /customers/N/delete`, `POST /products/N/delete` (groupe `ManagerMiddleware`) | `POST /customers/N/purge`, `POST /products/N/purge` (groupe `AdminMiddleware`) |
| Protection | Jeton CSRF, rôle vérifié sur le serveur | Jeton CSRF, rôle vérifié sur le serveur (un gestionnaire reçoit 403 en tapant l'adresse) |
| Effet sur les listes | Le client ou le produit disparaît des listes, des recherches et des compteurs | La ligne n'existe plus |

## Règle choisie pour les données liées : blocage

| Élément | Lié à | Suppression logique | Suppression définitive |
|---|---|---|---|
| Client | Commandes (`orders.customer_id`) | Permise. Les commandes restent, avec leur client. | **Refusée (409)** tant qu'une commande existe pour ce client. |
| Produit | Lignes de commande (`order_lines.product_id`) | Permise. Les lignes gardent le produit et le prix unitaire de l'époque. | **Refusée (409)** tant qu'une ligne de commande utilise ce produit. |
| Commande | Lignes (`order_lines.order_id`) | (pas de suppression de commande : elle s'annule) | Les lignes partent avec la commande (`ON DELETE CASCADE`). |

Pourquoi le blocage plutôt que la cascade : effacer un client ou un produit en cascade effacerait des commandes, donc le chiffre d'affaires passé et l'historique. La cascade n'est utilisée que pour les lignes d'une commande, qui n'ont aucun sens sans elle.

Deux protections se complètent :

1. le contrôleur compte d'abord les commandes (ou les lignes) liées et affiche un message clair avec le code 409 ;
2. la base refuse aussi l'effacement (`ON DELETE RESTRICT`, avec `PRAGMA foreign_keys = ON`), au cas où une commande serait créée entre le comptage et l'effacement. Le contrôleur attrape alors l'erreur et affiche le même message.

Conséquence pratique : une suppression définitive ne réussit que pour un client ou un produit jamais utilisé (par exemple créé par erreur).

## Limite connue

Un élément déjà supprimé logiquement n'a plus de page : on ne peut donc pas le supprimer définitivement ensuite. Il faudrait un écran « corbeille » (niveau 3, partie 2). Aujourd'hui, la suppression définitive se choisit depuis la page de confirmation d'un élément encore visible.

## Vérification

- Tests automatiques : `CustomerControllerTest` et `ProductControllerTest` (suppression logique, suppression définitive, blocage 409, jeton faux, élément inconnu).
- Base SQLite : la suppression du client n° 1 ou du produit n° 1 des données de démonstration est refusée (`FOREIGN KEY constraint failed`) ; un client sans commande s'efface.
