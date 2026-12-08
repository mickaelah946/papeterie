# Règles de validation des formulaires

Ce document liste, formulaire par formulaire, ce que le serveur accepte ou refuse et le message affiché. Il couvre les formulaires des **clients**, des **commandes**, de la **période du tableau de bord**, des **filtres de la liste des commandes**, du **changement de rôle** et de la **connexion**. Les formulaires des produits, du profil et de l'inscription sont décrits dans la section « À compléter ».

Les messages ci-dessous sont les textes exacts du code. Un test automatique (`tests/Unit/RulesDocumentTest.php`) échoue si un message du code n'est plus dans ce document.

## Principes communs

| Sujet | Règle |
|---|---|
| Qui décide | Le **serveur**. Les attributs du navigateur (`required`, `maxlength`, `type="email"`, `min`, `max`) ne sont qu'une aide : on peut les contourner, donc chaque règle est revérifiée côté serveur. |
| Serveur au moins aussi strict | Chaque règle du navigateur existe aussi côté serveur, et le serveur en ajoute (format du téléphone, adresse e-mail valide, nombre entier, 50 lignes au plus, produit existant…). |
| Texte reçu | Les espaces au début et à la fin sont retirés. Une valeur qui n'est pas un texte (par exemple un tableau envoyé à la main) est traitée comme vide. |
| Erreur de saisie | La page est affichée à nouveau avec le code **422**, un bandeau en haut (« Le formulaire contient des erreurs… ») et le message **sous le champ concerné**. |
| Champ en erreur | Il est entouré en rouge, signalé aux lecteurs d'écran (`aria-invalid`), relié à son message (`aria-describedby`), et le curseur se place sur le premier champ en erreur. |
| Saisie conservée | Les valeurs envoyées sont remises dans le formulaire. Seule exception : le mot de passe n'est jamais renvoyé dans la page. |
| Formulaire expiré | Jeton CSRF absent ou faux : code **403**, message « Le formulaire a expiré. Veuillez le renvoyer. » et rien n'est enregistré. |
| Double envoi | À l'envoi, le bouton est désactivé et affiche « Envoi en cours… » ; un second envoi est bloqué tant que le premier n'est pas terminé. Sans JavaScript, cette protection n'existe pas. |

## Tableau récapitulatif

| Formulaire | Règles de validation | Message d'erreur affiché |
|---|---|---|
| Client (création et modification) | Nom : obligatoire, 100 caractères au plus. Téléphone : facultatif, chiffres, espaces, `+ ( ) . -` seulement, au moins 6 chiffres, 20 caractères au plus. E-mail : facultatif, adresse valide, 150 caractères au plus. Adresse : facultative, 255 caractères au plus. | Sous chaque champ : « Le nom est obligatoire. », « Le nom ne doit pas dépasser 100 caractères. », « Téléphone invalide : chiffres, espaces, +, -, . et parenthèses (au moins 6 chiffres, 20 caractères au plus). », « L'e-mail ne doit pas dépasser 150 caractères. », « L'adresse e-mail n'est pas valide. », « L'adresse ne doit pas dépasser 255 caractères. » |
| Commande (création et modification) | Client : obligatoire et existant (création seulement, non modifiable ensuite). Au moins une ligne, 50 lignes au plus. Chaque ligne : produit existant, quantité entière de 1 à 9999. Le même produit sur plusieurs lignes : quantités additionnées, 9999 au plus. Le prix n'est jamais lu dans le formulaire. | « Choisissez un client. » sous le client ; « Ajoutez au moins une ligne à la commande. » et « Une commande ne peut pas dépasser 50 lignes. » au-dessus du tableau ; « Produit introuvable. » sous le produit ; « Quantité : un nombre entier de 1 à 9999. » et « Quantité totale de ce produit trop grande (9999 au plus). » sous la quantité |
| Période du tableau de bord | Deux dates réelles au format AAAA-MM-JJ, début avant fin ou égal, 366 jours au plus dates comprises. | « Les deux dates doivent être des dates valides. », « La date de début doit être avant la date de fin. », « La période ne peut pas dépasser 366 jours. » sous le formulaire |
| Filtres de la liste des commandes | Recherche : 100 caractères au plus (nom du client ou numéro de commande). Statut : l'un des trois statuts, une autre valeur est ignorée. Dates : deux dates réelles AAAA-MM-JJ, chacune facultative, début avant fin ou égal. | « Une date n'est pas valide (AAAA-MM-JJ). Le filtre par date n'est pas appliqué. », « La date de début doit être avant la date de fin. Le filtre par date n'est pas appliqué. » au-dessus de la liste |
| Changement de rôle (comptes) | Compte existant, rôle parmi utilisateur, gestionnaire, administrateur, jamais son propre compte. | « Rôle inconnu. », « Vous ne pouvez pas changer votre propre rôle. » |
| Connexion | E-mail et mot de passe obligatoires ; un e-mail inconnu et un mot de passe faux donnent le même message. | « Saisissez votre adresse e-mail et votre mot de passe. », « Adresse e-mail ou mot de passe incorrect. » |

