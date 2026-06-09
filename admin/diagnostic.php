<?php
/**
 * SupportCredits — Page de diagnostic admin
 *
 * Vérifie l'intégrité des tables SQL, les enregistrements orphelins, les soldes négatifs,
 * les carnets périmés non marqués, et la configuration générale du module.
 *
 * @package SupportCredits
 * @author  inno³
 * @version 1.18.3
 */

// ── Bootstrap ──────────────────────────────────────────────────────────────────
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
dol_include_once('/supportcredits/class/supportcarnet.class.php');

if (!$user->admin) {
    accessforbidden();
}

require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
$langs->load('supportcredits@supportcredits');

$action = GETPOST('action', 'alpha');

// ── Action : auto-fix carnets périmés non marqués ─────────────────────────────
$fix_count = 0;
if ($action === 'fix_expired' && GETPOST('token', 'alpha') === currentToken()) {
    $sql_fix = "UPDATE " . MAIN_DB_PREFIX . "supportcredits_carnet"
        . " SET status = " . SupportCarnet::STATUS_EXPIRED
        . " WHERE status = " . SupportCarnet::STATUS_ACTIVE
        . " AND date_end < CURDATE()";
    $res_fix = $db->query($sql_fix);
    if ($res_fix) {
        $fix_count = $db->affected_rows($res_fix);
        setEventMessages($fix_count . ' carnet(s) marqué(s) comme périmé(s).', null, 'mesgs');
    } else {
        setEventMessages('Erreur lors de la correction : ' . $db->lasterror(), null, 'errors');
    }
    header('Location: ' . dol_buildpath('/supportcredits/admin/diagnostic.php', 1));
    exit;
}

// ── Helpers ────────────────────────────────────────────────────────────────────
/**
 * Vérifie si une table existe dans la base de données.
 */
function sc_diag_table_exists($db, $table_name)
{
    $sql = "SELECT COUNT(*) AS n FROM information_schema.TABLES"
        . " WHERE TABLE_SCHEMA = DATABASE()"
        . " AND TABLE_NAME = '" . $db->escape($table_name) . "'";
    $res = $db->query($sql);
    if ($res && ($o = $db->fetch_object($res))) {
        return (int)$o->n > 0;
    }
    return false;
}

/**
 * Affiche une ligne de diagnostic avec badge statut.
 */
function sc_diag_row($label, $status, $detail = '', $fix_url = '')
{
    $colors = array(
        'ok'      => array('bg' => '#d4edda', 'fg' => '#155724', 'icon' => 'fa-check-circle'),
        'warning' => array('bg' => '#fff3cd', 'fg' => '#856404', 'icon' => 'fa-exclamation-triangle'),
        'error'   => array('bg' => '#f8d7da', 'fg' => '#721c24', 'icon' => 'fa-times-circle'),
        'info'    => array('bg' => '#d1ecf1', 'fg' => '#0c5460', 'icon' => 'fa-info-circle'),
    );
    $c = isset($colors[$status]) ? $colors[$status] : $colors['info'];

    print '<tr class="oddeven">';
    print '<td>' . dol_escape_htmltag($label) . '</td>';
    print '<td><span style="background:' . $c['bg'] . ';color:' . $c['fg'] . ';padding:3px 10px;border-radius:4px;font-size:.82em">'
        . '<span class="fas ' . $c['icon'] . '"></span> ' . strtoupper($status) . '</span></td>';
    print '<td>' . $detail;
    if ($fix_url) {
        print ' <a href="' . $fix_url . '" class="butActionSmall confirm-action" style="margin-left:8px" '
            . 'data-confirm="'.dol_escape_htmltag($langs->transnoentities('SCConfirmAutofix')).'">'.dol_escape_htmltag($langs->trans('SCAutofix')).'</a>';
    }
    print '</td>';
    print '</tr>';
}

// ── Checks ────────────────────────────────────────────────────────────────────

// 1. Tables SQL
$table_carnet      = MAIN_DB_PREFIX . 'supportcredits_carnet';
$table_consumption = MAIN_DB_PREFIX . 'supportcredits_consumption';
$has_carnet      = sc_diag_table_exists($db, $table_carnet);
$has_consumption = sc_diag_table_exists($db, $table_consumption);

