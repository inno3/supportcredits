# Changelog — SupportCredits

Format basé sur [Keep a Changelog](https://keepachangelog.com/fr/1.0.0/).

## [1.23.0] - 2026-06-07

### Fixed
- **Impossible de modifier la qualification d'un ticket existant** : depuis l'auto-débit à la création (1.22.0), tout ticket arrive déjà qualifié, et la fiche native n'affichait qu'un badge **statique** « Qualifié (N tk) » non cliquable. Aucun moyen de corriger le débit depuis la fiche (il fallait passer par l'onglet « Crédit support » : supprimer puis re-rattacher). Le badge devient un **bouton cliquable** « Qualifié (N tk) — modifier » qui ouvre le panneau **pré-rempli** sur le coût actuel (1→Simple, 3→Moyen, 5→Complexe, sinon Évaluation libre).

### Added
- **Re-qualification atomique sur la fiche ticket native** : la validation du panneau en mode « modifier » **remplace** le débit existant. Nouvelle fonction `sc_restore_and_delete_consumptions()` (`lib/supportcredits.lib.php`) : restitue les crédits au(x) carnet(s) (`GREATEST(0, …)` + réactivation d'un carnet `EXHAUSTED`, garde `client_validated && !« sans débit »`) puis supprime les consommations du ticket. La restitution **et** le nouveau débit (`sc_qualify_from_post()`) sont enveloppés dans **une seule transaction** côté `doActions()` (action `sc_qualify_inline` + champ caché `requalify=1`) : si le re-débit échoue (solde insuffisant, carnet périmé…), **rollback complet** → l'ancien rattachement est intégralement préservé. Le solde mobilisable en re-qualification = `solde restant + débit actuel` (on restitue avant de re-débiter), donc on peut rééquilibrer même si les autres carnets sont à zéro.

## [1.22.0] - 2026-06-07

### Added
- **Qualification dès la création du ticket (« évaluation libre »)** : le débit du carnet a toujours lieu à la création (trigger `TICKET_CREATE`, `SUPPORTCREDITS_AUTO_CONSUME`) en fonction de la **sévérité** choisie sur le formulaire (Simple = 1, Moyen = 3, Complexe = 5). Nouveau champ **« Crédit support — évaluation libre »** ajouté sous la ligne Sévérité du formulaire de création : s'il est renseigné, son nombre de tickets **remplace** le barème de sévérité. Le champ est injecté via le hook `printCommonFooter` (seul point d'injection fiable : `ticket/card.php` n'exécute aucun hook à l'intérieur de `showForm()`), posté avec le formulaire et lu par le trigger (`COMPLEXITY_CUSTOM` + `custom_cost` transmis à `SupportCarnet::consumeForTicket()`).

### Changed
- **Libellés de sévérité corrigés** : `HIGH` affichait « Élevé » au lieu de « Complexe (5 tickets) » car Dolibarr écrase le libellé en base par la traduction `TicketSeverityShortHIGH` quand le code est standard. Corrigé sans renommer les codes (préserve `inno3dashboard` qui référence `HIGH`/`BLOCKING`) via une surcharge `dolibarr_overwrite_trans` (`TicketSeverityShortHIGH` = « Complexe (5 tickets) » fr/en). Sévérité `BLOCKING` (« Critical / blocking », 0 ticket concerné) **désactivée** → 3 niveaux propres : Simple / Moyen / Complexe.
- **Sévérité par défaut = Simple (1 ticket)** au lieu de Moyen (3) : un ticket créé sans toucher à la sévérité débite désormais 1 ticket au lieu de 3 (évite les sur-débits involontaires).

## [1.21.1] - 2026-06-07

### Fixed
- **La fiche ticket native n'affichait NI l'onglet « Crédit support » NI le bouton « Qualifier (carnet) »** : la classe de hook se trouvait dans `core/actions_hooks/actions_supportcredits.class.php`, alors que le `HookManager` de Dolibarr la charge **exclusivement** depuis `/<module>/class/actions_<module>.class.php` (`hookmanager.class.php` : `$path = '/'.$module.'/class/'`). Aucun hook (`addMoreActionsButtons`, `doActions`, `completeTabsHead`, `printObjectContent`…) ne s'exécutait donc sur la fiche ticket. **Fichier déplacé** en `class/actions_supportcredits.class.php`.
- **Onglet « Crédit support » affiché en triple** sur la fiche ticket : `complete_head_from_modules()` rappelle `completeTabsHead` plusieurs fois sur le même tableau `$head`. Ajout d'une garde anti-doublon (sortie si un onglet de clé `supportcredits` est déjà présent) → exactement un onglet.
- `addMoreActionsButtons()` : le bouton est désormais `print` directement (et non via `$this->resprints`), car `ticket/card.php` n'echo PAS `$hookmanager->resPrint` pour ce hook (seul `formConfirm` l'est).

### Changed
- Panneau « Qualifier (carnet) » allégé : suppression de la case « validation client par email », sélecteur de carnet masqué quand le client n'a qu'un seul carnet actif.
- Détection « déjà qualifié » : le bouton affiche « Qualifié (N tk) » au lieu de « Qualifier (carnet) » quand le ticket a déjà consommé des tickets (évite un double débit accidentel).

## [1.21.0] - 2026-06-07

### Added
- **Qualification directe sur la fiche ticket native** : nouveau bouton « Qualifier (carnet) » dans la barre d'actions de `ticket/card.php` (en plus de l'onglet SupportCredits). Ouvre un panneau modal avec le sélecteur Simple (1) / Moyen (3) / Complexe (5) / Évaluation libre, le choix du carnet à débiter et l'option de validation client par email. Affiché uniquement aux agents internes disposant du droit `write` quand le client a un carnet actif avec solde.
- Préselection de la complexité d'après la sévérité du ticket (`HIGH`/`BLOCKING` → Complexe, `NORMAL` → Moyen, sinon Simple).
- `ActionsSupportcredits::doActions()` : traite l'action `sc_qualify_inline` (contrôle droit + jeton CSRF) puis redirige vers la fiche ticket.
- `ActionsSupportcredits::buildQualifyPanel()` : rendu du panneau (form POST → `ticket/card.php`).
- Toggle du panneau + activation conditionnelle du champ « Évaluation libre » dans `js/supportcredits.js` (CSP-compliant, data-attributes).

