# Charte graphique de la papeterie

Une page, pour garder le même style partout. Les valeurs viennent de `public/css/app.css` (variables `:root`) et des maquettes (`docs/maquettes/`).

## Logo et ton

- **Logo :** une icône de cahier (rectangle avec marge et deux lignes) suivie du mot « Papeterie », dans l'en-tête (`layout.twig`). L'icône prend la couleur d'accent.
- **Ton des messages :** court, au « vous », sans jargon technique. On dit ce qui s'est passé et ce que la personne peut faire. Exemples : « Aucun client pour le moment. », « Adresse e-mail ou mot de passe incorrect. ». Une erreur inattendue n'affiche jamais de détail technique (page `errors/500.twig`).

## Couleurs

| Rôle | Variable | Valeur |
|---|---|---|
| Couleur principale (boutons, liens, graphiques) | `--accent` | `#2A4BD7` |
| Couleur principale au survol | `--accent-dark` | `#1F3AA8` |
| Couleur d'accent clair (lien actif, badge) | `--accent-soft` | `#E8ECFC` |
| Fond de page | `--bg` | `#F5F6FA` |
| Cartes et en-tête | `--panel` | `#FFFFFF` |
| Texte | `--text` | `#1B2133` |
| Texte secondaire | `--muted` | `#5A6378` |
| Succès | `--ok-text` sur `--ok-bg` | `#14633A` sur `#E4F4EA` |
| Erreur | `--err-text` sur `--err-bg` | `#A3201A` sur `#FDECEA` |
| Suppression | `--danger` | `#B3261E` |
| Avertissement | `--warn-text` sur `--warn-bg` | `#7A4F00` sur `#FFF4DB` |

Un statut n'est jamais indiqué par la couleur seule : il y a toujours un mot ou une icône. Le contraste est vérifié par le test `tests/Unit/ContrastTest.php` (4,5:1 au moins pour le texte, 3:1 pour la bordure d'un champ).

## Polices

- **Space Grotesk** pour les titres et les gros chiffres.
- **Inter** pour le reste. Les deux sont hébergées dans `public/fonts/`.

## Composants

**Boutons : trois niveaux au maximum.**

| Niveau | Classe | Usage |
|---|---|---|
| 1. Principal | `.btn` | L'action principale de la page (enregistrer, créer, filtrer) |
| 2. Secondaire | `.btn--secondary` | Annuler, retour, actions moins importantes |
| 3. Danger | `.btn--danger-outline` pour ouvrir une suppression, `.btn--danger` pour la confirmer | Tout ce qui supprime ou annule |

Le niveau « danger » a deux intensités : le contour mène à la page de confirmation, le bouton plein confirme. Tous les boutons font 44 px de haut au moins (`.btn--small` : 40 px).

**Champs :** étiquette au-dessus, bordure `--field-border`, message d'erreur sous le champ avec `aria-invalid` et `aria-describedby`.

**Tableaux :** en-têtes en gris, lignes séparées par un trait fin, tri par clic sur l'en-tête, pagination en bas. Le tableau défile sur le côté sur un petit écran (`.table-wrap`).

**Messages :** succès (vert, icône coche) et erreur (rouge, icône triangle).

## Affichage sur téléphone

La balise `viewport` est dans `layout.twig`. Sous 640 px de large, les marges passent à 16 px. Les tableaux défilent horizontalement au lieu de déborder de la page.