// 2. Consommations orphelines (tickets supprimés)
$orphan_ticket_count = 0;
if ($has_consumption) {
    $_r = $db->query(
        "SELECT COUNT(*) AS n FROM " . MAIN_DB_PREFIX . "supportcredits_consumption sc"
        . " WHERE sc.fk_ticket > 0"
        . " AND NOT EXISTS (SELECT 1 FROM " . MAIN_DB_PREFIX . "ticket t WHERE t.rowid = sc.fk_ticket)"
    );
    if ($_r && ($_o = $db->fetch_object($_r))) {
        $orphan_ticket_count = (int)$_o->n;
    }
}

// 3. Consommations orphelines (carnets supprimés)
$orphan_carnet_count = 0;
if ($has_consumption && $has_carnet) {
    $_r = $db->query(
        "SELECT COUNT(*) AS n FROM " . MAIN_DB_PREFIX . "supportcredits_consumption sc"
        . " WHERE NOT EXISTS (SELECT 1 FROM " . MAIN_DB_PREFIX . "supportcredits_carnet c WHERE c.rowid = sc.fk_carnet)"
    );
    if ($_r && ($_o = $db->fetch_object($_r))) {
        $orphan_carnet_count = (int)$_o->n;
    }
}

// 4. Soldes négatifs (tickets_used > tickets_total)
$negative_count = 0;
if ($has_carnet) {
    $_r = $db->query(
        "SELECT COUNT(*) AS n FROM " . MAIN_DB_PREFIX . "supportcredits_carnet"
        . " WHERE tickets_used > tickets_total"
    );
    if ($_r && ($_o = $db->fetch_object($_r))) {
        $negative_count = (int)$_o->n;
    }
}

// 5. Carnets périmés non marqués
$unmarked_expired_count = 0;
if ($has_carnet) {
    $_r = $db->query(
        "SELECT COUNT(*) AS n FROM " . MAIN_DB_PREFIX . "supportcredits_carnet"
        . " WHERE date_end < CURDATE()"
        . " AND status = " . SupportCarnet::STATUS_ACTIVE
    );
    if ($_r && ($_o = $db->fetch_object($_r))) {
        $unmarked_expired_count = (int)$_o->n;
    }
}

// 6. Configuration
$mail_from   = getDolGlobalString('MAIN_MAIL_EMAIL_FROM', '');
$alert_email = getDolGlobalString('SUPPORTCREDITS_ALERT_EMAIL', '');
$cron_exists = false;
$_rc = $db->query(
    "SELECT COUNT(*) AS n FROM " . MAIN_DB_PREFIX . "cronjob"
    . " WHERE classesname LIKE '%supportcredits%' OR module LIKE '%supportcredits%'"
    . " OR label LIKE '%SupportCredits%'"
);
if ($_rc && ($_oc = $db->fetch_object($_rc))) {
    $cron_exists = (int)$_oc->n > 0;
}

// ── Rendu HTML ────────────────────────────────────────────────────────────────
$setup_url = dol_buildpath('/supportcredits/admin/setup.php', 1);
$fix_url   = dol_buildpath('/supportcredits/admin/diagnostic.php', 1)
           . '?action=fix_expired&token=' . currentToken();

llxHeader('', 'Diagnostic SupportCredits', '', '', 0, 0, array('/supportcredits/js/supportcredits.js'));

$head = supportcreditsAdminPrepareHead();
print dol_get_fiche_head($head, 'settings', $langs->trans('SupportCreditsSetup'), -1, 'ticket');

print '<h2 style="margin-top:0"><span class="fas fa-stethoscope"></span> Diagnostic du module SupportCredits</h2>';

// Section : Tables SQL
print dol_get_fiche_head(array(), '', 'Tables SQL', 0, '');
print '<table class="noborder centpercent">';
print '<tr class="liste_titre"><th>Élément</th><th style="width:110px">Statut</th><th>Détail</th></tr>';

sc_diag_row(
    'Table ' . $table_carnet,
    $has_carnet ? 'ok' : 'error',
    $has_carnet ? 'Table présente' : 'Table manquante — désactivez/réactivez le module'
);
sc_diag_row(
    'Table ' . $table_consumption,
    $has_consumption ? 'ok' : 'error',
    $has_consumption ? 'Table présente' : 'Table manquante — désactivez/réactivez le module'
);

