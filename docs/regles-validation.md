# Règles de validation des formulaires

Ce document liste, formulaire par formulaire, ce que le serveur accepte ou refuse et le message affiché. Il couvre les formulaires des **clients**, des **commandes**, de la **période du tableau de bord**, des **filtres de la liste des commandes**, du **changement de rôle**, de la **connexion** et du **mot de passe oublié**. Les formulaires des produits, de l'inscription et du profil sont décrits dans la section « Détail : produit, inscription et profil ».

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
| Mot de passe oublié (demande du lien) | E-mail : obligatoire, adresse valide, 150 caractères au plus. Quand l'adresse est valable, la réponse est la même que le compte existe ou non. | « L'adresse e-mail est obligatoire. », « L'e-mail ne doit pas dépasser 150 caractères. », « L'adresse e-mail n'est pas valide. » sous le champ |
| Mot de passe oublié (nouveau mot de passe) | Lien reçu par e-mail : connu, pas expiré (1 heure), jamais utilisé. Mot de passe : obligatoire, 8 caractères au moins, 72 octets au plus, différent de l'adresse e-mail ; confirmation identique. | « Le mot de passe est obligatoire. », « Le mot de passe doit contenir au moins 8 caractères. », « Le mot de passe est trop long (72 octets au plus). », « Le mot de passe ne doit pas être identique à l'adresse e-mail. », « Les deux mots de passe ne sont pas identiques. » sous le champ ; lien refusé : page « Lien invalide » (code 410) |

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

## Détail : mot de passe oublié

Page `/forgot-password`, réservée aux visiteurs : une personne déjà connectée est renvoyée vers l'application (elle change son mot de passe depuis son profil).

| Champ | Règles côté serveur | Message d'erreur | Aide du navigateur |
|---|---|---|---|
| E-mail | Obligatoire. 150 caractères au plus. Adresse valide. La casse et les espaces autour sont ignorés. | « L'adresse e-mail est obligatoire. » (code 422)<br>« L'e-mail ne doit pas dépasser 150 caractères. »<br>« L'adresse e-mail n'est pas valide. » | `type="email"`, `required`, `maxlength="150"` |

Quand l'adresse est valable, la page répond toujours la même chose et renvoie vers la connexion : « Si un compte existe avec cette adresse, un lien de réinitialisation vient d'être envoyé. Il est valable 1 heure. » Elle ne dit jamais si un compte existe : un compte inconnu, un compte qui existe et un compte qui a atteint la limite de demandes reçoivent exactement le même message.

Limite : 3 demandes par heure et par compte. Les suivantes ne créent rien et n'envoient rien, sans message différent. Le lien contient un jeton aléatoire de 64 caractères, valable 1 heure ; la base ne garde que son empreinte SHA-256, jamais le jeton.

### Page du nouveau mot de passe

Page `/reset-password/<jeton>`, ouverte avec le lien reçu par e-mail. Comme la demande, elle est réservée aux visiteurs.

| Champ | Règles côté serveur | Message d'erreur | Aide du navigateur |
|---|---|---|---|
| Nouveau mot de passe | Obligatoire. 8 caractères au moins. 72 octets au plus (limite de bcrypt : on refuse plutôt que de tronquer). Différent de l'adresse e-mail du compte (la casse est ignorée). Les espaces comptent. | « Le mot de passe est obligatoire. » (code 422)<br>« Le mot de passe doit contenir au moins 8 caractères. »<br>« Le mot de passe est trop long (72 octets au plus). »<br>« Le mot de passe ne doit pas être identique à l'adresse e-mail. » | `type="password"`, `minlength="8"`, `required`, `autocomplete="new-password"` |
| Confirmation | Identique au mot de passe. | « Les deux mots de passe ne sont pas identiques. » | `type="password"`, `required` |

Les contrôles se font dans cet ordre : le lien, le jeton du formulaire (code 403), puis les règles du mot de passe (code 422). Tant qu'il reste une erreur à corriger, le lien n'est **pas** consommé : on peut renvoyer le formulaire.

Un lien refusé donne la page « Lien invalide » avec le code **410** et un message selon la raison (voir « Autres messages »). Un lien ne sert qu'une fois : le lien est marqué « utilisé » par un seul `UPDATE` conditionnel, dans la même transaction que le changement du mot de passe. Si le formulaire est envoyé deux fois en même temps, un seul envoi réussit. Le changement du mot de passe annule aussi les autres liens du compte qui n'avaient pas encore servi.