### Changed
- `sc_qualify_from_post()` (lib) devient le **chemin d'écriture unique** partagé entre l'onglet (`tab_ticket.php`, action `qualify_ticket`) et le hook fiche native (`doActions`, action `sc_qualify_inline`). `tab_ticket.php` délègue désormais à ce helper.

## [1.20.0] - 2026-06-07

### Added
- **Évaluation libre à la qualification** : nouvelle option « Évaluation libre » dans le sélecteur de complexité du formulaire « Qualifier et débiter » (`tab_ticket.php`), à côté de Simple (1) / Moyen (3) / Complexe (5). Quand elle est choisie, un champ numérique permet de saisir le nombre exact de tickets à débiter, au lieu du barème fixe.
- `SupportCarnet::COMPLEXITY_CUSTOM` (`'custom'`) + `SupportCarnet::resolveCost()` qui centralise le calcul du coût (barème fixe ou coût libre saisi).

### Changed
- `SupportCarnet::consumeOnCarnet()` et `consumeForTicket()` acceptent un paramètre optionnel `$custom_cost` (rétro-compatible, défaut `null`) utilisé uniquement quand `complexity = 'custom'`.
- Le coût libre reste plafonné au solde du carnet (réutilise le contrôle existant : retour `-3` si solde insuffisant). Aucune migration DB (`tickets_cost` déjà `INTEGER` libre, `complexity` déjà `VARCHAR`).

## [1.19.3] - 2026-05-05

