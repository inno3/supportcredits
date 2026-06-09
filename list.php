<?php
/**
 * SupportCredits — Liste unifiée des carnets
 *
 * Page principale du module, 3 onglets :
 *  - Tous les carnets : tableau filtrable + tri, barre de progression
 *  - Alertes actives  : carnets proches du seuil ou de la péremption
 *  - Tickets non rattachés : tickets sans carnet (accès rapide)
 *
 * @package SupportCredits
 * @author  inno³
 * @version 1.6.2
 */

// ── Bootstrap ──────────────────────────────────────────────────────────────────
// Load Dolibarr environment (bootstrap officiel modulebuilder + fallback Cloudron)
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
if (!$res && file_exists("../main.inc.php"))       $res = @include "../main.inc.php";
if (!$res && file_exists("../../main.inc.php"))    $res = @include "../../main.inc.php";
if (!$res && file_exists("../../../main.inc.php")) $res = @include "../../../main.inc.php";
if (!$res && file_exists('/app/code/htdocs/main.inc.php')) {
    $res = @include '/app/code/htdocs/main.inc.php';
}
if (!$res) { http_response_code(500); die('SupportCredits: main.inc.php introuvable.'); }

dol_include_once('/supportcredits/lib/supportcredits.lib.php');
dol_include_once('/supportcredits/class/supportcarnet.class.php');

$langs->load('supportcredits@supportcredits');
sc_require_read();

// ── Fonctions locales (noms préfixés sc_lst_ pour éviter toute collision) ──────

// sc_lst_sort_link() est définie dans lib/supportcredits.lib.php


// sc_lst_alert_block() est définie dans lib/supportcredits.lib.php


// ── Paramètres ─────────────────────────────────────────────────────────────────
$section = GETPOST('section', 'alpha');
if (!in_array($section, array('carnets', 'alertes', 'unlinked'), true)) {
    $section = 'carnets';
}

$page      = max(0, (int)GETPOST('page', 'int'));
$limit     = 30;
$offset    = $page * $limit;

$search_soc = (string)GETPOST('search_soc', 'alphanohtml');
$search_status_raw = GETPOST('search_status', 'alpha');
$search_status = ($search_status_raw !== '' && $search_status_raw !== false)
    ? (int)$search_status_raw
    : SupportCarnet::STATUS_ACTIVE;

// Tri — whitelist stricte
$sortfield = (string)GETPOST('sortfield', 'alpha');
$sortorder = strtoupper((string)GETPOST('sortorder', 'alpha'));
// Colonnes triables : noms exacts des alias dans le SELECT principal
$allowed_sorts = array('soc_name', 'c_ref', 'remaining', 'pct_used', 'date_end');
if (!in_array($sortfield, $allowed_sorts, true)) { $sortfield = 'date_end'; }
if (!in_array($sortorder, array('ASC', 'DESC'), true)) { $sortorder = 'ASC'; }

// Map column → alias SQL (identique au SELECT pour éviter le sous-requête)
$sort_col_map = array(
    'soc_name'  => 'soc_name',
    'c_ref'     => 'c_ref',
    'remaining' => 'remaining',
    'pct_used'  => 'pct_used',
    'date_end'  => 'date_end',
);
$sql_order = $sort_col_map[$sortfield] . ' ' . $sortorder;

$threshold_pct = (int)getDolGlobalString('SUPPORTCREDITS_ALERT_THRESHOLD_PCT', 25);
$expiry_days   = (int)getDolGlobalString('SUPPORTCREDITS_ALERT_EXPIRY_DAYS', 60);

// Auto-expire carnets still marked ACTIVE but past their date_end
$db->query(
    "UPDATE " . MAIN_DB_PREFIX . "supportcredits_carnet"
    . " SET status = " . SupportCarnet::STATUS_EXPIRED
    . " WHERE status = " . SupportCarnet::STATUS_ACTIVE
    . " AND date_end < CURDATE()"
);

// ── Compteurs pour les badges d'onglet (requêtes légères, erreurs silencieuses) ─
$nb_alerts_exp = 0;
$nb_alerts_low = 0;
$nb_unlinked   = 0;

