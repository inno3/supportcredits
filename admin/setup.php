<?php
/**
 * SupportCredits — Page de configuration (admin)
 *
 * Permet aux administrateurs de régler les paramètres du module :
 * tickets par carnet, durée de validité, seuils d'alerte, intégrations.
 * Accessible via Tickets → Carnets support → Configuration (admins uniquement).
 *
 * @package SupportCredits
 * @author  inno³
 * @version 1.16.1
 */

// Load Dolibarr environment (bootstrap officiel modulebuilder + fallback Cloudron)
// Ce fichier est dans admin/ — il faut remonter un niveau de plus que depuis la racine du module
$res = 0;
if (!$res && !empty($_SERVER["CONTEXT_DOCUMENT_ROOT"])) {
    $res = @include $_SERVER["CONTEXT_DOCUMENT_ROOT"]."/main.inc.php";
}
if (!$res) {
    $tmp = empty($_SERVER['SCRIPT_FILENAME']) ? '' : $_SERVER['SCRIPT_FILENAME'];
    $tmp2 = realpath(__FILE__);
    $i = strlen($tmp) - 1; $j = strlen($tmp2) - 1;
    while ($i > 0 && $j > 0 && isset($tmp[$i]) && isset($tmp2[$j]) && $tmp[$i] == $tmp2[$j]) { $i--; $j--; }
    if ($i > 0 && file_exists(substr($tmp, 0, ($i + 1))."/main.inc.php")) {
        $res = @include substr($tmp, 0, ($i + 1))."/main.inc.php";
    } elseif ($i > 0 && file_exists(dirname(substr($tmp, 0, ($i + 1)))."/main.inc.php")) {
        $res = @include dirname(substr($tmp, 0, ($i + 1)))."/main.inc.php";
    }
}
if (!$res && file_exists("../../main.inc.php"))     $res = @include "../../main.inc.php";
if (!$res && file_exists("../../../main.inc.php"))  $res = @include "../../../main.inc.php";
if (!$res && file_exists("../../../../main.inc.php")) $res = @include "../../../../main.inc.php";
if (!$res && file_exists('/app/code/htdocs/main.inc.php')) {
    $res = @include '/app/code/htdocs/main.inc.php';
}
if (!$res) { http_response_code(500); die('SupportCredits: main.inc.php introuvable.'); }

dol_include_once('/supportcredits/lib/supportcredits.lib.php');

if (!$user->admin) accessforbidden();

require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';

$langs->load('supportcredits@supportcredits');
$action = GETPOST('action', 'alpha');