### Fixed
- `class/supportcarnet.class.php` : `SELECT *` → colonnes explicites (rowid, ref, fk_soc, tickets_total, tickets_used, date_start, date_end, status, note_public, note_private, etc.) — robustesse strict SQL
- `admin/diagnostic.php` : bouton "Corriger" migré en i18n (`SCAutofix`) + classe CSS `confirm-action` + inclusion de `supportcredits.js`
- `lib/inno3_common.lib.php` : `inno3_data_bridge()` — paramètre typé (`string $id`), return type `: string`, JSON-encode automatique des tableaux/objets dans les data-attributes

### Added
- Clés de traduction `SCAutofix` / `SCConfirmAutofix` (fr_FR + en_US)

## [1.19.2] - 2026-05-04

### Fixed
- `modSupportCredits.class.php` : `config_page_url` corrigé — `'admin/setup.php@supportcredits'` → `'setup.php@supportcredits'` (chemin relatif au module)

## [1.19.1] - 2026-04-22

### Fixed
- `modSupportCredits.class.php` : droits menus rapport et tableau de bord simplifiés (`'1'` à la place d'une expression PHP) pour éviter une erreur d'évaluation de permissions
- Titres de menus migrés en texte direct pour les entrées "Rapport client" et "Tableau de bord"

## [1.19.0] - 2026-04-10

### Fixed
- `admin/setup.php` : suppression de `dol_get_fiche_head()` / `dol_get_fiche_end()` orphelins (double appel supprimé)

### Added
- Clés de traduction `SupportCreditsSetup` / `SupportCreditsDashboard` (fr_FR + en_US)

## [1.18.3] - 2026-04-08

### Ajouté
- `dashboard_global.php` : tableau de bord consolidé avec KPI cards (carnets actifs, tickets restants, expirations, soldes bas, épuisés ce mois), graphique consommation mensuelle 6 mois via Canvas API, table "Clients à surveiller", tableau paginé
- `js/dashboard_global.js` : rendu graphique Canvas (CSP-compliant, pas de dépendance externe)
- `admin/diagnostic.php` : page de diagnostic admin — tables SQL, orphelins, soldes négatifs, carnets périmés non marqués, configuration, bouton auto-fix
- Entrée de menu `SupportCreditsDashboard` (position 505) dans modSupportCredits
- Lien vers la page de diagnostic depuis `admin/setup.php`

## [1.18.2] - 2026-04-08

### Changed
- Migration syntaxe droits PHP 8.2+ : `$user->rights->supportcredits->perm` remplacé par `$user->hasRight('supportcredits', 'perm')` dans tous les fichiers PHP du module (déjà effectuée ; version bump pour formaliser la conformité)

## [1.18.1] - 2026-04-08

### Fixed
- Corrections mineures et stabilisation post-1.18.0

## [1.18.0] - 2026-04-04

### Ajouté
- Endpoint API `GET /carnets/balances` : liste tous les carnets actifs avec tickets_remaining, filtrable par threshold et tiers

## [1.17.0]

### Ajouté
- Endpoint API `GET /balance/{socid}` et `GET /carnets/alerts`
- Classe API REST complète (`class/api_supportcredits.class.php`)

## [1.16.0] - 2026-04-03

### Fixed
- Suppression des adresses email internes hardcodées dans `validate_token.php` et `lib/supportcredits.lib.php` (remplacées par `getDolGlobalString('MAIN_MAIL_EMAIL_FROM', '')` sans fallback spécifique)
- Migration des scripts JavaScript inline vers fichiers externes (conformité CSP Dolibarr 20+)
- Suppression de la contrainte `FOREIGN KEY REFERENCES llx_societe` dans le SQL (interdite par les conventions Dolibarr)

## [1.15.1] - 2025

### Fixed
- Corrections mineures

## [1.15.0] - 2025

### Changed
- Amélioration du portail client public
- Mise à jour compatibilité Dolibarr 22+