Après un changement réussi, la personne est renvoyée vers la connexion (elle n'est pas connectée automatiquement). Limite connue : les sessions déjà ouvertes avec l'ancien mot de passe ne sont pas fermées, car l'application ne garde pas la liste des sessions.

## Détail : vérification de l'adresse e-mail

Une personne qui s'inscrit reçoit un lien pour prouver que l'adresse est bien la sienne. Le lien est écrit dans `app/log/mail.log` (aucun vrai e-mail n'est envoyé). Les comptes de démonstration sont déjà vérifiés. L'inscription réussit même si l'e-mail n'a pas pu être écrit : la personne le lit alors dans le message et demande un nouveau lien.

Page d'état `/verify-email`, réservée aux personnes connectées : elle dit si l'adresse est vérifiée et, sinon, propose « Renvoyer le lien ». Cette page n'a aucun champ à remplir : le seul envoi est le bouton, protégé par le jeton du formulaire.

Limite : 3 liens par heure et par compte, l'e-mail de l'inscription compris. Le quatrième reçoit le code **429** et le message de la page ; rien n'est créé et rien n'est envoyé. Le lien contient un jeton aléatoire de 64 caractères, valable **24 heures** ; la base ne garde que son empreinte SHA-256, jamais le jeton. Un lien plus récent n'annule pas les précédents, mais le premier qui sert annule tous les autres du compte.

### Page de confirmation

Page `/verify-email/<jeton>`, ouverte avec le lien reçu par e-mail ; elle est ouverte aux visiteurs comme aux personnes connectées. **Ouvrir le lien n'écrit rien** : un antivirus ou un aperçu d'e-mail qui ouvre les liens à l'avance ne peut donc pas vérifier l'adresse à la place de la personne. Seul le bouton « Confirmer mon adresse » (un envoi de formulaire avec le jeton CSRF) écrit.

Les contrôles se font dans cet ordre : le lien, le jeton du formulaire (code 403), puis l'écriture. À la confirmation, une seule transaction marque le lien « utilisé » par un `UPDATE` conditionnel (`used_at IS NULL` et pas expiré) et écrit `users.email_verified_at` pour l'adresse qui a reçu le lien. Si l'adresse du compte n'est plus celle du lien, rien n'est écrit et la page « Lien invalide » s'affiche. Si le formulaire est envoyé deux fois en même temps, un seul envoi réussit.

Après la confirmation, une personne connectée retrouve l'application ; une personne non connectée est renvoyée vers la connexion.

### Accès avant la vérification

Tant que l'adresse n'est pas vérifiée, la personne peut se connecter, consulter les produits, les clients et les commandes, et gérer son profil. Elle ne peut **ni créer ni modifier une commande, ni changer son statut** : ces cinq routes (`/orders/new`, `POST /orders`, `/orders/N/edit`, `POST /orders/N`, `POST /orders/N/status`) renvoient la page « Adresse e-mail à vérifier » avec le code **403**. La règle vaut pour tous les rôles. L'état est relu dans la base à chaque requête : un lien confirmé débloque tout de suite. Un bandeau « Vérifiez votre adresse e-mail » avec un bouton « Renvoyer le lien » s'affiche sur les pages (sauf sur celles de la vérification).

### Changement d'adresse

Dans « Mon profil », une nouvelle adresse suit les mêmes règles que l'inscription (valide, 150 caractères au plus, pas déjà prise par un autre compte). Elle **n'est pas écrite** : un lien est envoyé à la nouvelle adresse (l'e-mail cite l'adresse actuelle) et l'ancienne reste en place jusqu'à la confirmation. Le nom, lui, est enregistré tout de suite ; si le lien ne peut pas partir (limite de 3 liens par heure, ou e-mail non écrit), rien n'est enregistré. La page de confirmation dit à quel compte la nouvelle adresse serait liée. À la confirmation, une seule transaction marque le lien « utilisé », remplace `users.email` par la nouvelle adresse, écrit `email_verified_at` et annule les autres liens du compte. Si une autre personne a pris l'adresse entre-temps, la contrainte `UNIQUE` de la base arrête tout : rien ne change, le message dit que l'adresse est prise (code **409**). Un lien non confirmé expire au bout de 24 heures. La page « Mon adresse e-mail » affiche l'adresse en attente et renvoie le lien à cette adresse.

## Autres messages

| Situation | Message | Code |
|---|---|---|
| Jeton de formulaire absent ou faux (clients, commandes, comptes, connexion, mot de passe oublié, nouveau mot de passe, vérification de l'adresse) | « Le formulaire a expiré. Veuillez le renvoyer. » | 403 |
| Confirmation de suppression d'un client ou d'un produit (logique ou définitive) avec un jeton faux | « Le formulaire a expiré. Veuillez confirmer à nouveau. » | 403 |
| Lien « mot de passe oublié » expiré (plus d'une heure) | « Ce lien a expiré. Un lien n'est valable que 1 heure. » | 410 |
| Lien « mot de passe oublié » déjà utilisé, ou annulé par un changement de mot de passe | « Ce lien n'est plus valable : il a déjà servi, ou votre mot de passe a été changé depuis. Un lien ne sert qu'une seule fois. » | 410 |
| Lien « mot de passe oublié » inconnu (adresse mal copiée ou inventée) | « Ce lien n'est pas valide. Vérifiez que l'adresse est copiée en entier, ou demandez un nouveau lien. » | 410 |
| Lien de vérification de l'adresse expiré (plus de 24 heures) | « Ce lien a expiré. Un lien de vérification n'est valable que 24 heures. » | 410 |
| Lien de vérification déjà utilisé, ou annulé parce qu'un autre lien du compte a servi | « Ce lien n'est plus valable : il a déjà servi. Un lien ne sert qu'une seule fois. » | 410 |
| Lien de vérification inconnu, ou qui ne correspond plus à l'adresse du compte | « Ce lien n'est pas valide. Vérifiez que l'adresse est copiée en entier, ou demandez un nouveau lien. » | 410 |
| Adresse vérifiée | « Votre adresse e-mail est vérifiée. » | 303 vers `/customers` ou `/login` |
| Nouveau lien demandé alors que l'adresse est déjà vérifiée | « Votre adresse e-mail est déjà vérifiée. » | 303 vers `/verify-email` |
| Nouvelle adresse déjà prise par un autre compte au moment de la confirmation | « Cette adresse e-mail est maintenant utilisée par un autre compte : elle ne peut pas être confirmée. » | 409 |
| Créer ou modifier une commande (ou changer son statut) sans adresse e-mail vérifiée | Page « Adresse e-mail à vérifier » : « … créer ou modifier une commande demande une adresse e-mail vérifiée. » | 403 |
| Quatrième lien demandé dans la même heure | « Vous avez déjà demandé 3 liens dans la dernière heure. Réessayez un peu plus tard. » | 429 |
| Inscription réussie | « Bienvenue … ! Votre compte a été créé. Un e-mail vient de vous être envoyé pour vérifier votre adresse (lien valable 24 heures). » | 303 vers `/customers` |
| Inscription réussie mais e-mail de vérification non écrit | « … L'e-mail de vérification n'a pas pu être envoyé : demandez un nouveau lien depuis la page « Mon adresse e-mail ». » | 303 vers `/customers` |
| Nouveau mot de passe enregistré | « Votre mot de passe a été changé. Vous pouvez maintenant vous connecter. » | 303 vers `/login` |
| Suppression définitive d'un client encore utilisé par des commandes | « Suppression définitive impossible : N commande(s) utilise(nt) encore ce client. Il reste supprimé seulement de la liste (suppression logique). » | 409 |
| Suppression définitive d'un produit encore utilisé par des lignes de commande | « Suppression définitive impossible : N ligne(s) de commande utilise(nt) encore ce produit. Il reste supprimé seulement du catalogue (suppression logique). » | 409 |

## Détail : produit, inscription et profil

Ces trois formulaires suivent le même modèle (validation serveur, erreur sous le champ, saisie conservée, jeton CSRF). Leurs règles sont aussi dans le tableau de l'étape 4 du fichier de suivi du niveau 2.

| Formulaire | Règles côté serveur | Messages d'erreur |
|---|---|---|
| Produit (création et modification, gestionnaire et administrateur) | Nom obligatoire, 100 caractères au plus. Catégorie qui existe. Prix : nombre entier de 1 à 10 000 000 Ar. Stock : nombre entier de 0 à 1 000 000. | « Le nom est obligatoire. », « Choisissez une catégorie. », « Le prix est obligatoire. », « Le prix doit être un nombre entier (chiffres seulement, sans espace, virgule ni signe). », « Le stock est obligatoire (0 si le produit est en rupture). », « Le stock doit être un nombre entier (chiffres seulement, sans espace, virgule ni signe). » |
| Inscription | Nom obligatoire (100 caractères au plus). E-mail valide (150 caractères au plus), pas déjà utilisé. Mot de passe de 8 caractères au moins, 72 octets au plus. Confirmation identique. Le rôle n'est jamais lu : le compte est toujours « utilisateur ». | « Le nom est obligatoire. », « Le mot de passe est obligatoire. », « Les deux mots de passe ne sont pas identiques. » (les autres messages sont dans `RegistrationValidator`) |
| Profil : nom et e-mail | Nom obligatoire, 100 caractères au plus. E-mail obligatoire, valide, 150 caractères au plus, pas déjà pris par un autre compte. Seule la colonne `name` est écrite tout de suite : une nouvelle adresse n'est écrite qu'à la confirmation du lien envoyé à cette adresse (voir « Détail : vérification de l'adresse e-mail »). Le rôle n'est jamais modifiable ici. | « Le nom est obligatoire. », « Cette adresse e-mail est déjà utilisée. », « Vous avez déjà demandé 3 liens dans la dernière heure. Réessayez un peu plus tard. » (code 429), « Le lien de confirmation n'a pas pu être envoyé à la nouvelle adresse. Réessayez dans un moment. » (code 503) (les autres messages sont dans `ProfileValidator`) |
| Profil : mot de passe | Mot de passe actuel rempli et correct. Nouveau mot de passe : mêmes règles que l'inscription, et différent de l'ancien. Confirmation identique. Les mots de passe ne sont jamais réaffichés. | « Saisissez votre mot de passe actuel. », « Le nouveau mot de passe est obligatoire. », « Les deux mots de passe ne sont pas identiques. » (les autres messages sont dans `ProfileValidator`) |