if ($action == 'update' && GETPOST('token', 'alpha') == currentToken()) {
    $settings = array(
        'SUPPORTCREDITS_DEFAULT_TICKETS',
        'SUPPORTCREDITS_DEFAULT_VALIDITY_MONTHS',
        'SUPPORTCREDITS_ALERT_THRESHOLD_PCT',
        'SUPPORTCREDITS_ALERT_EXPIRY_DAYS',
        'SUPPORTCREDITS_PRODUCT_REF',
        'SUPPORTCREDITS_ALERT_EMAIL',
        'SUPPORTCREDITS_ALERT_THRESHOLD',
        'SUPPORTCREDITS_ALERT_DAYS',
        'SUPPORTCREDITS_INVOICE_PRODUCT_ID',
        'SUPPORTCREDITS_TICKET_PRICE',
    );
    // Checkboxes supplémentaires
    $auto = GETPOST('SUPPORTCREDITS_AUTO_CONSUME', 'alphanohtml') ? '1' : '0';
    dolibarr_set_const($db, 'SUPPORTCREDITS_AUTO_CONSUME', $auto, 'chaine', 0, '', $conf->entity);
    $val_client = GETPOST('SUPPORTCREDITS_REQUIRE_CLIENT_VALIDATION', 'alphanohtml') ? '1' : '0';
    dolibarr_set_const($db, 'SUPPORTCREDITS_REQUIRE_CLIENT_VALIDATION', $val_client, 'chaine', 0, '', $conf->entity);
    foreach ($settings as $key) {
        $val = GETPOST($key, 'alphanohtml');
        dolibarr_set_const($db, $key, $val, 'chaine', 0, '', $conf->entity);
    }
    // Checkbox : si non cochée, la valeur n'est pas postée → forcer à 0
    $kb = GETPOST('SUPPORTCREDITS_KANBOARD_ENABLED', 'alphanohtml') ? '1' : '0';
    dolibarr_set_const($db, 'SUPPORTCREDITS_KANBOARD_ENABLED', $kb, 'chaine', 0, '', $conf->entity);
    $debug = GETPOST('SUPPORTCREDITS_DEBUG', 'alphanohtml') ? '1' : '0';
    dolibarr_set_const($db, 'SUPPORTCREDITS_DEBUG', $debug, 'chaine', 0, '', $conf->entity);
    $notify = GETPOST('SUPPORTCREDITS_NOTIFY_CARNET_CREATED', 'alphanohtml') ? '1' : '0';
    dolibarr_set_const($db, 'SUPPORTCREDITS_NOTIFY_CARNET_CREATED', $notify, 'chaine', 0, '', $conf->entity);
    $portal = GETPOST('SUPPORTCREDITS_PUBLIC_PORTAL_ENABLED', 'alphanohtml') ? '1' : '0';
    dolibarr_set_const($db, 'SUPPORTCREDITS_PUBLIC_PORTAL_ENABLED', $portal, 'chaine', 0, '', $conf->entity);

    setEventMessages('Configuration enregistrée', null, 'mesgs');
    header('Location: '.dol_buildpath('/supportcredits/admin/setup.php', 1));
    exit;
}

llxHeader('', 'Configuration SupportCredits', '');

$head = supportcreditsAdminPrepareHead();
print dol_get_fiche_head($head, 'settings', $langs->trans('SupportCreditsSetup'), -1, 'ticket');

print '<form method="POST" action="'.dol_buildpath('/supportcredits/admin/setup.php', 1).'">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="update">';

print '<table class="noborder centpercent">';
print '<tr class="liste_titre"><th colspan="3">Paramètres par défaut des carnets</th></tr>';

// Tickets par carnet
print '<tr class="oddeven">';
print '<td style="width:300px"><strong>Tickets par carnet (défaut)</strong><br><small>Nombre de tickets dans un nouveau carnet standard</small></td>';
print '<td><input type="number" name="SUPPORTCREDITS_DEFAULT_TICKETS" value="'.getDolGlobalString('SUPPORTCREDITS_DEFAULT_TICKETS', 20).'" min="1" class="flat width75"></td>';
print '<td></td></tr>';

// Validité
print '<tr class="oddeven">';
print '<td><strong>Durée de validité (mois)</strong><br><small>Durée par défaut avant péremption d\'un carnet</small></td>';
print '<td><input type="number" name="SUPPORTCREDITS_DEFAULT_VALIDITY_MONTHS" value="'.getDolGlobalString('SUPPORTCREDITS_DEFAULT_VALIDITY_MONTHS', 12).'" min="1" max="60" class="flat width75"> mois</td>';
print '<td></td></tr>';

print '<tr class="liste_titre"><th colspan="3">Alertes automatiques</th></tr>';

// Seuil alerte tickets bas
print '<tr class="oddeven">';
print '<td><strong>Seuil d\'alerte tickets restants (%)</strong><br><small>Alerte envoyée quand il reste moins de X% des tickets du dernier carnet actif</small></td>';
print '<td><input type="number" name="SUPPORTCREDITS_ALERT_THRESHOLD_PCT" value="'.getDolGlobalString('SUPPORTCREDITS_ALERT_THRESHOLD_PCT', 25).'" min="5" max="75" class="flat width75"> %</td>';
print '<td><small class="opacitymedium">Standard : 25%</small></td></tr>';

