/* Papeterie : petits comportements du navigateur.
   Tout fonctionne aussi sans JavaScript : le serveur valide et recalcule tout. */
(function () {
    'use strict';

    // ------------------------------------------------------------------
    // Indicateur de chargement : à chaque envoi de formulaire, le bouton est désactivé
    // et affiche « Envoi en cours… ». Cela montre que l'envoi est parti et évite le double envoi.
    // ------------------------------------------------------------------
    var TEXTE = 'Envoi en cours…';

    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (event.defaultPrevented || !form || form.tagName !== 'FORM') {
            return;
        }
        // Deuxième envoi pendant que le premier est en cours (touche Entrée) : on le bloque.
        if (form.getAttribute('aria-busy') === 'true') {
            event.preventDefault();
            return;
        }
        var bouton = form.querySelector('button[type="submit"]');
        if (!bouton) {
            return;
        }
        bouton.setAttribute('data-texte', bouton.textContent);
        bouton.textContent = TEXTE;
        bouton.classList.add('is-loading');
        bouton.disabled = true;
        form.setAttribute('aria-busy', 'true');
    });

    // Bouton « Précédent » du navigateur : la page revient de la mémoire, on remet les boutons.
    window.addEventListener('pageshow', function (event) {
        if (!event.persisted) {
            return;
        }
        var boutons = document.querySelectorAll('button.is-loading');
        for (var i = 0; i < boutons.length; i++) {
            boutons[i].textContent = boutons[i].getAttribute('data-texte');
            boutons[i].classList.remove('is-loading');
            boutons[i].disabled = false;
            if (boutons[i].form) {
                boutons[i].form.removeAttribute('aria-busy');
            }
        }
    });

    // ------------------------------------------------------------------
    // Formulaire renvoyé avec des erreurs : le curseur se place sur le premier champ en erreur
    // (les champs invalides portent aria-invalid="true"), pour qu'on voie tout de suite quoi corriger.
    // ------------------------------------------------------------------
    var champEnErreur = document.querySelector('[aria-invalid="true"]');
    if (champEnErreur && typeof champEnErreur.focus === 'function') {
        champEnErreur.focus();
    }

    // ------------------------------------------------------------------
    // Recherche avec délai de déclenchement : la liste se met à jour quand on arrête de taper.
    // Sans cela, chaque touche enverrait une requête. Ici on attend DELAI_RECHERCHE millisecondes
    // après la dernière touche : si une autre touche arrive avant, l'attente repart à zéro.
    // Le formulaire reste utilisable sans JavaScript (bouton « Rechercher » ou « Filtrer », touche Entrée).
    // Un formulaire est concerné s'il porte data-live-search ; son champ de recherche porte data-live-input.
    // ------------------------------------------------------------------
    var DELAI_RECHERCHE = 400;
    var CLE_FOCUS = 'papeterie-recherche-focus';

    function initRecherche(form) {
        var champ = form.querySelector('[data-live-input]');
        if (!champ || typeof URLSearchParams === 'undefined' || typeof FormData === 'undefined') {
            return;
        }
        var delai = parseInt(form.getAttribute('data-live-delay'), 10) || DELAI_RECHERCHE;
        var minuteur = null;
        var composition = false;
        var derniere = champ.value.trim();

        function annuler() {
            if (minuteur !== null) {
                window.clearTimeout(minuteur);
                minuteur = null;
            }
        }

        function lancer() {
            minuteur = null;
            // Un espace à la fin : on attend la lettre suivante (le serveur retire les espaces autour du texte,
            // la page rechargée effacerait cet espace et les mots se colleraient).
            if (/\s$/.test(champ.value)) {
                return;
            }
            // Rien n'a changé depuis la dernière recherche : inutile de recharger la page.
            var texte = champ.value.trim();
            if (texte === derniere) {
                return;
            }
            derniere = texte;

            // Les autres champs du formulaire (statut, dates, tri) partent avec la recherche ;
            // la page n'en fait pas partie, on revient donc à la page 1.
            var parametres = new URLSearchParams();
            new FormData(form).forEach(function (valeur, nom) {
                parametres.append(nom, valeur);
            });

            // Après le rechargement, le curseur doit revenir dans le champ (voir rendreLeFocus).
            try {
                window.sessionStorage.setItem(CLE_FOCUS, champ.id + '|' + Date.now());
            } catch (e) {
                // Stockage refusé : la recherche marche, mais le curseur ne revient pas tout seul.
            }

            // replace : on remplace l'entrée de l'historique au lieu d'en ajouter une par pause,
            // le bouton « Précédent » ramène à la page d'avant la liste.
            location.replace(form.action.split('?')[0] + '?' + parametres.toString());
        }

        function programmer() {
            annuler();
            if (!composition) {
                minuteur = window.setTimeout(lancer, delai);
            }
        }

        champ.addEventListener('input', programmer);
        // Accent ou caractère composé en cours de frappe : on attend la fin de la composition.
        champ.addEventListener('compositionstart', function () {
            composition = true;
            annuler();
        });
        champ.addEventListener('compositionend', function () {
            composition = false;
            programmer();
        });
        // Touche Entrée ou bouton : l'envoi normal prend le relais, on annule l'attente.
        form.addEventListener('submit', annuler);
        window.addEventListener('pagehide', annuler);
    }

    // Après une recherche automatique la page est rechargée : le curseur revient à la fin du texte,
    // pour pouvoir continuer à taper. Seulement si la recherche vient d'avoir lieu (moins de 5 secondes).
    function rendreLeFocus() {
        var memo = null;
        try {
            memo = window.sessionStorage.getItem(CLE_FOCUS);
            window.sessionStorage.removeItem(CLE_FOCUS);
        } catch (e) {
            return;
        }
        if (!memo) {
            return;
        }
        var morceaux = memo.split('|');
        var champ = document.getElementById(morceaux[0]);
        if (!champ || !(Date.now() - parseInt(morceaux[1], 10) < 5000)) {
            return;
        }
        champ.focus();
        var fin = champ.value.length;
        try {
            champ.setSelectionRange(fin, fin);
        } catch (e) {
            // Type de champ sans sélection : le curseur reste où le navigateur le met.
        }
    }

    var formsRecherche = document.querySelectorAll('form[data-live-search]');
    for (var r = 0; r < formsRecherche.length; r++) {
        initRecherche(formsRecherche[r]);
    }
    if (formsRecherche.length > 0) {
        rendreLeFocus();
    }

    // ------------------------------------------------------------------
    // Formulaire de commande : lignes ajoutées ou retirées, totaux recalculés à l'écran.
    // Le prix affiché n'est qu'une aide : le serveur relit le prix de chaque produit dans la base.
    // ------------------------------------------------------------------
    function formatNombre(n) {
        return String(n).replace(/\B(?=(\d{3})+(?!\d))/g, ' ');
    }

    function initCommande(table) {
        var corps = table.tBodies[0];
        var modele = document.getElementById('order-line-template');
        var boutonAjout = document.getElementById('add-line');
        var client = document.getElementById('customer_id');
        var prochain = parseInt(table.getAttribute('data-next-index'), 10) || corps.rows.length;

        var elLignes = document.getElementById('sum-lines');
        var elArticles = document.getElementById('sum-items');
        var elTotal = document.getElementById('sum-total');
        var elClient = document.getElementById('sum-customer');

        function recalculer() {
            var nbLignes = 0;
            var nbArticles = 0;
            var total = 0;

            for (var i = 0; i < corps.rows.length; i++) {
                var ligne = corps.rows[i];
                var select = ligne.querySelector('select');
                var champ = ligne.querySelector('input');
                var cellPrix = ligne.querySelector('.js-price');
                var cellTotal = ligne.querySelector('.js-line-total');
                if (!select || !champ) {
                    continue;
                }

                var option = select.options[select.selectedIndex];
                var prix = option && option.value ? parseInt(option.getAttribute('data-price'), 10) || 0 : 0;
                var quantite = parseInt(champ.value, 10);
                if (!(quantite > 0)) {
                    quantite = 0;
                }

                if (cellPrix) {
                    cellPrix.textContent = prix ? formatNombre(prix) + ' Ar' : '—';
                }
                if (cellTotal) {
                    cellTotal.textContent = prix && quantite ? formatNombre(prix * quantite) + ' Ar' : '—';
                }
                if (prix && quantite) {
                    nbLignes += 1;
                    nbArticles += quantite;
                    total += prix * quantite;
                }
            }

            if (elLignes) { elLignes.textContent = String(nbLignes); }
            if (elArticles) { elArticles.textContent = String(nbArticles); }
            if (elTotal) { elTotal.textContent = formatNombre(total); }
            if (elClient && client) {
                var choisi = client.options[client.selectedIndex];
                elClient.textContent = choisi && choisi.value ? choisi.textContent : '—';
            }
        }

        table.addEventListener('input', recalculer);
        table.addEventListener('change', recalculer);
        if (client) {
            client.addEventListener('change', recalculer);
        }

        if (boutonAjout && modele) {
            boutonAjout.addEventListener('click', function () {
                var html = modele.innerHTML.replace(/__INDEX__/g, String(prochain));
                prochain += 1;
                corps.insertAdjacentHTML('beforeend', html);
                recalculer();
                var nouvelle = corps.rows[corps.rows.length - 1];
                var select = nouvelle ? nouvelle.querySelector('select') : null;
                if (select) {
                    select.focus();
                }
            });
        }

        table.addEventListener('click', function (event) {
            var cible = event.target;
            if (!cible || !cible.closest) {
                return;
            }
            var retirer = cible.closest('[data-remove-line]');
            if (!retirer) {
                return;
            }
            var ligne = retirer.closest('tr');
            if (!ligne) {
                return;
            }
            if (corps.rows.length > 1) {
                ligne.parentNode.removeChild(ligne);
            } else {
                // Dernière ligne : on la vide au lieu de la supprimer.
                var select = ligne.querySelector('select');
                var champ = ligne.querySelector('input');
                if (select) { select.selectedIndex = 0; }
                if (champ) { champ.value = '1'; }
            }
            recalculer();
        });

        recalculer();
    }

    var tableCommande = document.getElementById('order-lines');
    if (tableCommande) {
        initCommande(tableCommande);
    }
})();