## Détail : clients

Pages `/customers/new` (création) et `/customers/N/edit` (modification), mêmes règles. Un client supprimé ou inconnu donne une page 404.

| Champ | Règles côté serveur | Message d'erreur | Aide du navigateur |
|---|---|---|---|
| Nom | Obligatoire. 100 caractères au plus (des caractères, pas des octets : « é » compte pour 1). | « Le nom est obligatoire. »<br>« Le nom ne doit pas dépasser 100 caractères. » | `required`, `maxlength="100"` |
| Téléphone | Facultatif. Uniquement chiffres, espaces, `+`, `(`, `)`, `.`, `-`. Au moins 6 chiffres. 20 caractères au plus. | « Téléphone invalide : chiffres, espaces, +, -, . et parenthèses (au moins 6 chiffres, 20 caractères au plus). » | `type="tel"`, `maxlength="20"` |
| E-mail | Facultatif. 150 caractères au plus. Adresse valide (`nom@domaine.exemple`). | « L'e-mail ne doit pas dépasser 150 caractères. »<br>« L'adresse e-mail n'est pas valide. » | `type="email"`, `maxlength="150"` |
| Adresse | Facultative. 255 caractères au plus. | « L'adresse ne doit pas dépasser 255 caractères. » | `maxlength="255"` |

Un champ facultatif laissé vide est enregistré comme « non renseigné » (pas comme un texte vide). Le bandeau en haut de page dit : « Le formulaire contient des erreurs. Corrigez les champs signalés. »

## Détail : commandes

Pages `/orders/new` (création) et `/orders/N/edit` (modification des lignes). Une commande qui n'est plus « en cours » ne se modifie pas : code **403** et page « Modification impossible ». La commande d'un autre utilisateur donne une page 404.

| Champ | Règles côté serveur | Message d'erreur (où il s'affiche) | Aide du navigateur |
|---|---|---|---|
| Client | Création : obligatoire, client existant et non supprimé. Modification : le client ne change pas, la valeur envoyée est ignorée. | « Choisissez un client. » (sous la liste des clients) | `required` |
| Lignes | Au moins une ligne avec un produit (une ligne sans produit est ignorée). 50 lignes au plus. | « Ajoutez au moins une ligne à la commande. »<br>« Une commande ne peut pas dépasser 50 lignes. » (au-dessus du tableau) | Bouton « Ajouter une ligne » (sans limite : le serveur est plus strict) |
| Produit (une fois par ligne) | Produit existant et non supprimé. En modification, un produit déjà dans la commande reste accepté même s'il a été retiré du catalogue. | « Produit introuvable. » (sous le produit de la ligne) | Liste déroulante |
| Quantité (une fois par ligne) | Nombre entier de 1 à 9999 (chiffres seulement : pas de décimale, de signe ni de texte). Le même produit sur plusieurs lignes : les quantités s'additionnent, le total doit rester à 9999 au plus. | « Quantité : un nombre entier de 1 à 9999. »<br>« Quantité totale de ce produit trop grande (9999 au plus). » (sous la quantité de la ligne) | `type="number"`, `min="1"`, `max="9999"` |
| Prix | Jamais lu dans le formulaire : il vient de la base (prix du jour, ou prix de la commande pour un produit déjà commandé). | Aucun | Aucun (affiché pour information) |

Le bandeau en haut de page dit : « La commande contient des erreurs. Corrigez les éléments signalés. » En cas d'erreur, les produits et quantités saisis sont conservés ; les prix et les totaux sont recalculés avec les prix de la base.

## Détail : période du tableau de bord