$_r = $db->query(
    "SELECT COUNT(*) AS n FROM " . MAIN_DB_PREFIX . "supportcredits_carnet"
    . " WHERE status=" . SupportCarnet::STATUS_ACTIVE
    . " AND date_end >= CURDATE()"
    . " AND DATEDIFF(date_end, CURDATE()) <= " . (int)$expiry_days
    . " AND (tickets_total - tickets_used) > 0"
);
if ($_r && ($_o = $db->fetch_object($_r))) { $nb_alerts_exp = (int)$_o->n; }

$_r = $db->query(
    "SELECT COUNT(*) AS n FROM " . MAIN_DB_PREFIX . "supportcredits_carnet"
    . " WHERE status=" . SupportCarnet::STATUS_ACTIVE
    . " AND date_end >= CURDATE()"
    . " AND tickets_total > 0"
    . " AND ((tickets_total - tickets_used) * 100.0 / tickets_total) <= " . (int)$threshold_pct
);
if ($_r && ($_o = $db->fetch_object($_r))) { $nb_alerts_low = (int)$_o->n; }

$_r = $db->query(
    "SELECT COUNT(*) AS n FROM " . MAIN_DB_PREFIX . "ticket t"
    . " WHERE t.fk_soc > 0 AND t.fk_statut IN (5,6)"
    . " AND NOT EXISTS (SELECT 1 FROM " . MAIN_DB_PREFIX . "supportcredits_consumption sc"
    . " WHERE sc.fk_ticket = t.rowid)"
);
if ($_r && ($_o = $db->fetch_object($_r))) { $nb_unlinked = (int)$_o->n; }

$nb_alerts_total = $nb_alerts_exp + $nb_alerts_low;

// ── En-tête HTML ───────────────────────────────────────────────────────────────
llxHeader('', 'Carnets de support', '');
$newcardurl = dol_buildpath('/supportcredits/card.php', 1).'?action=create';
print load_fiche_titre($langs->trans('SupportCreditsArea'), '<a class="butAction" href="'.$newcardurl.'">+ '.$langs->trans('SupportCreditsNewCarnet').'</a>', 'ticket');

$base_url = dol_buildpath('/supportcredits/list.php', 1);

// Onglets
print '<ul class="nav nav-tabs" style="display:flex;gap:2px;list-style:none;padding:0;'
    . 'margin:0 0 24px;border-bottom:2px solid #dee2e6">';
foreach (array(
    'carnets'  => 'Tous les carnets',
    'alertes'  => 'Alertes'
               . ($nb_alerts_total > 0
                  ? ' <span class="badge badge-danger marginleftonlyshort" style="background:#e74c3c;color:#fff">' . $nb_alerts_total . '</span>'
                  : ''),
    'unlinked' => 'Non rattachés'
               . ($nb_unlinked > 0
                  ? ' <span class="badge marginleftonlyshort" style="background:#e74c3c">' . $nb_unlinked . '</span>'
                  : ''),
) as $key => $label) {
    if ($section === $key) {
        print '<li><span style="display:block;padding:8px 18px;border:1px solid #dee2e6;'
            . 'border-bottom:2px solid #fff;border-radius:4px 4px 0 0;background:#fff;'
            . 'font-weight:bold;margin-bottom:-2px;cursor:default">' . $label . '</span></li>';
    } else {
        print '<li><a href="' . $base_url . '?section=' . $key . '" style="display:block;'
            . 'padding:8px 18px;color:#495057;text-decoration:none;border:1px solid transparent;'
            . 'border-radius:4px 4px 0 0">' . $label . '</a></li>';
    }
}
print '</ul>';