// Alerte expiration
print '<tr class="oddeven">';
print '<td><strong>Alerte expiration anticipée (jours)</strong><br><small>Alerte envoyée X jours avant péremption d\'un carnet avec tickets restants</small></td>';
print '<td><input type="number" name="SUPPORTCREDITS_ALERT_EXPIRY_DAYS" value="'.getDolGlobalString('SUPPORTCREDITS_ALERT_EXPIRY_DAYS', 60).'" min="7" max="180" class="flat width75"> jours</td>';
print '<td><small class="opacitymedium">Standard : 60 jours</small></td></tr>';

print '<tr class="liste_titre"><th colspan="3">Alertes cron récapitulatives (v1.12)</th></tr>';

// Email alertes cron
print '<tr class="oddeven">';
print '<td><strong>'.$langs->trans('SCAlertEmail').'</strong><br><small>'.$langs->trans('SCAlertEmailHelp').'</small></td>';
print '<td><input type="email" name="SUPPORTCREDITS_ALERT_EMAIL" value="'.dol_escape_htmltag(getDolGlobalString('SUPPORTCREDITS_ALERT_EMAIL', '')).'" class="flat minwidth200" placeholder="'.$langs->trans('SCAlertEmailHelp').'"></td>';
print '<td><small class="opacitymedium">Vide = MAIN_MAIL_EMAIL_FROM</small></td></tr>';

// Seuil alertes cron (%)
print '<tr class="oddeven">';
print '<td><strong>'.$langs->trans('SCAlertThreshold').'</strong><br><small>'.$langs->trans('SCAlertThresholdHelp').'</small></td>';
print '<td><input type="number" name="SUPPORTCREDITS_ALERT_THRESHOLD" value="'.getDolGlobalString('SUPPORTCREDITS_ALERT_THRESHOLD', '20').'" min="5" max="75" class="flat width75"> %</td>';
print '<td><small class="opacitymedium">Standard : 20%</small></td></tr>';

// Jours avant expiration
print '<tr class="oddeven">';
print '<td><strong>'.$langs->trans('SCAlertDays').'</strong><br><small>'.$langs->trans('SCAlertDaysHelp').'</small></td>';
print '<td><input type="number" name="SUPPORTCREDITS_ALERT_DAYS" value="'.getDolGlobalString('SUPPORTCREDITS_ALERT_DAYS', '30').'" min="7" max="180" class="flat width75"> '.$langs->trans('days').'</td>';
print '<td><small class="opacitymedium">Standard : 30 jours</small></td></tr>';

print '<tr class="liste_titre"><th colspan="3">'.$langs->trans('SCInvoiceConfigTitle').'</th></tr>';

// Produit/service pour la facturation
print '<tr class="oddeven">';
print '<td style="width:300px"><strong>'.$langs->trans('SCInvoiceProductId').'</strong><br><small>'.$langs->trans('SCInvoiceProductIdHelp').'</small></td>';
print '<td><input type="number" name="SUPPORTCREDITS_INVOICE_PRODUCT_ID" value="'.getDolGlobalInt('SUPPORTCREDITS_INVOICE_PRODUCT_ID', 0).'" min="0" class="flat width75"></td>';
print '<td><small class="opacitymedium">'.$langs->trans('SCInvoiceProductIdNote').'</small></td></tr>';

// Prix unitaire par ticket
print '<tr class="oddeven">';
print '<td><strong>'.$langs->trans('SCTicketPrice').'</strong><br><small>'.$langs->trans('SCTicketPriceHelp').'</small></td>';
print '<td><input type="text" name="SUPPORTCREDITS_TICKET_PRICE" value="'.dol_escape_htmltag(getDolGlobalString('SUPPORTCREDITS_TICKET_PRICE', '0')).'" class="flat width75"> &euro; HT</td>';
print '<td><small class="opacitymedium">'.$langs->trans('SCTicketPriceNote').'</small></td></tr>';

print '<tr class="liste_titre"><th colspan="3">Consommation automatique des carnets</th></tr>';