print '</table>';
print dol_get_fiche_end();

// Section : Intégrité des données
print '<br>';
print dol_get_fiche_head(array(), '', 'Intégrité des données', 0, '');
print '<table class="noborder centpercent">';
print '<tr class="liste_titre"><th>Vérification</th><th style="width:110px">Statut</th><th>Détail</th></tr>';

sc_diag_row(
    'Consommations sans ticket associé',
    $orphan_ticket_count > 0 ? 'warning' : 'ok',
    $orphan_ticket_count > 0
        ? $orphan_ticket_count . ' enregistrement(s) pointant vers des tickets supprimés'
        : 'Aucun orphelin détecté'
);
sc_diag_row(
    'Consommations sans carnet associé',
    $orphan_carnet_count > 0 ? 'warning' : 'ok',
    $orphan_carnet_count > 0
        ? $orphan_carnet_count . ' enregistrement(s) pointant vers des carnets supprimés'
        : 'Aucun orphelin détecté'
);
sc_diag_row(
    'Soldes négatifs (tickets_used > tickets_total)',
    $negative_count > 0 ? 'error' : 'ok',
    $negative_count > 0
        ? $negative_count . ' carnet(s) avec solde négatif — vérifiez les consommations manuelles'
        : 'Aucun solde négatif'
);
sc_diag_row(
    'Carnets actifs périmés non marqués',
    $unmarked_expired_count > 0 ? 'warning' : 'ok',
    $unmarked_expired_count > 0
        ? $unmarked_expired_count . ' carnet(s) dont date_end est dépassée mais statut = ACTIVE'
        : 'Aucun carnet dans cet état',
    $unmarked_expired_count > 0 ? $fix_url : ''
);

print '</table>';
print dol_get_fiche_end();

// Section : Configuration
print '<br>';
print dol_get_fiche_head(array(), '', 'Configuration', 0, '');
print '<table class="noborder centpercent">';
print '<tr class="liste_titre"><th>Paramètre</th><th style="width:110px">Statut</th><th>Détail</th></tr>';

sc_diag_row(
    'MAIN_MAIL_EMAIL_FROM',
    $mail_from ? 'ok' : 'warning',
    $mail_from
        ? 'Configuré : ' . dol_escape_htmltag($mail_from)
        : 'Non configuré — les emails système pourraient échouer (<a href="' . DOL_URL_ROOT . '/admin/mails.php">Configurer</a>)'
);
sc_diag_row(
    'Email alertes SupportCredits',
    $alert_email ? 'ok' : 'info',
    $alert_email
        ? 'Configuré : ' . dol_escape_htmltag($alert_email)
        : 'Non configuré — utilisera MAIN_MAIL_EMAIL_FROM par défaut (<a href="' . $setup_url . '">Configurer</a>)'
);
sc_diag_row(
    'Tâche cron enregistrée',
    $cron_exists ? 'ok' : 'info',
    $cron_exists
        ? 'Tâche cron trouvée dans llx_cronjob'
        : 'Aucune tâche cron détectée — activez-la dans <a href="' . DOL_URL_ROOT . '/cron/list.php">Configuration → Tâches planifiées</a>'
);
sc_diag_row(
    'SUPPORTCREDITS_ALERT_THRESHOLD_PCT',
    'info',
    dol_escape_htmltag(getDolGlobalString('SUPPORTCREDITS_ALERT_THRESHOLD_PCT', '25')) . '% (seuil alerte solde bas)'
);
sc_diag_row(
    'SUPPORTCREDITS_ALERT_EXPIRY_DAYS',
    'info',
    dol_escape_htmltag(getDolGlobalString('SUPPORTCREDITS_ALERT_EXPIRY_DAYS', '60')) . ' jours (alerte expiration)'
);

print '</table>';
print dol_get_fiche_end();

print dol_get_fiche_end();

// Lien retour
print '<div class="tabsAction">';
print '<a href="' . $setup_url . '" class="butAction"><span class="fas fa-arrow-left"></span> Retour à la configuration</a>';
print '</div>';

llxFooter();
$db->close();