// ══════════════════════════════════════════════════════════════════════════════
if ($section === 'carnets') {

    // Paramètres courants pour les liens de tri (préservent les filtres)
    $sp = array(
        'section'       => 'carnets',
        'search_soc'    => $search_soc,
        'search_status' => $search_status,
    );

    // ── Requête principale ─────────────────────────────────────────────────────
    // NOTE : MySQL 5.7+ autorise ORDER BY sur les alias de colonnes calculées
    // dans le même SELECT — pas besoin de sous-requête wrappée.
    $sql_where = ' WHERE 1=1';
    if ($search_soc !== '') {
        $sql_where .= " AND s.nom LIKE '%" . $db->escape($search_soc) . "%'";
    }
    if ($search_status >= 0) {
        $sql_where .= ' AND c.status = ' . (int)$search_status;
    }

    $sql_from = ' FROM ' . MAIN_DB_PREFIX . 'supportcredits_carnet c'
              . ' LEFT JOIN ' . MAIN_DB_PREFIX . 'societe s ON s.rowid = c.fk_soc';

    // SELECT avec aliases utilisés dans ORDER BY
    $sql_select = 'SELECT c.rowid,'
        . ' c.ref AS c_ref,'
        . ' COALESCE(s.nom, \'(sans client)\') AS soc_name,'
        . ' c.fk_soc, c.tickets_total, c.tickets_used, c.status, c.date_end,'
        . ' (c.tickets_total - c.tickets_used) AS remaining,'
        . ' ROUND(c.tickets_used * 100.0 / NULLIF(c.tickets_total, 0)) AS pct_used,'
        . ' DATEDIFF(c.date_end, CURDATE()) AS days_left';

    $sql_main = $sql_select . $sql_from . $sql_where
              . ' ORDER BY ' . $sql_order . ', c.rowid ASC'
              . ' LIMIT ' . (int)$limit . ' OFFSET ' . (int)$offset;

    $sql_count = 'SELECT COUNT(*) AS nb' . $sql_from . $sql_where;

    // Exécution avec gestion d'erreur affichée plutôt qu'un 500 muet
    $resql_count = $db->query($sql_count);
    if (!$resql_count) {
        setEventMessages('Erreur SQL (count) : ' . $db->lasterror(), null, 'errors');
        llxFooter(); $db->close(); exit;
    }
    $nb_total = (int)$db->fetch_object($resql_count)->nb;

    $resql = $db->query($sql_main);
    if (!$resql) {
        setEventMessages('Erreur SQL (liste) : ' . $db->lasterror(), null, 'errors');
        llxFooter(); $db->close(); exit;
    }

    // Stats globales (erreur silencieuse → valeurs par défaut 0)
    $nb_actifs     = 0;
    $tickets_dispo = 0;
    $nb_total_all  = 0;
    $_rs = $db->query(
        'SELECT'
        . ' SUM(CASE WHEN status=' . SupportCarnet::STATUS_ACTIVE . ' THEN 1 ELSE 0 END) AS nb_actifs,'
        . ' SUM(CASE WHEN status=' . SupportCarnet::STATUS_ACTIVE . ' THEN tickets_total - tickets_used ELSE 0 END) AS tickets_dispo,'
        . ' COUNT(*) AS nb_total'
        . ' FROM ' . MAIN_DB_PREFIX . 'supportcredits_carnet'
    );
    if ($_rs && ($_st = $db->fetch_object($_rs))) {
        $nb_actifs     = (int)$_st->nb_actifs;
        $tickets_dispo = (int)$_st->tickets_dispo;
        $nb_total_all  = (int)$_st->nb_total;
    }

    // KPI
    print '<div style="display:flex;gap:12px;margin-bottom:20px;flex-wrap:wrap">';
    foreach (array(
        array('Carnets actifs',      $nb_actifs,     '#e8f5e9', '#2e7d32'),
        array('Tickets disponibles', $tickets_dispo, '#e3f2fd', '#1565c0'),
        array('Total carnets',       $nb_total_all,  '#f5f5f5', '#555'),
    ) as $kpi) {
        print '<div style="background:' . $kpi[2] . ';border-radius:8px;padding:12px 20px;min-width:130px">';
        print '<div style="font-size:.78em;color:' . $kpi[3] . ';opacity:.75">' . $kpi[0] . '</div>';
        print '<div style="font-size:1.8em;font-weight:bold;color:' . $kpi[3] . '">' . $kpi[1] . '</div>';
        print '</div>';
    }
    print '</div>';

    // Formulaire filtre
    print '<form method="GET" action="' . $base_url . '" style="margin-bottom:16px">';
    print '<input type="hidden" name="section" value="carnets">';
    print '<div style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end">';

    print '<div><label style="display:block;font-size:.8em;color:#666;margin-bottom:3px">Client</label>'
        . '<input type="text" name="search_soc" value="' . dol_escape_htmltag($search_soc) . '"'
        . ' placeholder="Nom du client" class="flat minwidth150"></div>';

    print '<div><label style="display:block;font-size:.8em;color:#666;margin-bottom:3px">Statut</label>'
        . '<select name="search_status" class="flat">';
    foreach (array(
        -1                              => 'Tous les statuts',
        SupportCarnet::STATUS_DRAFT     => 'Brouillon',
        SupportCarnet::STATUS_ACTIVE    => 'Actif',
        SupportCarnet::STATUS_EXHAUSTED => 'Épuisé',
        SupportCarnet::STATUS_EXPIRED   => 'Périmé',
        SupportCarnet::STATUS_CANCELLED => 'Annulé',
    ) as $v => $l) {
        print '<option value="' . $v . '"' . ($search_status == $v ? ' selected' : '') . '>'
            . dol_escape_htmltag($l) . '</option>';
    }
    print '</select></div>';

    print '<div>'
        . '<button type="submit" class="butAction" style="padding:6px 16px">Filtrer</button> '
        . '<a href="' . $base_url . '?section=carnets" class="butActionRefused" '
        . 'style="padding:6px 16px">Réinitialiser</a></div>';
    print '</div></form>';

    // Tableau
    print '<table class="noborder centpercent">';
    print '<tr class="liste_titre">'
        . '<th>' . sc_lst_sort_link('soc_name', 'Client',     $sortfield, $sortorder, $sp) . '</th>'
        . '<th>' . sc_lst_sort_link('c_ref',    'Référence',  $sortfield, $sortorder, $sp) . '</th>'
        . '<th class="center">' . sc_lst_sort_link('remaining', 'Restants', $sortfield, $sortorder, $sp) . '</th>'
        . '<th class="center">Avancement</th>'
        . '<th class="center">' . sc_lst_sort_link('date_end', 'Expire le', $sortfield, $sortorder, $sp) . '</th>'
        . '<th class="center">Statut</th>'
        . '<th class="center">Action</th>'
        . '</tr>';

    $nb_rows = 0;
    while ($obj = $db->fetch_object($resql)) {
        $rem    = max(0, (int)$obj->remaining);
        $pct    = ($obj->tickets_total > 0) ? (int)round($obj->tickets_used * 100 / $obj->tickets_total) : 0;
        $pclr   = $pct < 75 ? '#27ae60' : ($pct < 90 ? '#e67e22' : '#e74c3c');
        $dl     = (int)$obj->days_left;
        $row_bg = '';
        if ((int)$obj->status === SupportCarnet::STATUS_ACTIVE) {
            $row_bg = $dl <= 0 ? 'background:#fff0f0' : ($dl <= 30 ? 'background:#fffbf0' : '');
        }

        print '<tr class="oddeven"' . ($row_bg ? ' style="' . $row_bg . '"' : '') . '>';
        print '<td><a href="' . DOL_URL_ROOT . '/societe/card.php?socid=' . (int)$obj->fk_soc . '">'
            . dol_escape_htmltag((string)$obj->soc_name) . '</a></td>';
        print '<td><a href="' . dol_buildpath('/supportcredits/card.php', 1).'?id=' . (int)$obj->rowid . '">'
            . dol_escape_htmltag((string)$obj->c_ref) . '</a></td>';
        print '<td class="center"><strong>' . $rem . '</strong><span style="color:#aaa">/'
            . (int)$obj->tickets_total . '</span></td>';
        print '<td style="min-width:90px">'
            . '<div style="background:#e9ecef;border-radius:3px;height:7px;margin-bottom:2px">'
            . '<div style="background:' . $pclr . ';width:' . $pct . '%;height:7px;border-radius:3px"></div></div>'
            . '<span style="color:#888;font-size:.78em">' . $pct . '%</span></td>';

        print '<td class="center">';
        $ds = ($dl <= 0 ? 'color:#c0392b;font-weight:bold' : ($dl <= 30 ? 'color:#c0392b;font-weight:bold' : ($dl <= 60 ? 'color:#e67e22' : '')));
        print '<span' . ($ds ? ' style="' . $ds . '"' : '') . '>'
            . dol_print_date(dol_stringtotime($obj->date_end), 'day');
        if ((int)$obj->status === SupportCarnet::STATUS_ACTIVE && $dl > 0 && $dl <= 90) {
            print ' <small>(' . $dl . 'j)</small>';
        }
        print '</span>';
        print '</td>';
        // If status is Active but expiry date is past, show "Expired" orange badge
        if ((int)$obj->status === SupportCarnet::STATUS_ACTIVE && !empty($obj->date_end) && $dl <= 0) {
            print '<td class="center"><span style="background:#e67e22;color:white;padding:2px 8px;border-radius:3px;font-size:0.82em">' . $langs->trans('SupportCreditsStatusExpired') . '</span></td>';
        } else {
            print '<td class="center">' . sc_badge_status((int)$obj->status) . '</td>';
        }
        print '<td class="center"><a href="' . dol_buildpath('/supportcredits/card.php', 1).'?id='
            . (int)$obj->rowid . '" class="butActionSmall">Voir</a></td>';
        print '</tr>';
        $nb_rows++;
    }
    if ($nb_rows === 0) {
        print '<tr><td colspan="7" class="center opacitymedium" style="padding:24px">Aucun carnet trouvé</td></tr>';
    }
    print '</table>';

    // Pagination
    if ($nb_total > $limit) {
        $nb_pages = (int)ceil($nb_total / $limit);
        print '<div class="center" style="margin-top:12px">';
        for ($p = 0; $p < $nb_pages; $p++) {
            $url_p = $base_url . '?' . http_build_query(array_merge($sp, array(
                'page' => $p, 'sortfield' => $sortfield, 'sortorder' => $sortorder)));
            if ($p === $page) {
                print '<strong style="background:#3498db;color:#fff;padding:4px 9px;border-radius:3px;margin:1px">'
                    . ($p + 1) . '</strong> ';
            } else {
                print '<a href="' . $url_p . '" style="color:#3498db;padding:4px 9px;margin:1px">'
                    . ($p + 1) . '</a> ';
            }
        }
        print '<small style="color:#888;margin-left:8px">' . $nb_total . ' carnet(s) au total</small>';
        print '</div>';
    }

// ══════════════════════════════════════════════════════════════════════════════
} elseif ($section === 'alertes') {

    if ($nb_alerts_total === 0) {
        print '<div class="info">';
        print '<p><span class="fas fa-check-circle" style="color:#27ae60"></span> '.$langs->trans('SupportCreditsNoAlerts').'</p>';
        print '<p class="opacitymedium">'.$langs->trans('SupportCreditsAlertsExplain').'</p>';
        print '</div>';
    } else {
        print '<div style="margin-bottom:14px;padding:10px 16px;background:#fff3cd;border:1px solid #ffc107;border-radius:6px">';
        print '<strong><span class="fas fa-exclamation-triangle" style="color:#e67e22"></span> ' . $nb_alerts_total . ' alerte(s)</strong> nécessitant votre attention.';
        print '</div>';
    }

    sc_lst_alert_block($db,
        "SELECT c.rowid, c.ref, COALESCE(s.nom,'') AS soc_name, c.fk_soc,"
        . " c.tickets_total, c.tickets_used,"
        . " (c.tickets_total - c.tickets_used) AS remaining,"
        . " DATEDIFF(c.date_end, CURDATE()) AS days_left"
        . " FROM " . MAIN_DB_PREFIX . "supportcredits_carnet c"
        . " LEFT JOIN " . MAIN_DB_PREFIX . "societe s ON s.rowid = c.fk_soc"
        . " WHERE c.status=" . SupportCarnet::STATUS_ACTIVE
        . " AND c.date_end >= CURDATE()"
        . " AND DATEDIFF(c.date_end, CURDATE()) <= " . (int)$expiry_days
        . " AND (c.tickets_total - c.tickets_used) > 0"
        . " ORDER BY c.date_end ASC",
        'Expiration prochaine (≤ ' . $expiry_days . ' j)', '<span class="fas fa-clock" style="color:#e67e22"></span>', 'Jours restants'
    );

    sc_lst_alert_block($db,
        "SELECT c.rowid, c.ref, COALESCE(s.nom,'') AS soc_name, c.fk_soc,"
        . " c.tickets_total, c.tickets_used,"
        . " (c.tickets_total - c.tickets_used) AS remaining,"
        . " NULL AS days_left"
        . " FROM " . MAIN_DB_PREFIX . "supportcredits_carnet c"
        . " LEFT JOIN " . MAIN_DB_PREFIX . "societe s ON s.rowid = c.fk_soc"
        . " WHERE c.status=" . SupportCarnet::STATUS_ACTIVE
        . " AND c.date_end >= CURDATE()"
        . " AND c.tickets_total > 0"
        . " AND ((c.tickets_total - c.tickets_used) * 100.0 / c.tickets_total) <= " . (int)$threshold_pct
        . " ORDER BY remaining ASC, c.date_end ASC",
        'Solde bas (≤ ' . $threshold_pct . '%)', '<span class="fas fa-chart-line" style="color:#e67e22"></span>', '% consommé'
    );

    sc_lst_alert_block($db,
        "SELECT c.rowid, c.ref, COALESCE(s.nom,'') AS soc_name, c.fk_soc,"
        . " c.tickets_total, c.tickets_used,"
        . " (c.tickets_total - c.tickets_used) AS remaining,"
        . " DATEDIFF(c.date_end, CURDATE()) AS days_left"
        . " FROM " . MAIN_DB_PREFIX . "supportcredits_carnet c"
        . " LEFT JOIN " . MAIN_DB_PREFIX . "societe s ON s.rowid = c.fk_soc"
        . " WHERE c.status=" . SupportCarnet::STATUS_ACTIVE
        . " AND c.date_end < CURDATE()"
        . " AND DATEDIFF(CURDATE(), c.date_end) <= 30"
        . " ORDER BY c.date_end DESC",
        'Périmés récemment (≤ 30 j)', '<span class="fas fa-skull-crossbones" style="color:#e74c3c"></span>', 'Jours écoulés'
    );

// ══════════════════════════════════════════════════════════════════════════════
} elseif ($section === 'unlinked') {

    $_rs = $db->query(
        "SELECT t.rowid, t.ref, t.subject, t.datec, t.fk_soc,"
        . " COALESCE(s.nom,'(sans client)') AS soc_name"
        . " FROM " . MAIN_DB_PREFIX . "ticket t"
        . " LEFT JOIN " . MAIN_DB_PREFIX . "societe s ON s.rowid = t.fk_soc"
        . " WHERE t.fk_soc > 0 AND t.fk_statut IN (5,6)"
        . " AND NOT EXISTS (SELECT 1 FROM " . MAIN_DB_PREFIX . "supportcredits_consumption sc"
        . " WHERE sc.fk_ticket = t.rowid)"
        . " ORDER BY t.datec DESC LIMIT 200"
    );
    $rows_ul = array();
    if ($_rs) { while ($o = $db->fetch_object($_rs)) { $rows_ul[] = $o; } }

    if (empty($rows_ul)) {
        print '<div class="info"><span class="fas fa-check-circle" style="color:#27ae60"></span> Tous les tickets fermés sont rattachés à un carnet.</div>';
    } else {
        print '<div style="margin-bottom:12px;padding:10px 16px;background:#f8d7da;'
            . 'border:1px solid #f5c6cb;border-radius:6px">';
        print '<strong>' . count($rows_ul) . ' ticket(s) fermés</strong> sans décompte carnet.';
        print ' Rattachez-les si le client dispose d\'un carnet actif.';
        print '</div>';

        print '<table class="noborder centpercent">'
            . '<tr class="liste_titre">'
            . '<th>Ticket</th><th>Client</th><th>Sujet</th>'
            . '<th class="center">Date</th><th class="center">Action</th></tr>';

        foreach ($rows_ul as $t) {
            print '<tr class="oddeven">';
            print '<td><a href="' . DOL_URL_ROOT . '/ticket/card.php?id=' . (int)$t->rowid . '">'
                . dol_escape_htmltag((string)$t->ref) . '</a></td>';
            print '<td><a href="' . DOL_URL_ROOT . '/societe/card.php?socid=' . (int)$t->fk_soc . '">'
                . dol_escape_htmltag((string)$t->soc_name) . '</a></td>';
            print '<td>' . dol_escape_htmltag(dol_trunc((string)$t->subject, 60)) . '</td>';
            print '<td class="center">'
                . dol_print_date(dol_stringtotime((string)$t->datec), 'day') . '</td>';
            print '<td class="center"><a href="' . dol_buildpath('/supportcredits/link_ticket.php', 1).'?fk_ticket=' . (int)$t->rowid
                . '" class="butActionSmall">Rattacher</a></td>';
            print '</tr>';
        }
        print '</table>';
    }
}

print '<br>';
llxFooter();
$db->close();