// Auto-consume
$auto_enabled = getDolGlobalString('SUPPORTCREDITS_AUTO_CONSUME', '1');
print '<tr class="oddeven">';
print '<td style="width:300px"><strong>Rattachement auto à la création</strong><br><small>Quand un agent crée un ticket en back-office, décompter automatiquement sur le carnet actif du client selon la sévérité du ticket.</small></td>';
print '<td><input type="checkbox" name="SUPPORTCREDITS_AUTO_CONSUME" value="1"'.($auto_enabled == '1' ? ' checked' : '').'> Activer</td>';
print '<td><small class="opacitymedium">Désactiver si vous préférez qualifier manuellement chaque ticket</small></td></tr>';

// Validation client
$val_enabled = getDolGlobalString('SUPPORTCREDITS_REQUIRE_CLIENT_VALIDATION', '0');
print '<tr class="oddeven">';
print '<td><strong>Validation client requise</strong><br><small>Le d&eacute;compte n&apos;est confirm&eacute; qu&apos;apr&egrave;s validation du client (envoi d&apos;un lien par email). Sans validation, le d&eacute;compte est imm&eacute;diat.</small></td>';
print '<td><input type="checkbox" name="SUPPORTCREDITS_REQUIRE_CLIENT_VALIDATION" value="1"'.($val_enabled == '1' ? ' checked' : '').'> Activer</td>';
print '<td><small class="opacitymedium">Recommandé pour les clients qui contestent régulièrement la qualification</small></td></tr>';

$notify_enabled = getDolGlobalString('SUPPORTCREDITS_NOTIFY_CARNET_CREATED', '0');
print '<tr class="oddeven">';
print '<td><strong>Notification activation carnet</strong><br><small>Envoie un email au client lorsqu\'un carnet est activ&eacute; (via commande valid&eacute;e ou manuellement depuis la fiche carnet). Le bouton &laquo;&nbsp;Notifier le client&nbsp;&raquo; reste toujours disponible sur la fiche carnet.</small></td>';
print '<td><input type="checkbox" name="SUPPORTCREDITS_NOTIFY_CARNET_CREATED" value="1"'.($notify_enabled == '1' ? ' checked' : '').'> Activer automatiquement</td>';
print '<td><small class="opacitymedium">Sans cette option, la notification reste possible manuellement</small></td></tr>';

print '<tr class="liste_titre"><th colspan="3">Portail client public</th></tr>';

$portal_enabled = getDolGlobalString('SUPPORTCREDITS_PUBLIC_PORTAL_ENABLED', '1');
print '<tr class="oddeven">';
print '<td style="width:300px"><strong>Portail public client</strong><br><small>Permet aux clients de consulter leur solde de carnets via un lien s&eacute;curis&eacute; sans connexion Dolibarr. Le lien est disponible depuis la vue client (bouton &laquo;&nbsp;Lien client&nbsp;&raquo;).</small></td>';
print '<td><input type="checkbox" name="SUPPORTCREDITS_PUBLIC_PORTAL_ENABLED" value="1"'.($portal_enabled == '1' ? ' checked' : '').'> Activer</td>';
print '<td><small class="opacitymedium">Activ&eacute; par d&eacute;faut</small></td></tr>';

print '<tr class="liste_titre"><th colspan="3">Intégration produits & outils</th></tr>';

// Référence produit déclencheur
print '<tr class="oddeven">';
print '<td><strong>Référence produit "Support"</strong><br><small>Toute ligne de commande dont la référence commence par ce préfixe déclenche la création d\'un carnet. Ex: SUPPORT-20 → 20 tickets</small></td>';
print '<td><input type="text" name="SUPPORTCREDITS_PRODUCT_REF" value="'.getDolGlobalString('SUPPORTCREDITS_PRODUCT_REF', 'SUPPORT-20').'" class="flat minwidth200"></td>';
print '<td><small class="opacitymedium">Toute ref commençant par "SUPPORT-" sera détectée</small></td></tr>';

// Kanboard
$kb_enabled = getDolGlobalString('SUPPORTCREDITS_KANBOARD_ENABLED', '0');
print '<tr class="oddeven">';
print '<td><strong>Intégration Kanboard</strong><br><small>Crée automatiquement une tâche Kanboard dans le projet lié au client pour chaque nouveau ticket</small></td>';
print '<td><input type="checkbox" name="SUPPORTCREDITS_KANBOARD_ENABLED" value="1"'.($kb_enabled == '1' ? ' checked' : '').'>  Activer</td>';
print '<td><small class="opacitymedium">Nécessite le module KanboardLink installé et configuré</small></td></tr>';

