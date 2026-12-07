# Maquettes de la papeterie

Maquettes des écrans principaux (étape 8). Pour les voir : ouvrir [index.html](index.html) dans un navigateur. Chaque écran est une page HTML autonome, sans installation ni serveur, et les liens entre les écrans fonctionnent.

## Les écrans

| Fichier | Écran | Dans l'application ? |
|---|---|---|
| [connexion.html](connexion.html) | Connexion | Oui |
| [inscription.html](inscription.html) | Inscription | Oui |
| [profils.html](profils.html) | Menus et droits des 4 profils | Non : le menu s'adapte au profil à construire |
| [clients-liste.html](clients-liste.html) | Liste des clients | Oui (recherche et tri : proposés) |
| [client-fiche.html](client-fiche.html) | Fiche d'un client | Oui (commandes du client : proposées) |
| [client-formulaire.html](client-formulaire.html) | Formulaire client, avec erreurs de validation | Oui |
| [etats.html](etats.html) | Succès, erreur, liste vide, chargement, confirmation de suppression, 403, 404, formulaire expiré | Oui, sauf l'indicateur de chargement |
| [produits.html](produits.html) | Catalogue des produits | Non |
| [commande.html](commande.html) | Nouvelle commande | Non |
| [tableau-de-bord.html](tableau-de-bord.html) | Tableau de bord | Non |
| [comptes.html](comptes.html) | Comptes et rôles (administrateur) | Non |

## Décisions de design

### Couleurs

| Rôle | Valeur |
|---|---|
| Fond de page | `#F5F6FA` |
| Cartes, en-tête | `#FFFFFF`, bordure `#DDE1EA` |
| Texte | `#1B2133` |
| Texte secondaire | `#5A6378` |
| Accent (bleu « encre ») : boutons, liens, graphiques | `#2A4BD7` |
| Accent clair (lien actif, badge de profil) | `#E8ECFC` |
| Succès | texte `#14633A` sur `#E4F4EA` |
| Erreur, suppression | texte `#A3201A` sur `#FDECEA`, bouton `#B3261E` |
| En cours, avertissement | texte `#7A4F00` sur `#FFF4DB` |

Les textes ont un contraste d'au moins 4,5:1 avec leur fond. Un statut n'est jamais indiqué par la couleur seule : il y a toujours un mot ou une icône.

### Polices

- **Space Grotesk** pour les titres et les gros chiffres.
- **Inter** pour tout le reste.

Elles se chargent depuis Google Fonts. Sans connexion internet, le navigateur utilise une police du système.

### Composants

- **En-tête :** logo, menu selon le profil, nom de l'utilisateur, badge du profil, bouton de déconnexion. Pour un visiteur : badge « visiteur » et boutons Connexion et Inscription.
- **Boutons :** principal (bleu), secondaire (bordure), danger (rouge), 44 px de haut au minimum.
- **Champs de formulaire :** étiquette au-dessus, bordure `#8791A5`, erreur en rouge avec le message sous le champ.
- **Messages :** succès (vert, icône coche) et erreur (rouge, icône triangle), avec les mêmes textes que l'application.
- **Tableaux :** en-têtes en gris, lignes séparées par un trait fin, pagination en bas.
- **Motif « cahier de classe » :** lignes bleues et marge rouge, sur la page de connexion et dans la liste vide.
- **Graphiques :** une seule couleur (l'accent), barres de 16 px, ligne de 2 px, valeurs écrites seulement aux points importants.

### Devise et données

Les prix sont en ariary (« Ar »), d'après les adresses du jeu de données. Les noms, les prix et les chiffres du tableau de bord viennent de `database/seed.sql` : 131 000 Ar de chiffre d'affaires (commandes annulées exclues), 6 commandes, 4 clients.

## Lien avec le code

Le fichier `app/views/layout.twig` utilise déjà des variables CSS (`--bg`, `--panel`, `--text`, `--muted`, `--accent`, `--border`). Adopter cette palette revient à changer leurs valeurs : fond `#F5F6FA`, cartes `#FFFFFF`, texte `#1B2133`, texte secondaire `#5A6378`, accent `#2A4BD7`, bordure `#DDE1EA`.