Formulaire en `GET` : `/dashboard?from=2026-12-01&to=2026-12-07`.

| Champ | Règles côté serveur | Message d'erreur | Aide du navigateur |
|---|---|---|---|
| Du, Au | Dates réelles au format AAAA-MM-JJ (le 31 février est refusé). Début avant la fin ou égal. 366 jours au plus, dates comprises. | « Les deux dates doivent être des dates valides. »<br>« La date de début doit être avant la date de fin. »<br>« La période ne peut pas dépasser 366 jours. » (sous le formulaire) | `type="date"`, `required` |

Quand la période est refusée, les chiffres affichent la période par défaut (du 1er du mois à aujourd'hui), mais les deux champs gardent ce qui a été saisi.

## Détail : filtres de la liste des commandes

Formulaire en `GET` : `/orders?q=Rakoto&status=livree&from=2026-12-01&to=2026-12-07`. Un utilisateur ne trouve que ses propres commandes, quels que soient les filtres. Les filtres se combinent (ils s'ajoutent) et se gardent dans l'adresse avec le tri et la page.

| Champ | Règles côté serveur | Message d'erreur | Aide du navigateur |
|---|---|---|---|
| Recherche | Facultative. 100 caractères au plus (le reste est coupé). Cherche dans le nom du client ; un nombre (`12` ou `#12`) trouve aussi la commande n° 12. `%` et `_` sont des caractères ordinaires. | Aucun | `type="search"`, `maxlength="100"` |
| Statut | Facultatif. `en_cours`, `livree` ou `annulee`. Toute autre valeur est ignorée (pas de message). | Aucun | Liste déroulante fermée |
| Du, Au | Facultatives, une seule suffit. Dates réelles au format AAAA-MM-JJ (le 31 février est refusé), jour de début et jour de fin compris. Début avant la fin ou égal. | « Une date n'est pas valide (AAAA-MM-JJ). Le filtre par date n'est pas appliqué. »<br>« La date de début doit être avant la date de fin. Le filtre par date n'est pas appliqué. » (au-dessus de la liste) | `type="date"` |

Quand une date est refusée, la liste est affichée sans filtre de date (les autres filtres restent appliqués) et les champs gardent ce qui a été saisi. Quand rien ne correspond, la page écrit « Aucune commande ne correspond aux filtres choisis. » et propose « Effacer les filtres ». Aucune valeur reçue n'entre dans la requête SQL : le texte des conditions est écrit dans `App\Utils\OrderFilter` et les valeurs sont des paramètres liés.

## Détail : changement de rôle

Page `/accounts`, réservée à l'administrateur. Un compte inconnu donne une page 404.

| Champ | Règles côté serveur | Message d'erreur | Aide du navigateur |
|---|---|---|---|
| Rôle | Un des trois rôles : utilisateur, gestionnaire, administrateur. On ne change pas son propre rôle. | « Rôle inconnu. » (code 422)<br>« Vous ne pouvez pas changer votre propre rôle. » (code 403) | Liste déroulante fermée ; la liste de son propre compte est désactivée |

## Détail : connexion

| Champ | Règles côté serveur | Message d'erreur | Aide du navigateur |
|---|---|---|---|
| E-mail | Obligatoire. La casse est ignorée. | « Saisissez votre adresse e-mail et votre mot de passe. » (code 422) | `type="email"`, `required`, `maxlength="150"` |
| Mot de passe | Obligatoire. | idem | `type="password"`, `required` |
| Les deux ensemble | Un e-mail inconnu et un mot de passe faux donnent le même message, pour ne pas révéler si un compte existe. | « Adresse e-mail ou mot de passe incorrect. » (code 401) | Aucun |

Après une erreur, l'e-mail est conservé dans le champ, jamais le mot de passe.

## Autres messages

| Situation | Message | Code |
|---|---|---|
| Jeton de formulaire absent ou faux (clients, commandes, comptes, connexion) | « Le formulaire a expiré. Veuillez le renvoyer. » | 403 |
| Confirmation de suppression d'un client avec un jeton faux | « Le formulaire a expiré. Veuillez confirmer à nouveau. » | 403 |

## À compléter

Les formulaires du **produit**, du **profil** et de l'**inscription** (étape 4 du binôme) suivent le même modèle : une ligne par champ avec ses règles et son message. Ils seront ajoutés à ce document avec la même vérification automatique.