// Debug — visible uniquement si ?debug=1 dans l'URL ou si déjà activé
if (GETPOST('debug', 'int') || getDolGlobalInt('SUPPORTCREDITS_DEBUG')) {
    $debug_enabled = getDolGlobalString('SUPPORTCREDITS_DEBUG', '0');
    print '<tr class="oddeven">';
    print '<td><strong>Mode debug</strong><br><small>Affiche des informations SQL de diagnostic dans les pages d\'administration (admins uniquement)</small></td>';
    print '<td><input type="checkbox" name="SUPPORTCREDITS_DEBUG" value="1"'.($debug_enabled == '1' ? ' checked' : '').'>  Activer</td>';
    print '<td><small class="opacitymedium">À désactiver en production</small></td></tr>';
}

print '</table>';

print '<div class="center">';
print '<button type="submit" class="butAction">Enregistrer la configuration</button>';
print '</div>';
print '</form>';

// ── Accès client aux carnets ────────────────────────────────────────────────
print '<br>';
print dol_get_fiche_head(array(), '', 'Acc&egrave;s client aux carnets', 0, '');
print '<div class="info" style="margin-bottom:10px">';
print '<span class="fas fa-info-circle" style="color:#888"></span> Les clients peuvent consulter leur solde de carnets directement dans Dolibarr.<br>';
print 'Via le menu <strong>Tickets &rarr; Carnets support</strong> apr&egrave;s connexion avec leur compte externe,<br>';
print 'ou via le <strong>bandeau de solde</strong> affich&eacute; en haut de leur liste de tickets,<br>';
print 'ou via le <strong>portail public</strong> (lien sans connexion, accessible depuis la vue client).';
print '</div>';
print '<table class="noborder centpercent">';
print '<tr class="oddeven"><td style="width:220px"><strong>Cr&eacute;er un compte client externe</strong></td>';
print '<td>';
print 'Fiche tiers &rarr; Contacts &rarr; s&eacute;lectionner un contact &rarr; bouton <em>Cr&eacute;er utilisateur</em><br>';
print '<small>Choisir type <em>Externe</em>, rattacher au tiers, donner les droits <em>SupportCredits &gt; Lire</em>.</small>';
print '</td></tr>';
print '</table>';
print dol_get_fiche_end();

// ── Instructions CRON ────────────────────────────────────────────────────────
print '<br>';
print dol_get_fiche_head(array(), '', 'Configuration CRON', 0, '');
print '<p>Pour activer les alertes automatiques, ajoutez cette ligne à votre crontab :</p>';
print '<pre style="background:#2c3e50;color:#ecf0f1;padding:15px;border-radius:4px;overflow-x:auto">';
$cron_path = dol_buildpath('/supportcredits/scripts/cron_alerts.php', 0);
print '0 8 * * * '.PHP_BINARY.' '.$cron_path.' >> /var/log/dolibarr_supportcredits.log 2>&1';
print '</pre>';
print '<p><small class="opacitymedium">Le script s\'exécutera tous les jours à 8h00. Sur Cloudron, configurez-le dans les paramètres de l\'application ou via un Job Scheduler.</small></p>';
print dol_get_fiche_end();

// ── Diagnostic ────────────────────────────────────────────────────────────────
print '<br>';
print dol_get_fiche_head(array(), '', 'Diagnostic', 0, '');
print '<p>Vérifiez l\'intégrité du module, des tables SQL et des données.</p>';
print '<a href="' . dol_buildpath('/supportcredits/admin/diagnostic.php', 1) . '" class="butAction">'
    . '<span class="fas fa-stethoscope"></span> Ouvrir la page de diagnostic</a>';
print dol_get_fiche_end();

print dol_fiche_end();

llxFooter();
$db->close();
